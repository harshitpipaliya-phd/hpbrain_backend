<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\EnterpriseSystems\EnterpriseSystemRules;
use App\Domain\EnterpriseSystems\OdooClient;
use App\Domain\EnterpriseSystems\SapClient;
use App\Domain\EnterpriseSystems\ServiceNowClient;
use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;

/**
 * Ingestion adapter for Enterprise System Connectors ('sap', 'odoo', 'servicenow').
 *
 * Pulls read-only pages up to the 50-page / 10,000-record safety caps, emits canonical
 * rows with provenance (_src_connection, _src_key, _src_account, _src_entity), and tracks
 * per-entity watermarks. If truncated by a cap, the caller must NOT advance checkpoints.
 */
final class EnterpriseSystemSource implements DataSource
{
    public bool $truncated = false;

    /** @var array<int, string> */
    public array $notes = [];

    /** @var array<string, string> */
    private array $entityCheckpoints = [];

    /** @param array<string, mixed> $conn */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $service,
        private readonly array $conn,
        private readonly string $secret,
        private readonly SapClient $sap,
        private readonly OdooClient $odoo,
        private readonly ServiceNowClient $serviceNow,
    ) {
    }

    public static function sourceKey(string $service, string $connectionId): string
    {
        return 'esys:'.$service.':'.$connectionId;
    }

    public static function datasetName(string $service, string $connectionId): string
    {
        return 'esys_'.$service.'_'.$connectionId;
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        $rows = $this->collect($sinceCheckpoint);

        return new IngestionBatch(
            tenantId: $this->tenantId,
            sourceKey: self::sourceKey($this->service, (string) $this->conn['id']),
            sourceType: $this->service,
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: array_values($rows),
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: $this->service.':'.(string) $this->conn['id'],
        );
    }

    /** @return array<string, string> */
    public function resultEntityCheckpoints(): array
    {
        return $this->entityCheckpoints;
    }

    /** @return array<int, array<string, string>> */
    private function collect(?string $sinceCheckpoint): array
    {
        $prior = $this->decodeCheckpoints($sinceCheckpoint);
        $this->entityCheckpoints = $prior;

        $maxPages = max(1, (int) config('brain.enterprise_systems.max_pages', 50));
        $maxRecords = max(1, (int) config('brain.enterprise_systems.max_records_per_sync', 10000));
        $pageSize = max(1, min(500, (int) config('brain.enterprise_systems.page_size', 200)));

        $cfg = (array) ($this->conn['config_json'] ?? []);
        $rows = [];
        $seenKeys = [];
        $pagesUsed = 0;

        if ($this->service === 'sap') {
            $entities = $this->stringList($cfg['entity_sets'] ?? []);
            if ($entities === []) {
                throw new ConnectorException('no_scope', 'Select at least one SAP entity set before syncing.');
            }
            $watermarkField = is_string($cfg['watermark'] ?? null) && trim($cfg['watermark']) !== '' ? trim($cfg['watermark']) : null;
            $odataVersion = ($cfg['odata_version'] ?? 'v4') === 'v2' ? 'v2' : 'v4';
            $entityKeys = is_array($cfg['entity_keys'] ?? null) ? $cfg['entity_keys'] : [];

            foreach ($entities as $entitySet) {
                $since = $prior[$entitySet] ?? null;
                $highest = $since;
                $skip = 0;

                while (true) {
                    if ($pagesUsed >= $maxPages || count($rows) >= $maxRecords) {
                        $this->truncated = true;
                        break 2;
                    }

                    $pagesUsed++;
                    $page = $this->sap->fetchPage($this->conn, $this->secret, $entitySet, $pageSize, $skip, $watermarkField, $since, $odataVersion);
                    $batch = $page['records'];

                    if ($batch === []) {
                        break;
                    }

                    foreach ($batch as $rec) {
                        $id = $this->resolveSapId($rec, (array) ($entityKeys[$entitySet] ?? []));
                        $row = $this->normalizeRow($entitySet, $id, $rec, $watermarkField);
                        if (! isset($seenKeys[$row['_src_key']])) {
                            $seenKeys[$row['_src_key']] = true;
                            $rows[] = $row;
                        }
                        if ($watermarkField !== null && isset($rec[$watermarkField]) && $rec[$watermarkField] !== '') {
                            $w = (string) $rec[$watermarkField];
                            if ($highest === null || EnterpriseSystemRules::greaterWatermark($w, $highest)) {
                                $highest = $w;
                            }
                        }
                        if (count($rows) >= $maxRecords) {
                            $this->truncated = true;
                            break 3;
                        }
                    }

                    if (! $page['has_more']) {
                        break;
                    }
                    $skip += count($batch);
                }

                if ($highest !== null) {
                    $this->entityCheckpoints[$entitySet] = $highest;
                }
            }
        } elseif ($this->service === 'odoo') {
            $models = $this->stringList($cfg['models'] ?? []);
            if ($models === []) {
                throw new ConnectorException('no_scope', 'Select at least one Odoo model before syncing.');
            }
            $uid = $this->odoo->authenticate($this->conn, $this->secret);

            foreach ($models as $model) {
                $since = $prior[$model] ?? null;
                $highest = $since;
                $offset = 0;

                while (true) {
                    if ($pagesUsed >= $maxPages || count($rows) >= $maxRecords) {
                        $this->truncated = true;
                        break 2;
                    }

                    $pagesUsed++;
                    $batch = $this->odoo->searchRead($this->conn, $this->secret, $uid, $model, $pageSize, $offset, $since);

                    if ($batch === []) {
                        break;
                    }

                    foreach ($batch as $rec) {
                        $id = (string) ($rec['id'] ?? sha1(json_encode($rec) ?: ''));
                        $row = $this->normalizeRow($model, $id, $rec, 'write_date');
                        if (! isset($seenKeys[$row['_src_key']])) {
                            $seenKeys[$row['_src_key']] = true;
                            $rows[] = $row;
                        }
                        if (isset($rec['write_date']) && $rec['write_date'] !== '') {
                            $w = (string) $rec['write_date'];
                            if ($highest === null || EnterpriseSystemRules::greaterWatermark($w, $highest)) {
                                $highest = $w;
                            }
                        }
                        if (count($rows) >= $maxRecords) {
                            $this->truncated = true;
                            break 3;
                        }
                    }

                    if (count($batch) < $pageSize) {
                        break;
                    }
                    $offset += count($batch);
                }

                if ($highest !== null) {
                    $this->entityCheckpoints[$model] = $highest;
                }
            }
        } elseif ($this->service === 'servicenow') {
            $tables = $this->stringList($cfg['tables'] ?? []);
            if ($tables === []) {
                throw new ConnectorException('no_scope', 'Select at least one ServiceNow table before syncing.');
            }

            foreach ($tables as $table) {
                $since = $prior[$table] ?? null;
                $highest = $since;
                $offset = 0;

                while (true) {
                    if ($pagesUsed >= $maxPages || count($rows) >= $maxRecords) {
                        $this->truncated = true;
                        break 2;
                    }

                    $pagesUsed++;
                    $batch = $this->serviceNow->fetchTablePage($this->conn, $this->secret, $table, $pageSize, $offset, $since);

                    if ($batch === []) {
                        break;
                    }

                    foreach ($batch as $rec) {
                        $id = (string) ($rec['sys_id'] ?? $rec['number'] ?? sha1(json_encode($rec) ?: ''));
                        $row = $this->normalizeRow($table, $id, $rec, 'sys_updated_on');
                        if (! isset($seenKeys[$row['_src_key']])) {
                            $seenKeys[$row['_src_key']] = true;
                            $rows[] = $row;
                        }
                        if (isset($rec['sys_updated_on']) && $rec['sys_updated_on'] !== '') {
                            $w = (string) $rec['sys_updated_on'];
                            if ($highest === null || EnterpriseSystemRules::greaterWatermark($w, $highest)) {
                                $highest = $w;
                            }
                        }
                        if (count($rows) >= $maxRecords) {
                            $this->truncated = true;
                            break 3;
                        }
                    }

                    if (count($batch) < $pageSize) {
                        break;
                    }
                    $offset += count($batch);
                }

                if ($highest !== null) {
                    $this->entityCheckpoints[$table] = $highest;
                }
            }
        }

        if ($this->truncated) {
            $this->notes[] = 'Stopped at safety cap ('.$maxPages.' pages / '.$maxRecords.' records). Checkpoints were not advanced.';
        }

        return $rows;
    }

    /**
     * @param  array<string, string>  $rec
     * @return array<string, string>
     */
    private function normalizeRow(string $entity, string $id, array $rec, ?string $watermarkField): array
    {
        $key = EnterpriseSystemRules::boundedKey($this->service.':'.$entity.':'.$id);
        $updatedAt = '';

        if ($watermarkField !== null && isset($rec[$watermarkField]) && $rec[$watermarkField] !== '') {
            $updatedAt = $rec[$watermarkField];
        } else {
            foreach (['sys_updated_on', 'write_date', 'LastChangeDateTime', 'ChangedAt', 'ModifiedAt', 'updated_at', 'opened_at', 'date_order'] as $k) {
                if (! empty($rec[$k])) {
                    $updatedAt = $rec[$k];
                    break;
                }
            }
        }

        $state = '';
        foreach (['state', 'status', 'operational_status', 'payment_state', 'stage_id'] as $k) {
            if (! empty($rec[$k])) {
                $state = $rec[$k];
                break;
            }
        }

        $owner = '';
        foreach (['assigned_to', 'user_id', 'owner', 'department', 'department_id', 'assignment_group'] as $k) {
            if (! empty($rec[$k])) {
                $owner = $rec[$k];
                break;
            }
        }

        return $rec + [
            '_src_connection' => (string) $this->conn['id'],
            '_src_key' => $key,
            '_src_account' => (string) ($this->conn['name'] ?? ''),
            '_src_entity' => $entity,
            '_src_updated_at' => $updatedAt,
            '_src_state' => $state,
            '_src_owner' => $owner,
        ];
    }

    /**
     * @param  array<string, string>  $rec
     * @param  array<int, string>  $keyFields
     */
    private function resolveSapId(array $rec, array $keyFields): string
    {
        $parts = [];
        foreach ($keyFields as $kf) {
            if (isset($rec[$kf]) && $rec[$kf] !== '') {
                $parts[] = $rec[$kf];
            }
        }

        if ($parts !== []) {
            return implode('|', $parts);
        }

        foreach (['ID', 'id', 'Id', 'Key', 'key', 'ObjectID', 'SalesOrder', 'BusinessPartner', 'PurchaseOrder', 'DocumentNumber'] as $candidate) {
            if (isset($rec[$candidate]) && $rec[$candidate] !== '') {
                return $rec[$candidate];
            }
        }

        return sha1(json_encode($rec) ?: uniqid('sap_', true));
    }

    /** @return array<string, string> */
    private function decodeCheckpoints(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        if (is_array($decoded) && isset($decoded['entities']) && is_array($decoded['entities'])) {
            $out = [];
            foreach ($decoded['entities'] as $k => $v) {
                if (is_string($k) && is_string($v) && $v !== '') {
                    $out[$k] = $v;
                }
            }

            return $out;
        }

        return [];
    }

    /** @param mixed $list @return array<int, string> */
    private function stringList(mixed $list): array
    {
        if (! is_array($list)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(static fn ($v) => is_string($v) ? trim($v) : '', $list), static fn ($v) => $v !== '')));
    }
}
