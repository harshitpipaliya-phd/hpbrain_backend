<?php

declare(strict_types=1);

namespace App\Domain\CatalogLineageGithub;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\Microsoft\TextExcerpt;

/**
 * Read-only Atlan metadata adapter.
 *
 * Tenant URL MUST match https://<tenant>.atlan.com. Queries /api/meta/search/indexsearch
 * with offset paging for metadata only (tables, column counts, owners, certificate status,
 * descriptions, tags) — never reads table row data.
 */
final class AtlanAdapter
{
    private const ATTRIBUTES = [
        'name',
        'qualifiedName',
        'description',
        'userDescription',
        'ownerUsers',
        'ownerGroups',
        'certificateStatus',
        'columnCount',
        'classifications',
        'meanings',
        'connectorName',
        'databaseName',
        'schemaName',
        'updateTime',
    ];

    public function __construct(private readonly ClgHttpClient $http)
    {
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array<string, mixed>
     */
    public function test(array $conn, string $token): array
    {
        $base = $this->baseUrl($conn);
        $res = $this->search($base, $token, 0, 5, null, (array) ($conn['config_json'] ?? []));
        $entities = is_array($res['entities'] ?? null) ? $res['entities'] : [];

        return [
            'ok' => true,
            'status' => 200,
            'total_found' => (int) ($res['approximateCount'] ?? count($entities)),
            'sample' => array_map(fn (array $e) => $this->mapEntity($e, (string) $conn['id'], $base), array_slice($entities, 0, 3)),
        ];
    }

    /**
     * @param  array<string, mixed>  $conn
     * @param  array<string, mixed>|null  $checkpoint
     * @return array{rows: array<int, array<string, string>>, checkpoint: ?array<string, mixed>, truncated: bool, notes: array<int, string>}
     */
    public function fetch(array $conn, string $token, ?array $checkpoint): array
    {
        $base = $this->baseUrl($conn);
        $cfg = (array) ($conn['config_json'] ?? []);
        $maxPages = (int) config('brain.clg_connectors.max_pages', 50);
        $maxRecords = (int) config('brain.clg_connectors.max_records_per_sync', 10000);
        $pageSize = 50;
        $sinceMs = isset($checkpoint['last_update_ms']) ? (int) $checkpoint['last_update_ms'] : null;

        $rows = [];
        $seen = [];
        $from = 0;
        $pages = 0;
        $highestMs = $sinceMs;
        $truncated = false;
        $notes = [];

        while ($pages < $maxPages) {
            $res = $this->search($base, $token, $from, $pageSize, $sinceMs, $cfg);
            $entities = is_array($res['entities'] ?? null) ? $res['entities'] : [];
            $pages++;

            if ($entities === []) {
                break;
            }

            foreach ($entities as $entity) {
                if (! is_array($entity)) {
                    continue;
                }

                $row = $this->mapEntity($entity, (string) $conn['id'], $base);

                if (count($rows) >= $maxRecords && ! isset($seen[$row['_src_key']])) {
                    $truncated = true;
                    $notes[] = 'Stopped at the limit of '.number_format($maxRecords).' metadata assets.';
                    break 2;
                }

                $seen[$row['_src_key']] = true;
                $rows[$row['_src_key']] = $row;

                $updateMs = $entity['attributes']['updateTime'] ?? $entity['updateTime'] ?? null;

                if (is_numeric($updateMs) && ((int) $updateMs > ($highestMs ?? 0))) {
                    $highestMs = (int) $updateMs;
                }
            }

            $from += count($entities);
            $approx = (int) ($res['approximateCount'] ?? 0);

            if (count($entities) < $pageSize || ($approx > 0 && $from >= $approx)) {
                break;
            }
        }

        if ($pages >= $maxPages && ! $truncated) {
            $truncated = true;
            $notes[] = 'Stopped after '.$maxPages.' pages of Atlan search results.';
        }

        $nextCp = $highestMs !== null ? ['last_update_ms' => $highestMs] : $checkpoint;

        return [
            'rows' => array_values($rows),
            'checkpoint' => $truncated ? $checkpoint : $nextCp,
            'truncated' => $truncated,
            'notes' => $notes,
        ];
    }

    /** @param array<string, mixed> $conn */
    private function baseUrl(array $conn): string
    {
        $url = (string) ($conn['base_url'] ?? '');

        if (($err = ClgRules::validateAtlanUrl($url)) !== null) {
            throw new ConnectorException('clg_bad_url', $err);
        }

        return rtrim($url, '/');
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @return array<string, mixed>
     */
    private function search(string $base, string $token, int $from, int $size, ?int $sinceMs, array $cfg): array
    {
        $must = [
            ['term' => ['__state' => 'ACTIVE']],
        ];

        $types = array_values(array_filter(array_map('strval', (array) ($cfg['asset_types'] ?? ['Table', 'View', 'MaterialisedView']))));

        if ($types !== []) {
            $must[] = ['terms' => ['__typeName.keyword' => $types]];
        }

        if ($sinceMs !== null && $sinceMs > 0) {
            $must[] = ['range' => ['__modificationTimestamp' => ['gte' => $sinceMs]]];
        }

        $payload = [
            'dsl' => [
                'from' => $from,
                'size' => $size,
                'query' => ['bool' => ['must' => $must]],
                'sort' => [['__modificationTimestamp' => ['order' => 'asc']]],
            ],
            'attributes' => self::ATTRIBUTES,
        ];

        $res = $this->http->request(
            'POST',
            $base.'/api/meta/search/indexsearch',
            [
                'Authorization' => 'Bearer '.$token,
                'Content-Type' => 'application/json',
            ],
            $payload,
        );

        return is_array($res['data']) ? $res['data'] : [];
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array<string, string>
     */
    private function mapEntity(array $entity, string $connId, string $base): array
    {
        $attrs = is_array($entity['attributes'] ?? null) ? $entity['attributes'] : [];
        $guid = (string) ($entity['guid'] ?? '');
        $qName = (string) ($attrs['qualifiedName'] ?? $guid);
        $name = (string) ($attrs['name'] ?? $qName ?: $guid);
        $typeName = (string) ($entity['typeName'] ?? 'Table');

        $owners = array_merge(
            array_map('strval', (array) ($attrs['ownerUsers'] ?? [])),
            array_map('strval', (array) ($attrs['ownerGroups'] ?? [])),
        );

        $tags = [];
        foreach ((array) ($attrs['classifications'] ?? []) as $c) {
            if (is_array($c) && ! empty($c['typeName'])) {
                $tags[] = (string) $c['typeName'];
            } elseif (is_string($c)) {
                $tags[] = $c;
            }
        }
        foreach ((array) ($attrs['meanings'] ?? []) as $m) {
            if (is_array($m) && ! empty($m['displayText'])) {
                $tags[] = (string) $m['displayText'];
            }
        }

        $desc = (string) ($attrs['userDescription'] ?? $attrs['description'] ?? '');
        $excerptMax = (int) config('brain.clg_connectors.excerpt_chars', 4000);
        $updateMs = $attrs['updateTime'] ?? $entity['updateTime'] ?? null;
        $occurredAt = is_numeric($updateMs) ? gmdate('Y-m-d H:i:s', (int) floor(((float) $updateMs) / 1000)) : '';

        return [
            'asset_id' => $guid !== '' ? $guid : $qName,
            'asset_type' => $typeName,
            'name' => mb_substr($name, 0, 255),
            'qualified_name' => mb_substr($qName, 0, 500),
            'database_name' => (string) ($attrs['databaseName'] ?? ''),
            'schema_name' => (string) ($attrs['schemaName'] ?? ''),
            'connector_name' => (string) ($attrs['connectorName'] ?? ''),
            'column_count' => isset($attrs['columnCount']) ? (string) (int) $attrs['columnCount'] : '',
            'owners' => implode(', ', array_unique(array_filter($owners))),
            'owner' => mb_substr((string) ($owners[0] ?? ''), 0, 191),
            'state' => (string) ($attrs['certificateStatus'] ?? 'UNCERTIFIED'),
            'category' => 'catalog:'.$typeName,
            'tags' => implode(', ', array_unique(array_filter($tags))),
            'text' => TextExcerpt::clip($desc, $excerptMax),
            'occurred_at' => $occurredAt,
            'subject_ref' => mb_substr($qName !== '' ? $qName : $name, 0, 191),
            '_src_connection' => $connId,
            '_src_key' => 'atlan:'.($guid !== '' ? $guid : sha1($qName)),
            '_src_account' => (string) (parse_url($base, PHP_URL_HOST) ?: 'atlan'),
        ];
    }
}
