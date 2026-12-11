<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\DatabaseConnectorSource;
use App\Repositories\DbConnectionRepository;
use App\Repositories\DbSyncRunRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Runs an approved mapping through the EXISTING ingestion pipeline.
 *
 * For each mapped table: DatabaseConnectorSource -> IngestionBatch ->
 * IngestionService::preview() (creates the import job + provenance) ->
 * IngestionService::commit() (writes hpbrain_operational_records, which the
 * Intelligence Engine already reads). No parallel pipeline.
 *
 * PRE-FLIGHT, every run, before a single row is read:
 *   1. the mapping is approved and its hash still matches what was approved;
 *   2. the schema of every table the mapping depends on is unchanged since
 *      approval (drift => blocked, connection flagged for review);
 *   3. the mapping still validates against the fresh schema;
 *   4. the chosen source organization still exists, is unique, and still has
 *      the name that was recorded (a changed or duplicated identity => blocked).
 * A blocked run reads NOTHING.
 */
final class ConnectorSyncService
{
    public function __construct(
        private readonly ConnectorService $connector,
        private readonly DbConnectionRepository $connections,
        private readonly DbSyncRunRepository $runs,
        private readonly MappingValidator $validator,
        private readonly MappingService $mappings,
        private readonly IngestionService $ingestion,
    ) {
    }

    /** Create the run record (queued). Refuses a second concurrent run. */
    public function queue(string $tenantId, string $connectionId, string $trigger, string $actorId): array
    {
        $row = $this->connector->require($tenantId, $connectionId);

        if (($row['mapping_status'] ?? '') !== 'approved') {
            throw new ConnectorException('mapping_not_approved', 'Approve the data mapping before syncing.', 409);
        }

        if ($this->runs->hasActive($tenantId, $connectionId)) {
            throw new ConnectorException('sync_in_progress', 'A sync is already running for this connection.', 409);
        }

        $org = (array) ($row['mapping']['source_organization'] ?? []);

        return $this->runs->create($tenantId, $connectionId, [
            'trigger_type' => $trigger, 'status' => 'queued', 'started_by' => $actorId,
            'source_org_label' => $org['name'] ?? ($row['mapping']['mode'] === 'single_tenant' ? 'Single-tenant database' : null),
            'source_org_value' => $org['value'] ?? null,
        ]);
    }

    /**
     * Execute a queued run. Expected failures are RECORDED on the run and
     * returned; only a retryable transient error sets `retryable`.
     *
     * @return array{status: string, retryable: bool}
     */
    public function run(string $tenantId, string $connectionId, string $runId): array
    {
        $started = microtime(true);
        $this->runs->update($tenantId, $runId, ['status' => 'running', 'started_at' => gmdate('Y-m-d H:i:s')]);
        $actor = (string) ($this->runs->find($tenantId, $runId)['started_by'] ?? 'system');

        try {
            $row = $this->connector->require($tenantId, $connectionId);
            $mapping = $this->approvedMapping($row);
            $db = $this->connector->open($row);
        } catch (ConnectorException $e) {
            return $this->fail($tenantId, $connectionId, $runId, $started, $e);
        }

        $details = [];
        $totals = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        $state = (array) ($row['sync_state'] ?? []);

        try {
            $schema = (new SchemaIntrospector($db, $row['schema_name'] ?? null))->discover();
            $this->preflight($row, $mapping, $schema, $db);
            $reader = new ScopedReader($db, $schema, $mapping);

            foreach (Mapping::enabledTables($mapping) as $table) {
                $details[] = $detail = $this->syncTable($tenantId, $row, $mapping, $schema, $reader, $table, $actor, $state);
                $totals['imported'] += $detail['imported'];
                $totals['updated'] += $detail['updated'];
                $totals['skipped'] += $detail['skipped'];
                $totals['errors'] += $detail['errors'];
            }
        } catch (ConnectorException $e) {
            $db->close();

            return $this->fail($tenantId, $connectionId, $runId, $started, $e, $details, $totals);
        } finally {
            $db->close();
        }

        $failedTables = count(array_filter($details, fn ($d) => $d['status'] === 'failed'));
        $status = match (true) {
            $failedTables === count($details) => 'failed',
            $failedTables > 0 || $totals['errors'] > 0 => 'partial',
            default => 'success',
        };

        $this->finish($tenantId, $connectionId, $runId, $started, $status, $details, $totals, $state,
            $status === 'failed' ? 'No table could be synced. See the table details.' : null);

        return ['status' => $status, 'retryable' => false];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function approvedMapping(array $row): array
    {
        $mapping = Mapping::normalize((array) ($row['mapping'] ?? []));

        if (($row['mapping_status'] ?? '') !== 'approved' || empty($row['mapping_hash']) || ! hash_equals((string) $row['mapping_hash'], Mapping::hash($mapping))) {
            throw new ConnectorException('mapping_not_approved', 'The mapping is not approved (or changed since approval). Preview and approve it again.');
        }

        return $mapping;
    }

    private function preflight(array $row, array $mapping, SchemaSnapshot $fresh, ExternalDatabase $db): void
    {
        $involved = $this->mappings->involvedTables($mapping);
        $approvedFp = (string) ($row['sync_state']['approved_fingerprint'] ?? '');

        if ($approvedFp === '' || $approvedFp !== $fresh->fingerprintOf($involved)) {
            $this->connections->update((string) $row['tenant_id'], (string) $row['id'], ['mapping_status' => 'needs_review', 'sync_enabled' => 0]);

            throw new ConnectorException('schema_changed', 'The source schema changed since the mapping was approved. Refresh the schema, review the mapping and approve it again.');
        }

        $check = $this->validator->validate($mapping, $fresh);

        if (! $check['valid']) {
            $this->connections->update((string) $row['tenant_id'], (string) $row['id'], ['mapping_status' => 'needs_review', 'sync_enabled' => 0]);

            throw new ConnectorException('mapping_invalid', 'The mapping no longer validates against the source schema.');
        }

        if ($mapping['mode'] === 'single_tenant' && ! $this->mappings->singleTenantPlausible($db, $fresh)) {
            throw new ConnectorException('mapping_invalid', 'The database now contains more than one organization, so single-tenant mode is no longer valid.');
        }

        if ($mapping['mode'] === 'multi_tenant') {
            $org = (new ScopedReader($db, $fresh, $mapping))->sourceOrganization();

            if ($org === null) {
                throw new ConnectorException('source_org_missing', 'The mapped source organization no longer exists in the source database. Ingestion stopped.');
            }

            if (isset($org['ambiguous'])) {
                throw new ConnectorException('source_org_conflict', 'The source organization identifier now matches more than one record. Ingestion stopped.');
            }

            $recorded = $mapping['source_organization']['name'] ?? null;

            if ($recorded !== null && ($org['name'] ?? null) !== null && trim((string) $org['name']) !== trim((string) $recorded)) {
                throw new ConnectorException('source_org_changed', 'The source organization\'s name changed since you mapped it. Confirm it is still the same organization and re-approve.');
            }
        }
    }

    /**
     * @return array<string, mixed> per-table result
     */
    private function syncTable(string $tenantId, array $row, array $mapping, SchemaSnapshot $schema, ScopedReader $reader, string $table, string $actor, array &$state): array
    {
        $t = $mapping['tables'][$table];
        $connId = (string) $row['id'];
        $dataset = DatabaseConnectorSource::datasetName($connId, $table);
        $sourceKey = DatabaseConnectorSource::sourceKey($connId, $table);
        $wm = $t['watermark_column'] ?? null;
        $prior = (array) ($state['tables'][$table] ?? []);
        $since = $wm !== null ? ($prior['checkpoint'] ?? null) : null;

        $detail = ['table' => $table, 'dataset' => $dataset, 'mode' => $since !== null ? 'incremental' : ($wm !== null ? 'initial' : 'full_refresh'),
            'status' => 'success', 'read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'truncated' => false, 'message' => null];

        try {
            $fieldMap = $this->fieldMap($t, $reader->keyColumns($table));
            $this->registerSource($tenantId, $sourceKey, $dataset, $row, $t, $fieldMap, $actor, $table);

            $source = new DatabaseConnectorSource($tenantId, $connId, $table, $sourceKey, $reader, (string) ($mapping['source_organization']['value'] ?? ''), $wm);
            $batch = $source->fetch($since);
            $detail['read'] = $batch->count();
            $detail['truncated'] = $source->truncated;

            $preview = $this->ingestion->preview($batch, $actor, $fieldMap);
            $result = $this->ingestion->commit((string) $preview['job']['id'], $batch, $fieldMap, $actor);

            $detail['imported'] = (int) $result['success'];
            $detail['updated'] = (int) ($result['updated'] ?? 0);
            $detail['skipped'] = (int) $result['skipped'];
            $detail['errors'] = (int) $result['errors'];
            $detail['import_job_id'] = $preview['job']['id'];

            if ($result['errors'] > 0) {
                $detail['status'] = $result['success'] + ($result['updated'] ?? 0) === 0 ? 'failed' : 'partial';
                $detail['message'] = 'Some rows could not be written. See the import log for job '.$preview['job']['id'].'.';
            } else {
                // Only a clean write advances the checkpoint; a failed table
                // re-reads the same window next time.
                $state['tables'][$table] = [
                    'checkpoint' => $source->resultCheckpoint() ?? $prior['checkpoint'] ?? null,
                    'last_synced_at' => gmdate('Y-m-d H:i:s'),
                    'rows' => ($prior['rows'] ?? 0) + $detail['imported'],
                ];
            }
        } catch (ConnectorException $e) {
            $detail['status'] = 'failed';
            $detail['message'] = $e->getMessage();
            $detail['errors'] = 1;
            Log::warning('db_connector.table_failed', ['connection' => $connId, 'table' => $table, 'code' => $e->errorCode]);
        } catch (\Throwable $e) {
            // Unexpected: log the class only (a driver message could echo secrets) and show a safe line.
            $detail['status'] = 'failed';
            $detail['message'] = 'An unexpected error stopped this table. It was logged for the administrator.';
            $detail['errors'] = 1;
            Log::error('db_connector.table_error', ['connection' => $connId, 'table' => $table, 'exception' => $e::class]);
        }

        return $detail;
    }

    /**
     * canonical field => source column, built ONLY from what the user mapped.
     *
     * @param  array<string, mixed>  $t
     * @param  array<int, string>  $keys
     * @return array<string, string>
     */
    public function fieldMap(array $t, array $keys): array
    {
        $f = (array) ($t['fields'] ?? []);
        $map = [
            'external_ref' => '_src_key',
            // A subject is what the record is ABOUT. When the user did not name
            // one, the record's own key is the honest answer — not a guess.
            'subject_ref'  => $f['subject'] ?? '_src_key',
        ];

        foreach (['measure' => 'measure', 'state' => 'state', 'category' => 'category', 'evidence_timestamp' => 'timestamp', 'owner' => 'owner', 'quantity' => 'quantity'] as $canonical => $key) {
            if (! empty($f[$key])) {
                $map[$canonical] = $f[$key];
            }
        }

        return $map;
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $t @param array<string, string> $fieldMap */
    private function registerSource(string $tenantId, string $sourceKey, string $dataset, array $row, array $t, array $fieldMap, string $actor, string $table): void
    {
        $config = [
            'dataset' => $dataset,
            'connection_id' => $row['id'],
            'source_table' => $table,
            'measure_optional' => true,
            'sync_mode' => 'upsert',
            'domain' => $t['domain'],
        ];

        if (in_array($t['domain'], ['academic', 'fees'], true)) {
            $config['dataset_role'] = $t['domain'];
        }

        $now = gmdate('Y-m-d H:i:s');
        $existing = DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)->where('source_key', $sourceKey)->first();
        $payload = [
            'display_name' => mb_substr(($row['name'] ?? 'Database').' · '.$table, 0, 255),
            'source_type' => 'dataset',
            'config' => json_encode($config),
            'field_map' => json_encode($fieldMap),
            'is_active' => 1,
            'updated_date' => $now,
        ];

        if ($existing) {
            DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)->where('source_key', $sourceKey)->update($payload);
        } else {
            DB::table('hpbrain_data_sources')->insert($payload + [
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(), 'tenant_id' => $tenantId, 'source_key' => $sourceKey,
                'created_by' => substr($actor, 0, 255), 'created_date' => $now,
            ]);
        }
    }

    /** @param array<int, array<string, mixed>> $details @param array<string, int> $totals */
    private function fail(string $tenantId, string $connId, string $runId, float $started, ConnectorException $e, array $details = [], array $totals = []): array
    {
        $blocked = in_array($e->errorCode, ['schema_changed', 'mapping_invalid', 'mapping_not_approved', 'source_org_missing', 'source_org_conflict', 'source_org_changed'], true);
        $retryable = in_array($e->errorCode, ['unreachable', 'query_timeout', 'connection_failed'], true);
        $credentials = in_array($e->errorCode, ['auth_failed', 'credentials_missing', 'credentials_unreadable'], true);

        if ($credentials || $retryable) {
            $this->connections->update($tenantId, $connId, [
                'status' => $credentials ? 'credentials_invalid' : 'unreachable', 'status_message' => $e->getMessage(),
            ]);
        }

        $this->finish($tenantId, $connId, $runId, $started, $blocked ? 'blocked' : 'failed', $details, $totals + ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 1], null, $e->getMessage(), $e->errorCode);

        return ['status' => $blocked ? 'blocked' : 'failed', 'retryable' => $retryable];
    }

    /**
     * @param  array<int, array<string, mixed>>  $details
     * @param  array<string, int>  $totals
     */
    private function finish(string $tenantId, string $connId, string $runId, float $started, string $status, array $details, array $totals, ?array $state, ?string $message, ?string $code = null): void
    {
        $this->runs->update($tenantId, $runId, [
            'status' => $status,
            'tables_detail' => $details,
            'records_imported' => $totals['imported'] ?? 0, 'records_updated' => $totals['updated'] ?? 0,
            'records_skipped' => $totals['skipped'] ?? 0, 'error_count' => $totals['errors'] ?? 0,
            'error_message' => $message === null ? null : mb_substr(($code ? "[{$code}] " : '').$message, 0, 1000),
            'finished_at' => gmdate('Y-m-d H:i:s'), 'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        $fields = ['last_sync_status' => $status];

        if (in_array($status, ['success', 'partial'], true)) {
            $fields['last_sync_at'] = gmdate('Y-m-d H:i:s');
            $fields['status'] = 'connected';
            $fields['status_message'] = null;
        }

        if ($state !== null) {
            // Re-read so the sync_state written by a concurrent preview/approval is not clobbered.
            $fresh = (array) ($this->connections->find($tenantId, $connId)['sync_state'] ?? []);
            $fields['sync_state'] = array_merge($fresh, ['tables' => $state['tables'] ?? ($fresh['tables'] ?? [])]);
        }

        $this->connections->update($tenantId, $connId, $fields);
    }
}
