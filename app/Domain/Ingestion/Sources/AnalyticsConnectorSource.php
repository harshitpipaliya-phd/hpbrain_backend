<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\AnalyticsConnectors\BigQueryClient;
use App\Domain\AnalyticsConnectors\PowerBiClient;
use App\Domain\AnalyticsConnectors\SnowflakeClient;
use App\Domain\AnalyticsConnectors\TableauClient;
use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Microsoft\TextExcerpt;

/**
 * Ingestion DataSource adapter for Group 6 Analytics Connectors.
 *
 * Emits sourceType: 'snowflake' | 'bigquery' | 'powerbi' | 'tableau'.
 *
 * - Snowflake & BigQuery: read-only SELECT from the user-chosen table/view, mapped
 *   through the connection's column_map (external_ref, subject_ref, optional measure).
 * - Power BI & Tableau: METADATA ONLY (workspaces/reports/datasets/dashboards/refresh status
 *   for Power BI; sites/projects/workbooks/views/datasources for Tableau). Never dataset row contents.
 */
final class AnalyticsConnectorSource implements DataSource
{
    public bool $truncated = false;

    public int $skippedNoId = 0;

    /** @var array<int, string> */
    public array $notes = [];

    private ?string $highestCheckpoint = null;

    /**
     * @param  array<string, mixed>  $conn
     * @param  array<string, mixed>  $powerBiSecretPayload
     * @param  (\Closure(array<string, mixed>): void)|null  $onPowerBiRotate
     */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $service,
        private readonly array $conn,
        private readonly string $secret,
        private readonly SnowflakeClient $snowflake,
        private readonly BigQueryClient $bigquery,
        private readonly PowerBiClient $powerbi,
        private readonly TableauClient $tableau,
        private readonly array $powerBiSecretPayload = [],
        private readonly ?\Closure $onPowerBiRotate = null,
    ) {
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        $rows = match ($this->service) {
            'snowflake' => $this->collectSnowflake($sinceCheckpoint),
            'bigquery' => $this->collectBigQuery($sinceCheckpoint),
            'powerbi' => $this->collectPowerBi(),
            'tableau' => $this->collectTableau(),
            default => throw new ConnectorException('unknown_service', 'Unsupported analytics connector service.'),
        };

        $connectionId = (string) $this->conn['id'];

        return new IngestionBatch(
            tenantId: $this->tenantId,
            sourceKey: self::sourceKey($this->service, $connectionId),
            sourceType: $this->service,
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: array_values($rows),
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: $this->highestCheckpoint,
            sourceRef: $this->service.':'.$connectionId,
        );
    }

    public function resultCheckpoint(): ?string
    {
        return $this->highestCheckpoint;
    }

    public static function datasetName(string $service, string $connectionId): string
    {
        return $service.'_'.substr(str_replace('-', '', $connectionId), 0, 8).'_records';
    }

    public static function sourceKey(string $service, string $connectionId): string
    {
        return substr($service.':'.$connectionId, 0, 190);
    }

    /** @return array<int, array<string, string>> */
    private function collectSnowflake(?string $since): array
    {
        $res = $this->snowflake->fetchMappedRows($this->conn, $this->secret, $since);
        $this->truncated = $res['truncated'];

        if ($this->truncated) {
            $this->notes[] = 'Snowflake read reached the 10,000-row cap.';
        }

        return $this->normalizeTabularRows($res['rows']);
    }

    /** @return array<int, array<string, string>> */
    private function collectBigQuery(?string $since): array
    {
        $res = $this->bigquery->fetchMappedRows($this->conn, $this->secret, $since);
        $this->truncated = $res['truncated'];
        $this->notes[] = 'Dry-run scanned '.number_format($res['bytes_processed']).' bytes.';

        if ($this->truncated) {
            $this->notes[] = 'BigQuery read reached the 10,000-row cap.';
        }

        return $this->normalizeTabularRows($res['rows']);
    }

    /** @return array<int, array<string, string>> */
    private function collectPowerBi(): array
    {
        $res = $this->powerbi->collectMetadata(
            $this->tenantId,
            $this->conn,
            $this->powerBiSecretPayload,
            $this->onPowerBiRotate,
        );
        $this->truncated = $res['truncated'];

        if ($this->truncated) {
            $this->notes[] = 'Power BI workspace cap reached; some workspaces were not scanned.';
        }

        $rows = [];
        $connId = (string) $this->conn['id'];
        $account = (string) ($this->conn['account_or_url'] ?? 'powerbi');

        foreach ($res['items'] as $item) {
            $kind = (string) ($item['kind'] ?? 'asset');
            $id = (string) ($item['id'] ?? '');
            $name = TextExcerpt::clip((string) ($item['name'] ?? $id), 255);
            $workspace = TextExcerpt::clip((string) ($item['workspace_name'] ?? ''), 191);
            $key = 'powerbi:'.$kind.':'.$id;

            $rows[$key] = [
                'external_ref' => $key,
                'subject_ref' => $workspace !== '' ? $workspace : $name,
                'title' => $name,
                'category' => $kind,
                'sub_category' => TextExcerpt::clip((string) ($item['endorsement'] ?? ''), 191),
                'owner' => TextExcerpt::clip((string) ($item['owner'] ?? ''), 191),
                'state' => TextExcerpt::clip((string) ($item['state'] ?? ''), 64),
                'evidence_timestamp' => (string) ($item['updated_at'] ?? ''),
                'web_url' => (string) ($item['web_url'] ?? ''),
                'metadata_json' => json_encode($item['metadata'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
                '_src_connection' => $connId,
                '_src_service' => 'powerbi',
                '_src_account' => $account,
            ];
        }

        return array_values($rows);
    }

    /** @return array<int, array<string, string>> */
    private function collectTableau(): array
    {
        $res = $this->tableau->collectMetadata($this->conn, $this->secret);
        $this->truncated = $res['truncated'];

        if ($this->truncated) {
            $this->notes[] = 'Tableau page cap reached; some metadata items were not scanned.';
        }

        $rows = [];
        $connId = (string) $this->conn['id'];
        $account = (string) ($this->conn['account_or_url'] ?? 'tableau');

        foreach ($res['items'] as $item) {
            $kind = (string) ($item['kind'] ?? 'asset');
            $id = (string) ($item['id'] ?? '');
            $name = TextExcerpt::clip((string) ($item['name'] ?? $id), 255);
            $parent = TextExcerpt::clip((string) ($item['parent'] ?? ''), 191);
            $key = 'tableau:'.$kind.':'.$id;

            $rows[$key] = [
                'external_ref' => $key,
                'subject_ref' => $parent !== '' ? $parent : $name,
                'title' => $name,
                'category' => $kind,
                'owner' => TextExcerpt::clip((string) ($item['owner'] ?? ''), 191),
                'state' => TextExcerpt::clip((string) ($item['state'] ?? ''), 64),
                'evidence_timestamp' => (string) ($item['updated_at'] ?? ''),
                'web_url' => (string) ($item['web_url'] ?? ''),
                'metadata_json' => json_encode($item['metadata'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
                '_src_connection' => $connId,
                '_src_service' => 'tableau',
                '_src_account' => $account,
            ];
        }

        return array_values($rows);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawRows
     * @return array<int, array<string, string>>
     */
    private function normalizeTabularRows(array $rawRows): array
    {
        $cfg = (array) ($this->conn['config_json'] ?? []);
        $columnMap = (array) ($cfg['column_map'] ?? []);
        $watermarkCol = trim((string) ($cfg['watermark_column'] ?? ''));
        $connId = (string) $this->conn['id'];
        $account = (string) ($this->conn['account_or_url'] ?? '');

        $out = [];

        foreach ($rawRows as $raw) {
            $extCol = (string) ($columnMap['external_ref'] ?? '');
            $subjCol = (string) ($columnMap['subject_ref'] ?? '');
            $extVal = $this->cellValue($raw, $extCol);
            $subjVal = $this->cellValue($raw, $subjCol);

            if ($extVal === '' || $subjVal === '') {
                $this->skippedNoId++;
                continue;
            }

            $mapped = [
                'external_ref' => TextExcerpt::clip($extVal, 255),
                'subject_ref' => TextExcerpt::clip($subjVal, 191),
                '_src_connection' => $connId,
                '_src_service' => $this->service,
                '_src_account' => $account,
            ];

            foreach ($columnMap as $canonical => $colName) {
                if (! is_string($colName) || trim($colName) === '' || in_array($canonical, ['external_ref', 'subject_ref'], true)) {
                    continue;
                }
                $val = $this->cellValue($raw, trim($colName));
                if ($val !== '') {
                    $mapped[$canonical] = TextExcerpt::clip($val, 4000);
                }
            }

            if ($watermarkCol !== '') {
                $wm = $this->cellValue($raw, $watermarkCol);
                if ($wm !== '' && ($this->highestCheckpoint === null || strcmp($wm, $this->highestCheckpoint) > 0)) {
                    $this->highestCheckpoint = $wm;
                }
            }

            $out[$mapped['external_ref']] = $mapped;
        }

        if ($this->skippedNoId > 0) {
            $this->notes[] = $this->skippedNoId.' row(s) missing external_ref or subject_ref were skipped.';
        }

        return array_values($out);
    }

    /**
     * Case-insensitive column lookup because Snowflake returns UPPERCASE column names by default.
     *
     * @param  array<string, mixed>  $row
     */
    private function cellValue(array $row, string $column): string
    {
        if ($column === '') {
            return '';
        }

        if (array_key_exists($column, $row)) {
            return $this->scalarToString($row[$column]);
        }

        $lower = strtolower($column);
        foreach ($row as $k => $v) {
            if (strtolower((string) $k) === $lower) {
                return $this->scalarToString($v);
            }
        }

        return '';
    }

    private function scalarToString(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_scalar($v)) {
            return trim((string) $v);
        }

        return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
    }
}
