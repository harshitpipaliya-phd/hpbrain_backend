<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\RestConnector\RecordMapper;
use App\Domain\RestConnector\RestClient;

/**
 * The REST connector's adapter on the existing ingestion seam (sourceType 'rest_api').
 *
 * Pulls pages through RestClient (GET only) up to the page and record caps, maps each
 * record through the connection's field map (a whitelist), and hands back an
 * IngestionBatch. Rows are upserted by the id field (natural key `rest:<id>`), so a
 * repeated pull never duplicates. When the caps stop the read early, `truncated` is set
 * and the caller must NOT advance the checkpoint.
 */
final class RestSource implements DataSource
{
    public bool $truncated = false;

    public int $skippedNoId = 0;

    /** @var array<int, string> */
    public array $notes = [];

    private ?string $highest = null;

    /** @param array<string, mixed> $conn */
    public function __construct(
        private readonly string $tenantId,
        private readonly array $conn,
        private readonly RestClient $client,
        private readonly ?string $secret,
    ) {
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        $rows = $this->collect($sinceCheckpoint);

        return self::batch($this->tenantId, (string) $this->conn['id'], $rows, $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync');
    }

    /** @param array<int, array<string, string>> $rows */
    public static function batch(string $tenantId, string $connectionId, array $rows, string $syncType): IngestionBatch
    {
        return new IngestionBatch(
            tenantId: $tenantId,
            sourceKey: self::sourceKey($connectionId),
            sourceType: 'rest_api',
            syncType: $syncType,
            rows: array_values($rows),
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 'rest:'.$connectionId,
        );
    }

    public function resultCheckpoint(): ?string
    {
        return $this->highest;
    }

    /** @return array<string, scalar> query parameters for the FIRST request (no checkpoint) */
    public static function firstQuery(array $conn): array
    {
        return self::pageQuery($conn, 1, 0, null);
    }

    /** @return array<string, scalar> */
    private static function pageQuery(array $conn, int $page, int $offset, ?string $cursor): array
    {
        $p = (array) ($conn['pagination_params_json'] ?? []);
        $size = (int) ($p['page_size'] ?? 100);
        $q = [];

        switch ($conn['pagination_type'] ?? 'none') {
            case 'page':
                $q[$p['page_param'] ?? 'page'] = (int) ($p['start'] ?? 1) + $page - 1;
                isset($p['size_param']) && $q[$p['size_param']] = $size;
                break;
            case 'offset':
                $q[$p['offset_param'] ?? 'offset'] = $offset;
                isset($p['limit_param']) && $q[$p['limit_param']] = $size;
                break;
            case 'cursor':
                isset($p['size_param']) && $q[$p['size_param']] = $size;
                $cursor !== null && $q[$p['cursor_param'] ?? 'cursor'] = $cursor;
                break;
        }

        return $q;
    }

    /**
     * Pulls the records of ONE response: the JSON located by records_path must be a list of objects.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws ConnectorException
     */
    public static function extract(mixed $data, string $recordsPath): array
    {
        $node = $recordsPath === '' ? $data : RecordMapper::get((array) $data, $recordsPath);

        if (! is_array($node)) {
            throw new ConnectorException('rest_records_path', $recordsPath === ''
                ? 'The response is not a list of records. Set the records path to where the array is.'
                : 'No list was found at "'.$recordsPath.'" in the response. Check the records path.');
        }

        if ($node !== [] && ! array_is_list($node)) {
            throw new ConnectorException('rest_records_path', $recordsPath === ''
                ? 'The response is a single object, not a list. Set the records path to where the array is.'
                : '"'.$recordsPath.'" is an object, not a list of records.');
        }

        foreach ($node as $item) {
            if (! is_array($item) || array_is_list($item) && $item !== []) {
                throw new ConnectorException('rest_records_path', 'The records are not JSON objects. Check the records path.');
            }
        }

        return $node;
    }

    /** @return array<int, array<string, string>> */
    private function collect(?string $since): array
    {
        $conn = $this->conn;
        $type = (string) ($conn['pagination_type'] ?? 'none');
        $p = (array) ($conn['pagination_params_json'] ?? []);
        $maxPages = (int) config('brain.rest_connector.max_pages', 50);
        $maxRecords = (int) config('brain.rest_connector.max_records_per_sync', 10000);
        $fieldMap = (array) ($conn['field_map_json'] ?? []);
        $updated = (string) ($conn['updated_field'] ?? '');

        if ($fieldMap === []) {
            throw new ConnectorException('no_field_map', 'Choose which fields to store (field mapping) before syncing.');
        }

        $fixed = [];

        if ($updated !== '' && $since !== null && ! empty($p['since_param'])) {
            $fixed[(string) $p['since_param']] = $since;
        }

        $rows = [];
        $seen = [];
        $pages = 0;
        $offset = 0;
        $cursor = null;

        while (true) {
            $res = $this->client->get($conn, $this->secret, $fixed + self::pageQuery($conn, $pages + 1, $offset, $cursor));
            $items = self::extract($res['data'], (string) $conn['records_path']);
            $pages++;
            $fresh = 0;

            foreach ($items as $item) {
                $row = RecordMapper::row($item, $fieldMap, (string) $conn['id_field'], (string) $conn['id']);

                if ($row === null) {
                    $this->skippedNoId++;
                    continue;
                }

                if (count($rows) >= $maxRecords && ! isset($seen[$row['_src_key']])) {
                    $this->truncated = true;
                    $this->notes[] = 'Stopped at the limit of '.number_format($maxRecords).' records per sync; the rest were not read. Narrow the request with filters, or sync again after the source shrinks.';
                    break 2;
                }

                if (! isset($seen[$row['_src_key']])) {
                    $fresh++;
                }

                $seen[$row['_src_key']] = true;
                $rows[$row['_src_key']] = $row;

                if ($updated !== '') {
                    $v = RecordMapper::get($item, $updated);

                    if (is_scalar($v) && (string) $v !== '' && ($this->highest === null || RecordMapper::greater((string) $v, $this->highest))) {
                        $this->highest = (string) $v;
                    }
                }
            }

            $count = count($items);
            $size = (int) ($p['page_size'] ?? 100);

            $more = match ($type) {
                'page' => $count > 0 && (! isset($p['size_param']) || $count >= $size),
                'offset' => $count > 0 && (! isset($p['limit_param']) || $count >= $size),
                'cursor' => $this->nextCursor($res['data'], $p, $cursor) !== null,
                default => false,
            };

            if ($more && $count > 0 && $fresh === 0) {
                $this->notes[] = 'The API returned the same records again, so paging stopped. Check the pagination settings.';
                $more = false;
            }

            if (! $more) {
                break;
            }

            if ($pages >= $maxPages) {
                $this->truncated = true;
                $this->notes[] = 'Stopped at the limit of '.$maxPages.' pages per sync; more records are available. Increase the page size or narrow the request with filters.';
                break;
            }

            $offset += $count;
            $cursor = $type === 'cursor' ? $this->nextCursor($res['data'], $p, $cursor) : null;
        }

        if ($this->skippedNoId > 0) {
            $this->notes[] = $this->skippedNoId.' record(s) had no value in the id field and were skipped.';
        }

        return array_values($rows);
    }

    /** @param array<string, mixed> $p */
    private function nextCursor(mixed $data, array $p, ?string $current): ?string
    {
        $v = RecordMapper::get((array) $data, (string) ($p['next_cursor_path'] ?? 'next_cursor'));

        if (! is_scalar($v) || is_bool($v) || (string) $v === '' || (string) $v === $current) {
            return null;
        }

        return (string) $v;
    }

    public static function datasetName(string $connectionId): string
    {
        return 'rest_'.substr(str_replace('-', '', $connectionId), 0, 8).'_records';
    }

    public static function sourceKey(string $connectionId): string
    {
        return 'rest:'.$connectionId;
    }
}
