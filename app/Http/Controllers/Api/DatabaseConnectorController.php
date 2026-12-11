<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\ConnectorService;
use App\Domain\DatabaseConnector\ConnectorSyncService;
use App\Domain\DatabaseConnector\Mapping;
use App\Domain\DatabaseConnector\MappingService;
use App\Domain\DatabaseConnector\MappingValidator;
use App\Domain\DatabaseConnector\OrganizationDiscovery;
use App\Http\Controllers\Controller;
use App\Jobs\RunDatabaseSyncJob;
use App\Repositories\DbConnectionRepository;
use App\Repositories\DbSyncRunRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Universal SQL Database Connector API.
 *
 * TENANT ISOLATION. No route carries a tenant id. Every call uses
 * $this->tenantId($request) — the tenant in the VERIFIED token — and every
 * repository query includes it, so a connection id from another organization is
 * indistinguishable from one that does not exist (404). Source organization
 * ids, table names and column names in a request body are never trusted: they
 * are re-checked against the discovered schema and the approved mapping.
 *
 * The browser never talks to the external database; it only ever calls this API.
 * Credentials are accepted on create/rotate and never returned.
 */
final class DatabaseConnectorController extends Controller
{
    public function __construct(
        private readonly ConnectorService $connector,
        private readonly MappingService $mappings,
        private readonly ConnectorSyncService $sync,
        private readonly DbConnectionRepository $connections,
        private readonly DbSyncRunRepository $runs,
        private readonly MappingValidator $validator,
    ) {
    }

    /** GET db-connectors/drivers — what this server can actually connect to. */
    public function drivers(): JsonResponse
    {
        return response()->json(['drivers' => $this->connector->drivers()->describe()]);
    }

    /** GET db-connectors/context — the Brain organization every connection will belong to. */
    public function context(Request $request): JsonResponse
    {
        $tenant = $this->tenantId($request);
        $name = Schema::hasTable('hpbrain_tenants') ? DB::table('hpbrain_tenants')->where('id', $tenant)->value('name') : null;

        return response()->json(['organization' => ['id' => $tenant, 'name' => $name ?: 'Organization '.$tenant]]);
    }

    /** POST db-connectors/test — test unsaved credentials. Nothing is stored. */
    public function testUnsaved(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $result = $this->connector->testInput($this->connectionInput($request));
            $this->audit($request, 'test_unsaved', null, ['driver' => $result['driver']]);

            return response()->json($result);
        });
    }

    public function index(Request $request): JsonResponse
    {
        $tenant = $this->tenantId($request);

        return response()->json(['connections' => array_map(fn ($r) => $this->present($r), $this->connections->list($tenant))]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $tenant = $this->tenantId($request);
            $result = $this->connector->create($tenant, $this->actorId($request), $this->connectionInput($request));
            $this->audit($request, 'create', $result['connection']['id'], ['name' => $result['connection']['name'], 'driver' => $result['connection']['driver']]);

            return response()->json(['connection' => $this->present($result['connection']), 'test' => $result['test']], 201);
        });
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->guard(fn () => response()->json(['connection' => $this->present($this->connector->require($this->tenantId($request), $id))]));
    }

    /** PATCH db-connections/{id} — rename, retarget, or rotate credentials. */
    public function update(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $tenant = $this->tenantId($request);
            $input = $request->only(['name', 'driver', 'host', 'port', 'database', 'schema', 'username', 'password', 'options']);
            $row = $this->connector->update($tenant, $id, $input);
            $this->audit($request, ! empty($input['password']) || ! empty($input['username']) ? 'rotate_credentials' : 'update', $id, ['fields' => array_keys(array_diff_key($input, ['password' => 1, 'username' => 1]))]);

            return response()->json(['connection' => $this->present($row)]);
        });
    }

    /** DELETE db-connections/{id} — disconnect: secret erased, syncing stopped, imported records kept. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $this->connector->disconnect($this->tenantId($request), $id);
            $this->audit($request, 'disconnect', $id);

            return response()->json(['disconnected' => true]);
        });
    }

    public function test(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $result = $this->connector->test($this->tenantId($request), $id);
            $this->audit($request, 'test', $id);

            return response()->json($result);
        });
    }

    /** POST db-connections/{id}/discover — (re)read table, column and key metadata. */
    public function discover(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $tenant = $this->tenantId($request);
            $found = $this->connector->discover($tenant, $id);
            $this->audit($request, 'discover', $id, ['tables' => count($found['snapshot']->tables)]);

            return response()->json(['schema_changed' => $found['schema_changed']] + $this->schemaPayload($found['snapshot']));
        });
    }

    /** GET db-connections/{id}/schema — the stored discovery result plus wizard hints. */
    public function schema(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $row = $this->connector->require($this->tenantId($request), $id);
            $snap = $this->connector->snapshotOf($row);

            if ($snap === null) {
                throw new ConnectorException('schema_not_discovered', 'Discover the schema first.', 409);
            }

            return response()->json($this->schemaPayload($snap));
        });
    }

    /** GET db-connections/{id}/organizations — bounded list of candidate source organizations. */
    public function organizations(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $row = $this->connector->require($this->tenantId($request), $id);
            $snap = $this->requireSnapshot($row);
            $data = $request->validate([
                'table' => ['required', 'string', 'max:191'], 'pk_column' => ['required', 'string', 'max:191'],
                'name_column' => ['nullable', 'string', 'max:191'], 'search' => ['nullable', 'string', 'max:100'],
            ]);

            $db = $this->connector->open($row);

            try {
                $result = (new OrganizationDiscovery($snap))->listOrganizations($db, $data['table'], $data['pk_column'], $data['name_column'] ?? null, $data['search'] ?? null);
            } finally {
                $db->close();
            }

            return response()->json($result);
        });
    }

    /** GET db-connections/{id}/organizations/related?value= — row counts per related table. */
    public function relatedRecords(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $row = $this->connector->require($this->tenantId($request), $id);
            $snap = $this->requireSnapshot($row);
            $value = (string) $request->validate(['value' => ['required', 'string', 'max:191']])['value'];

            $db = $this->connector->open($row);

            try {
                $related = (new OrganizationDiscovery($snap))->relatedCounts($db, $value);
            } finally {
                $db->close();
            }

            return response()->json(['related' => $related]);
        });
    }

    public function showMapping(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $row = $this->connector->require($this->tenantId($request), $id);
            $mapping = is_array($row['mapping'] ?? null) ? Mapping::normalize($row['mapping']) : null;

            return response()->json([
                'mapping' => $mapping, 'mapping_status' => $row['mapping_status'], 'mapping_hash' => $mapping ? Mapping::hash($mapping) : null,
                'approved_at' => $row['approved_at'], 'approved_by' => $row['approved_by'],
            ]);
        });
    }

    public function saveMapping(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $result = $this->mappings->save($this->tenantId($request), $id, (array) $request->input('mapping', []));
            $this->audit($request, 'save_mapping', $id, ['tables' => count(Mapping::enabledTables($result['mapping'])), 'mode' => $result['mapping']['mode']]);

            return response()->json($result);
        });
    }

    public function validateMapping(Request $request, string $id): JsonResponse
    {
        return $this->guard(fn () => response()->json($this->mappings->validate($this->tenantId($request), $id)));
    }

    public function preview(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $result = $this->mappings->preview($this->tenantId($request), $id);
            $this->audit($request, 'preview', $id, ['tables' => count($result['tables']), 'errors' => count($result['errors'])]);

            return response()->json($result);
        });
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $data = $request->validate(['confirm' => ['required', 'boolean'], 'mapping_hash' => ['required', 'string', 'size:64']]);
            $row = $this->mappings->approve($this->tenantId($request), $id, $this->actorId($request), (bool) $data['confirm'], $data['mapping_hash']);
            $this->audit($request, 'approve_mapping', $id, ['mapping_hash' => $data['mapping_hash']]);

            return response()->json(['connection' => $this->present($row)]);
        });
    }

    /** POST db-connections/{id}/sync — queue a manual sync. */
    public function syncNow(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $tenant = $this->tenantId($request);
            $run = $this->sync->queue($tenant, $id, 'manual', $this->actorId($request));
            $this->audit($request, 'sync', $id, ['run' => $run['id']]);
            RunDatabaseSyncJob::dispatch($tenant, $id, $run['id']);

            return response()->json(['run' => $this->runs->find($tenant, $run['id'])], 202);
        });
    }

    /** PATCH db-connections/{id}/schedule — enable/disable the recurring sync. */
    public function schedule(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $tenant = $this->tenantId($request);
            $row = $this->connector->require($tenant, $id);
            $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

            if ($enabled && $row['mapping_status'] !== 'approved') {
                throw new ConnectorException('mapping_not_approved', 'Approve the data mapping before scheduling syncs.', 409);
            }

            $row = $this->connections->update($tenant, $id, ['sync_enabled' => $enabled ? 1 : 0]);
            $this->audit($request, $enabled ? 'schedule_on' : 'schedule_off', $id);

            return response()->json(['connection' => $this->present($row)]);
        });
    }

    public function syncRuns(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $tenant = $this->tenantId($request);
            $this->connector->require($tenant, $id);

            return response()->json(['runs' => $this->runs->history($tenant, $id)]);
        });
    }

    // ---------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function connectionInput(Request $request): array
    {
        return $request->only(['name', 'driver', 'host', 'port', 'database', 'schema', 'username', 'password', 'options']);
    }

    private function requireSnapshot(array $row): \App\Domain\DatabaseConnector\SchemaSnapshot
    {
        return $this->connector->snapshotOf($row)
            ?? throw new ConnectorException('schema_not_discovered', 'Discover the schema first.', 409);
    }

    /** @return array<string, mixed> */
    private function schemaPayload(\App\Domain\DatabaseConnector\SchemaSnapshot $snap): array
    {
        $disc = new OrganizationDiscovery($snap);
        $tables = [];

        foreach ($snap->tables as $name => $meta) {
            $tables[] = [
                'name' => $name, 'type' => $meta['type'],
                'columns' => array_map(fn ($c, $m) => ['name' => $c, 'type' => $m['type'], 'category' => $m['category'], 'nullable' => $m['nullable']], array_keys($meta['columns']), $meta['columns']),
                'primary_key' => $meta['primary_key'], 'foreign_keys' => $meta['foreign_keys'],
                'tenant_columns' => $disc->tenantColumns($name),
                'sensitive_columns' => array_values(array_filter(array_keys($meta['columns']), fn ($c) => \App\Domain\DatabaseConnector\Masker::isSecret($c))),
            ];
        }

        return ['table_count' => count($tables), 'tables' => $tables, 'organization_tables' => $disc->organizationTables(), 'fingerprint' => $snap->fingerprint()];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function present(array $row): array
    {
        $mapping = is_array($row['mapping'] ?? null) ? $row['mapping'] : null;
        $org = (array) ($mapping['source_organization'] ?? []);
        $options = (array) ($row['options'] ?? []);
        unset($options['ssl_ca']);
        $tenant = (string) $row['tenant_id'];
        // Datasets are named dbc_<first 8 hex of the connection id>_<table>. A
        // half-open range on the (tenant, dataset) index avoids LIKE, whose
        // underscore is a wildcard and whose escape syntax differs per engine.
        $prefix = 'dbc_'.substr(str_replace('-', '', (string) $row['id']), 0, 8).'_';
        $records = Schema::hasTable('hpbrain_operational_records')
            ? DB::table('hpbrain_operational_records')->where('tenant_id', $tenant)
                ->where('dataset', '>=', $prefix)->where('dataset', '<', substr($prefix, 0, -1).'`')->count() : 0;

        return [
            'id' => $row['id'], 'name' => $row['name'], 'driver' => $row['driver'],
            'host_label' => $row['driver'] === 'sqlite' ? 'local file · '.$row['database_name'] : $row['host'].':'.$row['port'].'/'.$row['database_name'],
            'host' => $row['host'], 'port' => $row['port'], 'database' => $row['database_name'], 'schema' => $row['schema_name'],
            'username_hint' => $row['username_hint'], 'options' => $options, 'has_credentials' => ! empty($row['secret_encrypted']),
            'status' => $row['status'], 'status_message' => $row['status_message'], 'last_tested_at' => $row['last_tested_at'],
            'schema_discovered_at' => $row['schema_discovered_at'],
            'mapping_status' => $row['mapping_status'], 'mapped_tables' => $mapping ? count(Mapping::enabledTables($mapping)) : 0,
            'mapping_mode' => $mapping['mode'] ?? null,
            'source_organization' => $mapping ? ['name' => $org['name'] ?? null, 'value' => $org['value'] ?? null, 'table' => $org['table'] ?? null] : null,
            'approved_at' => $row['approved_at'],
            'sync_enabled' => (bool) $row['sync_enabled'], 'last_sync_at' => $row['last_sync_at'], 'last_sync_status' => $row['last_sync_status'],
            'record_count' => $records,
            'brain_organization_id' => $tenant, 'created_date' => $row['created_date'],
        ];
    }

    private function audit(Request $request, string $action, ?string $entityId, array $changes = []): void
    {
        try {
            if (! Schema::hasTable('hpbrain_audit_logs')) {
                return;
            }

            DB::table('hpbrain_audit_logs')->insert([
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(), 'tenant_id' => $this->tenantId($request),
                'entity_type' => 'db_connection', 'entity_id' => substr($entityId ?? '-', 0, 36),
                'action' => 'db_connector.'.$action, 'actor_id' => substr($this->actorId($request), 0, 36), 'actor_name' => substr($this->actorId($request), 0, 36),
                // Callers pass only non-secret facts; strip anything credential-shaped regardless.
                'changes' => json_encode(array_diff_key($changes, array_flip(['password', 'username', 'secret', 'dsn']))),
                'ip_address' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 255), 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('db_connector.audit_failed', ['exception' => $e::class]);
        }
    }

    /** Uniform, secret-free error mapping. */
    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (ConnectorException $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Class name only: a driver message can echo hosts/users/DSN fragments.
            Log::error('db_connector.unexpected', ['exception' => $e::class]);

            return response()->json(['error' => 'connector_error', 'message' => 'The request could not be completed. It was logged for the administrator.'], 500);
        }
    }
}
