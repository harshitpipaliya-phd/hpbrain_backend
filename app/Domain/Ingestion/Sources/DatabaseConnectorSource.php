<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\Masker;
use App\Domain\DatabaseConnector\ScopedReader;
use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;

/**
 * The SQL Database Connector's adapter on the existing ingestion seam.
 *
 * It implements the SAME DataSource interface as CsvUploadSource and
 * ErpDataSource and hands back the SAME IngestionBatch, so everything past this
 * file — preview, field map, per-row dedupe, rollback manifest, operational
 * records, the Intelligence Engine — is the existing pipeline, unchanged.
 *
 * One instance reads ONE mapped table. All SQL comes from ScopedReader, which
 * refuses to build a query without a valid organization scope.
 *
 * PROVENANCE. Every row carries `_src_connection`, `_src_table`, `_src_key`
 * and `_src_org`. They travel into hpbrain_operational_records.payload, so any
 * piece of intelligence can be traced to the table and record that produced it.
 *
 * CHECKPOINT. Rows are read in (watermark, key) order, so the watermark of the
 * last row read is the honest resume point. It is exposed through
 * resultCheckpoint() AFTER the batch has been consumed (not up front), so a
 * read cut short by the row cap resumes where it stopped instead of skipping
 * the rest.
 */
final class DatabaseConnectorSource implements DataSource
{
    public const PROVENANCE = ['_src_connection', '_src_table', '_src_key', '_src_org'];

    private ?string $highest = null;

    public bool $truncated = false;

    public function __construct(
        private readonly string $tenantId,
        private readonly string $connectionId,
        private readonly string $table,
        private readonly string $sourceKey,
        private readonly ScopedReader $reader,
        private readonly string $orgValue,
        private readonly ?string $watermarkColumn,
    ) {
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        $cap = (int) config('brain.db_connector.max_rows_per_table', 200000);
        $page = (int) config('brain.db_connector.page_size', 1000);
        $since = $this->watermarkColumn !== null ? $sinceCheckpoint : null;

        $total = $this->reader->count($this->table, $since);
        $count = min($total, $cap);
        $this->truncated = $total > $cap;

        $cols = $this->visibleColumns();
        $headers = array_merge($cols, self::PROVENANCE);
        $sample = array_map(fn (array $r) => $this->shape($r), $this->reader->page($this->table, 0, 5, $since));

        $stream = function () use ($count, $page, $since): \Generator {
            $this->highest = null;
            $emitted = 0;
            $offset = 0;

            while ($emitted < $count) {
                $rows = $this->reader->page($this->table, $offset, min($page, $count - $emitted), $since);

                if ($rows === []) {
                    return;
                }

                foreach ($rows as $row) {
                    if (! $this->exactlyInScope($row)) {
                        continue;
                    }

                    if ($this->watermarkColumn !== null && ($row[$this->watermarkColumn] ?? null) !== null) {
                        $this->highest = (string) $row[$this->watermarkColumn];
                    }

                    yield $emitted++ => $this->shape($row);
                }

                $offset += count($rows);
            }
        };

        return new IngestionBatch(
            tenantId: $this->tenantId,
            sourceKey: $this->sourceKey,
            sourceType: 'sql_connector',
            syncType: $since === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 'db:'.$this->connectionId.':'.$this->table,
            rowStream: $stream,
            streamCount: $count,
            streamHeaders: $headers,
            streamSample: $sample,
        );
    }

    /** Defence in depth against collation-insensitive matching in the database. @param array<string, mixed> $row */
    private function exactlyInScope(array $row): bool
    {
        $spec = $this->reader->scopeCheck($this->table);

        if ($spec === null) {
            return true;
        }

        $v = $row[$spec['column']] ?? null;

        if ($v === null) {
            return false;
        }

        return in_array($spec['category'], ['integer', 'decimal'], true)
            ? (is_numeric((string) $v) && (float) $v === (float) $spec['value'])
            : (string) $v === $spec['value'];
    }

    /** The watermark of the last row actually read; null when none / no watermark. */
    public function resultCheckpoint(): ?string
    {
        return $this->highest;
    }

    /** @return array<int, string> columns shown to the field map (secrets removed) */
    private function visibleColumns(): array
    {
        $keys = $this->reader->keyColumns($this->table);

        return array_values(array_filter(
            $this->reader->selectColumns($this->table),
            fn (string $c) => in_array($c, $keys, true) || ! Masker::isSecret($c),
        ));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function shape(array $row): array
    {
        $out = [];

        foreach ($this->visibleColumns() as $c) {
            $v = $row[$c] ?? null;
            // Strings, as ErpDataSource does: the field map and the row hash
            // see one stable representation whatever the source column type.
            $out[$c] = $v === null ? '' : (is_resource($v) ? '' : (string) $v);
        }

        $keyParts = [];

        foreach ($this->reader->keyColumns($this->table) as $k) {
            $part = (string) ($row[$k] ?? '');

            if ($part === '') {
                throw new ConnectorException('null_key', 'A row in "'.$this->table.'" has an empty key value; refusing to ingest an unidentifiable record.');
            }

            $keyParts[] = $part;
        }

        $natural = $this->table.':'.implode('|', $keyParts);

        if (strlen($natural) > 190) {
            $natural = substr($natural, 0, 120).':'.sha1($natural);
        }

        $out['_src_connection'] = $this->connectionId;
        $out['_src_table'] = $this->table;
        $out['_src_key'] = $natural;
        $out['_src_org'] = $this->orgValue;

        return $out;
    }

    /** Dataset name written to hpbrain_operational_records.dataset (<= 64 chars). */
    public static function datasetName(string $connectionId, string $table): string
    {
        $name = 'dbc_'.substr(str_replace('-', '', $connectionId), 0, 8).'_'.preg_replace('/[^A-Za-z0-9_]+/', '_', $table);

        return strlen($name) > 64 ? substr($name, 0, 53).'_'.substr(sha1($name), 0, 10) : $name;
    }

    public static function sourceKey(string $connectionId, string $table): string
    {
        return substr('dbc:'.$connectionId.':'.$table, 0, 190);
    }
}
