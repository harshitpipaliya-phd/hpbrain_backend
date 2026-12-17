<?php

declare(strict_types=1);

namespace App\Domain\EnterpriseSystems;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\EnterpriseSystemSource;
use App\Repositories\EnterpriseSystemConnectionRepository;
use App\Repositories\EnterpriseSystemSyncRunRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Orchestration for Enterprise System Connectors (SAP OData, Odoo, ServiceNow).
 *
 * Tenant ids always come from the verified JWT via the controller. Secrets are encrypted
 * at rest with the app key and never returned or logged. All connections are read-only,
 * SSRF-guarded via NetworkGuard on every test, discovery, and sync.
 */
final class EnterpriseSystemService
{
    public function __construct(
        private readonly EnterpriseSystemConnectionRepository $connections,
        private readonly EnterpriseSystemSyncRunRepository $runs,
        private readonly IngestionService $ingestion,
    ) {
    }

    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_esys_connections') && Schema::hasTable('hpbrain_esys_sync_runs');
    }

    public function assertReady(): void
    {
        if (! $this->ready()) {
            throw new ConnectorException(
                'migration_pending',
                'Enterprise system connectors need a one-time database update. Ask an administrator to run the pending migrations.',
                409,
            );
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function list(string $tenantId, string $service): array
    {
        $service = EnterpriseSystemRules::assertService($service);
        $this->assertReady();

        return array_map(fn ($r) => $this->view($r), $this->connections->listForService($tenantId, $service));
    }

    /** @return array<string, mixed> */
    public function hubSummary(string $tenantId): array
    {
        if (! $this->ready()) {
            return ['ready' => false, 'connections' => []];
        }

        return [
            'ready' => true,
            'connections' => array_map(fn ($r) => $this->view($r), $this->connections->listAll($tenantId)),
        ];
    }

    /** @return array<string, mixed> */
    public function require(string $tenantId, string $service, string $id): array
    {
        $service = EnterpriseSystemRules::assertService($service);
        $this->assertReady();

        return $this->connections->find($tenantId, $service, $id)
            ?? throw new ConnectorException('not_found', 'Connection not found.', 404);
    }

    public function nameTaken(string $tenantId, string $service, string $name, ?string $exceptId = null): bool
    {
        $service = EnterpriseSystemRules::assertService($service);
        $this->assertReady();

        return $this->connections->nameTaken($tenantId, $service, $name, $exceptId);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function create(string $tenantId, string $service, string $actor, array $in): array
    {
        $service = EnterpriseSystemRules::assertService($service);
        $this->assertReady();
        $this->assertDestination($service, (string) $in['base_url']);

        $row = $this->connections->create($tenantId, [
            'service' => $service,
            'name' => $in['name'],
            'base_url' => $in['base_url'],
            'auth_type' => $in['auth_type'],
            'auth_header_name' => $in['auth_type'] === 'api_key_header' ? ($in['auth_header_name'] ?? null) : null,
            'username' => ($in['username'] ?? '') !== '' ? $in['username'] : null,
            'secret_encrypted' => ($in['secret'] ?? '') !== '' ? app('encrypter')->encryptString((string) $in['secret']) : null,
            'config_json' => (array) ($in['config'] ?? []),
            'status' => 'untested',
            'created_by' => substr($actor, 0, 64),
        ]);

        return $row;
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function update(string $tenantId, string $service, string $id, array $in): array
    {
        $service = EnterpriseSystemRules::assertService($service);
        $existing = $this->require($tenantId, $service, $id);
        $this->assertDestination($service, (string) $in['base_url']);

        $fields = [
            'name' => $in['name'],
            'base_url' => $in['base_url'],
            'auth_type' => $in['auth_type'],
            'auth_header_name' => $in['auth_type'] === 'api_key_header' ? ($in['auth_header_name'] ?? null) : null,
            'username' => ($in['username'] ?? '') !== '' ? $in['username'] : null,
            'config_json' => (array) ($in['config'] ?? []),
        ];

        if (($in['secret'] ?? '') !== '') {
            $fields['secret_encrypted'] = app('encrypter')->encryptString((string) $in['secret']);
        }

        $changed = array_key_exists('secret_encrypted', $fields);
        foreach (['base_url', 'auth_type', 'auth_header_name', 'username', 'config_json'] as $k) {
            $changed = $changed || json_encode($existing[$k] ?? null) !== json_encode($fields[$k] ?? null);
        }

        if ($changed) {
            $fields['checkpoint_json'] = null;
            $fields['status'] = 'untested';
            $fields['status_message'] = null;
        }

        return $this->connections->update($tenantId, $id, $fields) ?? [];
    }

    public function delete(string $tenantId, string $service, string $id): void
    {
        $service = EnterpriseSystemRules::assertService($service);
        $this->require($tenantId, $service, $id);
        $this->connections->delete($tenantId, $service, $id);
    }

    /** @return array<string, mixed> */
    public function test(string $tenantId, string $service, string $id): array
    {
        $service = EnterpriseSystemRules::assertService($service);
        $row = $this->require($tenantId, $service, $id);
        $secret = $this->openSecret($row);

        $client = match ($service) {
            'sap' => app(SapClient::class),
            'odoo' => app(OdooClient::class),
            'servicenow' => app(ServiceNowClient::class),
        };

        try {
            $result = $client->test($row, $secret);
        } catch (ConnectorException $e) {
            $this->connections->update($tenantId, $id, [
                'status' => 'error',
                'status_message' => mb_substr($e->getMessage(), 0, 500),
            ]);

            return [
                'ok' => false,
                'error' => $e->errorCode,
                'message' => $e->getMessage(),
                'status' => $client->http()->lastStatus,
                'sample' => [],
            ];
        } catch (\Throwable $e) {
            Log::error('enterprise_systems.test_error', ['service' => $service, 'exception' => $e::class]);

            return [
                'ok' => false,
                'error' => 'connector_error',
                'message' => 'The test could not be completed. It was logged for the administrator.',
                'status' => null,
                'sample' => [],
            ];
        }

        $this->connections->update($tenantId, $id, ['status' => 'connected', 'status_message' => null]);

        return $result;
    }

    /** @return array<string, mixed> */
    public function discover(string $tenantId, string $service, string $id): array
    {
        $service = EnterpriseSystemRules::assertService($service);
        $row = $this->require($tenantId, $service, $id);
        $secret = $this->openSecret($row);

        $result = match ($service) {
            'sap' => app(SapClient::class)->discover($row, $secret),
            'odoo' => app(OdooClient::class)->discover($row, $secret),
            'servicenow' => app(ServiceNowClient::class)->discover($row, $secret),
        };

        if ($service === 'sap') {
            // Persist detected OData version & key properties per entity set to support incremental sync.
            $cfg = (array) ($row['config_json'] ?? []);
            $cfg['odata_version'] = $result['odata_version'];
            $keys = [];
            foreach ($result['entity_sets'] as $es) {
                $keys[$es['name']] = $es['keys'] ?? [];
            }
            $cfg['entity_keys'] = $keys;
            $this->connections->update($tenantId, $id, ['config_json' => $cfg, 'status' => 'connected', 'status_message' => null]);
        } else {
            $this->connections->update($tenantId, $id, ['status' => 'connected', 'status_message' => null]);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function queueSync(string $tenantId, string $service, string $id, string $actor): array
    {
        $service = EnterpriseSystemRules::assertService($service);
        $row = $this->require($tenantId, $service, $id);
        $this->assertScopeSelected($service, (array) ($row['config_json'] ?? []));

        if (! $this->connections->claimSync($tenantId, $id)) {
            throw new ConnectorException('sync_active', 'A sync is already running for this connection.', 409);
        }

        return $this->runs->create($tenantId, $id, $service, 'manual', $actor);
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int} */
    public function run(string $tenantId, string $service, string $id, string $runId, string $actor): array
    {
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        $row = $this->connections->find($tenantId, $service, $id);

        if ($row === null) {
            return $out;
        }

        $t0 = microtime(true);
        $this->runs->update($tenantId, $runId, ['status' => 'running', 'started_at' => gmdate('Y-m-d H:i:s')]);
        $runFields = [];

        try {
            $secret = $this->openSecret($row);
            $source = new EnterpriseSystemSource(
                $tenantId,
                $service,
                $row,
                $secret,
                app(SapClient::class),
                app(OdooClient::class),
                app(ServiceNowClient::class),
            );

            $sinceRaw = ! empty($row['checkpoint_json']) ? json_encode($row['checkpoint_json']) : null;
            $batch = $source->fetch($sinceRaw ?: null);
            $read = $batch->count();
            $out = ['read' => $read] + $this->commit($row, $service, $batch, $actor);
            $clean = $out['errors'] === 0;
            $notes = $source->notes;

            if (! $clean) {
                $notes[] = 'Some records could not be written. See the import log.';
            }

            $fields = [
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_status' => $clean ? 'success' : ($out['imported'] + $out['updated'] > 0 ? 'partial' : 'failed'),
                'last_sync_message' => mb_substr(implode(' ', $notes ?: [$read.' record(s) read.']), 0, 500),
                'record_count' => $this->recordCount($tenantId, $service, $id),
                'status' => 'connected',
                'status_message' => null,
            ];

            if ($clean && ! $source->truncated && $source->resultEntityCheckpoints() !== []) {
                $fields['checkpoint_json'] = ['entities' => $source->resultEntityCheckpoints()];
            }

            $this->connections->update($tenantId, $id, $fields);
            $runFields = [
                'status' => $clean ? 'success' : 'partial',
                'records_read' => $read,
                'records_imported' => $out['imported'],
                'records_updated' => $out['updated'],
                'records_skipped' => $out['skipped'],
                'error_count' => $out['errors'],
            ];
        } catch (ConnectorException $e) {
            $out['errors'] = 1;
            $msg = mb_substr($e->getMessage(), 0, 500);
            $this->connections->update($tenantId, $id, [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => $msg,
                'status' => 'error',
                'status_message' => $msg,
            ]);
            $runFields = ['status' => 'failed', 'error_count' => 1, 'error_message' => mb_substr($e->getMessage(), 0, 1000)];
        } catch (\Throwable $e) {
            Log::error('enterprise_systems.sync_error', ['service' => $service, 'exception' => $e::class]);
            $out['errors'] = 1;
            $msg = 'The sync stopped unexpectedly and was logged for the administrator.';
            $this->connections->update($tenantId, $id, [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => $msg,
            ]);
            $runFields = ['status' => 'failed', 'error_count' => 1, 'error_message' => $msg];
        }

        $this->runs->update($tenantId, $runId, $runFields + [
            'finished_at' => gmdate('Y-m-d H:i:s'),
            'duration_ms' => (int) ((microtime(true) - $t0) * 1000),
        ]);

        return $out;
    }

    /** The connection as returned by the API. NEVER includes secret_encrypted. @param array<string, mixed> $row @return array<string, mixed> */
    public function view(array $row): array
    {
        $cfg = (array) ($row['config_json'] ?? []);
        unset($cfg['entity_keys']);

        return [
            'id' => $row['id'],
            'service' => $row['service'],
            'name' => $row['name'],
            'base_url' => EnterpriseSystemRules::normaliseBaseUrl((string) $row['base_url']),
            'auth_type' => $row['auth_type'],
            'auth_header_name' => $row['auth_header_name'],
            'username' => $row['username'],
            'has_secret' => ! empty($row['secret_encrypted']),
            'config' => (object) $cfg,
            'status' => $row['status'],
            'status_message' => $row['status_message'],
            'last_sync_at' => $row['last_sync_at'],
            'last_sync_status' => $row['last_sync_status'],
            'last_sync_message' => $row['last_sync_message'],
            'record_count' => (int) $row['record_count'],
            'created_date' => $row['created_date'],
        ];
    }

    /** @param array<string, mixed> $row @return array{imported: int, updated: int, skipped: int, errors: int} */
    private function commit(array $row, string $service, IngestionBatch $batch, string $actor): array
    {
        if ($batch->count() === 0) {
            return ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        }

        $tenantId = (string) $row['tenant_id'];
        $fieldMap = [
            'external_ref' => '_src_key',
            'subject_ref' => '_src_key',
            'category' => '_src_entity',
            'evidence_timestamp' => '_src_updated_at',
            'state' => '_src_state',
            'owner' => '_src_owner',
        ];
        $this->registerSource($tenantId, $service, $row, $fieldMap, $actor);
        $preview = $this->ingestion->preview($batch, $actor, $fieldMap);
        $res = $this->ingestion->commit((string) $preview['job']['id'], $batch, $fieldMap, $actor);

        return [
            'imported' => (int) $res['success'],
            'updated' => (int) ($res['updated'] ?? 0),
            'skipped' => (int) $res['skipped'],
            'errors' => (int) $res['errors'],
        ];
    }

    /** @param array<string, mixed> $row @param array<string, string> $fieldMap */
    private function registerSource(string $tenantId, string $service, array $row, array $fieldMap, string $actor): void
    {
        $id = (string) $row['id'];
        $sourceKey = EnterpriseSystemSource::sourceKey($service, $id);
        $now = gmdate('Y-m-d H:i:s');
        $label = match ($service) {
            'sap' => 'SAP OData',
            'odoo' => 'Odoo',
            'servicenow' => 'ServiceNow',
            default => strtoupper($service),
        };
        $payload = [
            'display_name' => mb_substr($label.' · '.$row['name'], 0, 255),
            'source_type' => 'dataset',
            'config' => json_encode([
                'dataset' => EnterpriseSystemSource::datasetName($service, $id),
                'connection_id' => $id,
                'service' => $service,
                'measure_optional' => true,
                'sync_mode' => 'upsert',
                'domain' => 'operations',
            ]),
            'field_map' => json_encode($fieldMap),
            'is_active' => 1,
            'updated_date' => $now,
        ];

        if (DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)->where('source_key', $sourceKey)->exists()) {
            DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)->where('source_key', $sourceKey)->update($payload);
        } else {
            DB::table('hpbrain_data_sources')->insert($payload + [
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(),
                'tenant_id' => $tenantId,
                'source_key' => $sourceKey,
                'created_by' => substr($actor, 0, 255),
                'created_date' => $now,
            ]);
        }
    }

    private function recordCount(string $tenantId, string $service, string $id): int
    {
        return Schema::hasTable('hpbrain_operational_records')
            ? DB::table('hpbrain_operational_records')
                ->where('tenant_id', $tenantId)
                ->where('dataset', EnterpriseSystemSource::datasetName($service, $id))
                ->count()
            : 0;
    }

    private function assertDestination(string $service, string $baseUrl): void
    {
        $parts = EnterpriseSystemRules::parseBaseUrl($baseUrl);

        if (is_string($parts)) {
            throw new ConnectorException('bad_url', $parts);
        }

        if ($service === 'servicenow') {
            EnterpriseSystemRules::assertServiceNowHost($parts['host']);
        }

        if (filter_var(trim($parts['host'], '[]'), FILTER_VALIDATE_IP)) {
            app(NetworkGuard::class)->assertAllowed($parts['host'], $parts['port']);
        }
    }

    /** @param array<string, mixed> $cfg */
    private function assertScopeSelected(string $service, array $cfg): void
    {
        $key = match ($service) {
            'sap' => 'entity_sets',
            'odoo' => 'models',
            'servicenow' => 'tables',
            default => 'items',
        };

        $items = array_filter((array) ($cfg[$key] ?? []), static fn ($v) => is_string($v) && trim($v) !== '');

        if ($items === []) {
            throw new ConnectorException('no_scope', 'Choose at least one entity, model, or table before syncing.');
        }
    }

    /** @param array<string, mixed> $row */
    private function openSecret(array $row): string
    {
        $sealed = (string) ($row['secret_encrypted'] ?? '');

        if ($sealed === '') {
            throw new ConnectorException('credentials_missing', 'No credential is stored for this connection. Edit the connection and enter it.');
        }

        try {
            return app('encrypter')->decryptString($sealed);
        } catch (\Throwable) {
            throw new ConnectorException('credentials_unreadable', 'The stored credential could not be decrypted. Re-enter it.');
        }
    }
}
