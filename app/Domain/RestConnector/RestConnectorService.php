<?php

declare(strict_types=1);

namespace App\Domain\RestConnector;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\RestSource;
use App\Repositories\RestConnectionRepository;
use App\Repositories\RestSyncRunRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Generic REST API connector: configuration, test, sync and webhook ingestion.
 *
 * Tenant: always the VERIFIED token's (or, for the webhook, the connection ROW's) — never a
 * request/payload field. Secrets (API credential, webhook signing secret) are sealed with the
 * application key and are never returned; the webhook secret is shown once, on creation/rotation.
 */
final class RestConnectorService
{
    public function __construct(
        private readonly RestConnectionRepository $connections,
        private readonly RestSyncRunRepository $runs,
        private readonly IngestionService $ingestion,
    ) {
    }

    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_rest_connections') && Schema::hasTable('hpbrain_rest_sync_runs');
    }

    public function assertReady(): void
    {
        if (! $this->ready()) {
            throw new ConnectorException('migration_pending', 'The REST connector needs a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function list(string $tenantId): array
    {
        $this->assertReady();

        return array_map(fn ($r) => $this->view($r), $this->connections->list($tenantId));
    }

    /** @return array<string, mixed> */
    public function require(string $tenantId, string $id): array
    {
        $this->assertReady();

        return $this->connections->find($tenantId, $id) ?? throw new ConnectorException('not_found', 'Connection not found.', 404);
    }

    public function nameTaken(string $tenantId, string $name, ?string $exceptId): bool
    {
        $this->assertReady();

        return $this->connections->nameTaken($tenantId, $name, $exceptId);
    }

    /**
     * @param  array<string, mixed>  $in  validated, normalised input (see RestConnectorController)
     * @return array{row: array<string, mixed>, webhook_secret: ?string}
     */
    public function create(string $tenantId, string $actor, array $in): array
    {
        $this->assertReady();
        $this->assertDestination((string) $in['base_url']);
        $webhook = ! empty($in['webhook_enabled']) ? $this->newWebhookSecret() : null;

        $row = $this->connections->create($tenantId, $this->columns($in) + [
            'auth_secret_encrypted' => $in['auth_type'] !== 'none' && ($in['auth_secret'] ?? '') !== '' ? app('encrypter')->encryptString((string) $in['auth_secret']) : null,
            'webhook_enabled' => $webhook !== null ? 1 : 0,
            'webhook_secret_encrypted' => $webhook !== null ? app('encrypter')->encryptString($webhook) : null,
            'status' => 'untested',
            'created_by' => substr($actor, 0, 64),
        ]);

        return ['row' => $row, 'webhook_secret' => $webhook];
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{row: array<string, mixed>, webhook_secret: ?string}
     */
    public function update(string $tenantId, string $id, array $in): array
    {
        $existing = $this->require($tenantId, $id);
        $this->assertDestination((string) $in['base_url']);
        $fields = $this->columns($in);

        if ($in['auth_type'] === 'none') {
            $fields['auth_secret_encrypted'] = null;
        } elseif (($in['auth_secret'] ?? '') !== '') {
            $fields['auth_secret_encrypted'] = app('encrypter')->encryptString((string) $in['auth_secret']);
        }

        // Anything that changes where we read from invalidates the saved checkpoint and the last test.
        $changed = array_key_exists('auth_secret_encrypted', $fields);

        foreach (['base_url', 'request_path', 'query_params_json', 'records_path', 'id_field', 'updated_field', 'pagination_type', 'pagination_params_json'] as $k) {
            $changed = $changed || json_encode($existing[$k] ?? null) !== json_encode($fields[$k] ?? null);
        }

        if ($changed) {
            $fields['checkpoint_json'] = null;
            $fields['status'] = 'untested';
            $fields['status_message'] = null;
        }

        $secret = null;
        $wantHook = ! empty($in['webhook_enabled']);

        if ($wantHook && empty($existing['webhook_secret_encrypted'])) {
            $secret = $this->newWebhookSecret();
            $fields['webhook_secret_encrypted'] = app('encrypter')->encryptString($secret);
        }

        $fields['webhook_enabled'] = $wantHook ? 1 : 0;

        return ['row' => $this->connections->update($tenantId, $id, $fields), 'webhook_secret' => $secret];
    }

    public function delete(string $tenantId, string $id): void
    {
        $this->require($tenantId, $id);
        $this->connections->delete($tenantId, $id);
    }

    /** New signing secret; enables the webhook. The old secret stops working immediately. @return array{row: array<string, mixed>, webhook_secret: string} */
    public function rotateWebhook(string $tenantId, string $id): array
    {
        $this->require($tenantId, $id);
        $secret = $this->newWebhookSecret();
        $row = $this->connections->update($tenantId, $id, ['webhook_secret_encrypted' => app('encrypter')->encryptString($secret), 'webhook_enabled' => 1]);

        return ['row' => $row, 'webhook_secret' => $secret];
    }

    // ---- Test ---------------------------------------------------------------

    /** One real request through the guard. Failures are returned as ok:false with a safe message. @return array<string, mixed> */
    public function test(string $tenantId, string $id): array
    {
        $row = $this->require($tenantId, $id);
        $client = app(RestClient::class);
        $fail = fn (string $code, string $msg) => ['ok' => false, 'error' => $code, 'message' => $msg, 'status' => $client->lastStatus, 'sample' => [], 'detected_fields' => []];

        try {
            $res = $client->get($row, $this->openSecret($row), RestSource::firstQuery($row));
            $items = RestSource::extract($res['data'], (string) $row['records_path']);
        } catch (ConnectorException $e) {
            $this->connections->update($tenantId, $id, ['status' => 'error', 'status_message' => mb_substr($e->getMessage(), 0, 500)]);

            return $fail($e->errorCode, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('rest_connector.test_error', ['exception' => $e::class]);

            return $fail('connector_error', 'The test could not be completed. It was logged for the administrator.');
        }

        $detected = [];

        foreach (array_slice($items, 0, 50) as $item) {
            foreach (array_keys($item) as $k) {
                $detected[(string) $k] = true;
            }
        }

        $detected = array_slice(array_keys($detected), 0, 100);
        $map = (array) ($row['field_map_json'] ?? []);

        if ($map === []) {
            $usable = array_slice(array_values(array_filter($detected, fn ($k) => RestRules::dotPath($k, false) === null && RestRules::columnName($k) === null)), 0, 40);
            $map = array_combine($usable, $usable);
        }

        $sample = [];

        foreach (array_slice($items, 0, 3) as $item) {
            $r = [];

            foreach ($map as $src => $col) {
                $r[$col] = RecordMapper::text(RecordMapper::get($item, (string) $src), 200);
            }

            $sample[] = $r;
        }

        $this->connections->update($tenantId, $id, ['status' => 'connected', 'status_message' => null]);

        return ['ok' => true, 'status' => $res['status'], 'record_count_in_page' => count($items), 'sample' => $sample, 'detected_fields' => $detected];
    }

    // ---- Sync ---------------------------------------------------------------

    /** Claims the connection (one sync at a time) and records a queued run. @return array<string, mixed> run row */
    public function queueSync(string $tenantId, string $id, string $actor): array
    {
        $row = $this->require($tenantId, $id);

        if (empty($row['field_map_json'])) {
            throw new ConnectorException('no_field_map', 'Choose which fields to store (field mapping) before syncing.');
        }

        if (! $this->connections->claimSync($tenantId, $id)) {
            throw new ConnectorException('sync_active', 'A sync is already running for this connection.', 409);
        }

        return $this->runs->create($tenantId, $id, 'manual', $actor);
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int} */
    public function run(string $tenantId, string $id, string $runId, string $actor): array
    {
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        $row = $this->connections->find($tenantId, $id);

        if ($row === null) {
            return $out;
        }

        $t0 = microtime(true);
        $this->runs->update($tenantId, $runId, ['status' => 'running', 'started_at' => gmdate('Y-m-d H:i:s')]);
        $runFields = [];

        try {
            $source = new RestSource($tenantId, $row, app(RestClient::class), $this->openSecret($row));
            $since = is_array($row['checkpoint_json'] ?? null) ? ($row['checkpoint_json']['value'] ?? null) : null;
            $batch = $source->fetch($since !== null ? (string) $since : null);
            $read = $batch->count();
            $out = ['read' => $read] + $this->commit($row, $batch, $actor);
            $clean = $out['errors'] === 0;
            $notes = $source->notes;

            if (! $clean) {
                $notes[] = 'Some records could not be written. See the import log.';
            }

            $fields = [
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_status' => $clean ? 'success' : ($out['imported'] + $out['updated'] > 0 ? 'partial' : 'failed'),
                'last_sync_message' => mb_substr(implode(' ', $notes ?: [$read.' record(s) read.']), 0, 500),
                'record_count' => $this->recordCount($tenantId, $id),
                'status' => 'connected', 'status_message' => null,
            ];

            // Only a clean, COMPLETE read advances the checkpoint: a read cut short by a cap would otherwise skip records.
            if ($clean && ! $source->truncated && $source->resultCheckpoint() !== null) {
                $fields['checkpoint_json'] = ['value' => $source->resultCheckpoint()];
            }

            $this->connections->update($tenantId, $id, $fields);
            $runFields = ['status' => $clean ? 'success' : 'partial', 'records_read' => $read, 'records_imported' => $out['imported'], 'records_updated' => $out['updated'], 'records_skipped' => $out['skipped'], 'error_count' => $out['errors']];
        } catch (ConnectorException $e) {
            $out['errors'] = 1;
            $this->connections->update($tenantId, $id, ['last_sync_status' => 'failed', 'last_sync_at' => gmdate('Y-m-d H:i:s'), 'last_sync_message' => mb_substr($e->getMessage(), 0, 500), 'status' => 'error', 'status_message' => mb_substr($e->getMessage(), 0, 500)]);
            $runFields = ['status' => 'failed', 'error_count' => 1, 'error_message' => mb_substr($e->getMessage(), 0, 1000)];
        } catch (\Throwable $e) {
            Log::error('rest_connector.sync_error', ['exception' => $e::class]);
            $out['errors'] = 1;
            $msg = 'The sync stopped unexpectedly and was logged for the administrator.';
            $this->connections->update($tenantId, $id, ['last_sync_status' => 'failed', 'last_sync_at' => gmdate('Y-m-d H:i:s'), 'last_sync_message' => $msg]);
            $runFields = ['status' => 'failed', 'error_count' => 1, 'error_message' => $msg];
        }

        $this->runs->update($tenantId, $runId, $runFields + ['finished_at' => gmdate('Y-m-d H:i:s'), 'duration_ms' => (int) ((microtime(true) - $t0) * 1000)]);

        return $out;
    }

    /**
     * Ingest records delivered to the webhook. The tenant is the connection ROW's.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, mixed>>  $records
     */
    public function ingestWebhook(array $row, array $records): int
    {
        $fieldMap = (array) ($row['field_map_json'] ?? []);

        if ($fieldMap === []) {
            throw new ConnectorException('no_field_map', 'This connection has no field mapping yet.');
        }

        $rows = [];

        foreach ($records as $item) {
            $r = RecordMapper::row($item, $fieldMap, (string) $row['id_field'], (string) $row['id']);

            if ($r !== null) {
                $rows[$r['_src_key']] = $r;
            }
        }

        if ($rows === []) {
            throw new ConnectorException('no_valid_records', 'None of the records had a value in the id field "'.$row['id_field'].'".');
        }

        $tenantId = (string) $row['tenant_id'];
        $res = $this->commit($row, RestSource::batch($tenantId, (string) $row['id'], $rows, 'incremental_sync'), 'webhook');
        $fields = ['record_count' => $this->recordCount($tenantId, (string) $row['id'])];

        if (($row['last_sync_status'] ?? null) !== 'running') {
            $fields += ['last_sync_at' => gmdate('Y-m-d H:i:s'), 'last_sync_status' => $res['errors'] === 0 ? 'success' : 'partial', 'last_sync_message' => 'Webhook delivered '.count($rows).' record(s).'];
        }

        $this->connections->update($tenantId, (string) $row['id'], $fields);

        return count($rows);
    }

    /** @param array<string, mixed> $row @return array{imported: int, updated: int, skipped: int, errors: int} */
    private function commit(array $row, IngestionBatch $batch, string $actor): array
    {
        if ($batch->count() === 0) {
            return ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        }

        $tenantId = (string) $row['tenant_id'];
        $fieldMap = ['external_ref' => '_src_key', 'subject_ref' => '_src_key'];
        $this->registerSource($tenantId, $row, $fieldMap, $actor);
        $preview = $this->ingestion->preview($batch, $actor, $fieldMap);
        $res = $this->ingestion->commit((string) $preview['job']['id'], $batch, $fieldMap, $actor);

        return ['imported' => (int) $res['success'], 'updated' => (int) ($res['updated'] ?? 0), 'skipped' => (int) $res['skipped'], 'errors' => (int) $res['errors']];
    }

    /** @param array<string, mixed> $row @param array<string, string> $fieldMap */
    private function registerSource(string $tenantId, array $row, array $fieldMap, string $actor): void
    {
        $id = (string) $row['id'];
        $sourceKey = RestSource::sourceKey($id);
        $now = gmdate('Y-m-d H:i:s');
        $payload = [
            'display_name' => mb_substr('REST API · '.$row['name'], 0, 255),
            'source_type' => 'dataset',
            'config' => json_encode(['dataset' => RestSource::datasetName($id), 'connection_id' => $id, 'measure_optional' => true, 'sync_mode' => 'upsert', 'domain' => 'generic']),
            'field_map' => json_encode($fieldMap), 'is_active' => 1, 'updated_date' => $now,
        ];

        if (DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)->where('source_key', $sourceKey)->exists()) {
            DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)->where('source_key', $sourceKey)->update($payload);
        } else {
            DB::table('hpbrain_data_sources')->insert($payload + [
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(), 'tenant_id' => $tenantId, 'source_key' => $sourceKey,
                'created_by' => substr($actor, 0, 255), 'created_date' => $now,
            ]);
        }
    }

    private function recordCount(string $tenantId, string $id): int
    {
        return Schema::hasTable('hpbrain_operational_records')
            ? DB::table('hpbrain_operational_records')->where('tenant_id', $tenantId)->where('dataset', RestSource::datasetName($id))->count() : 0;
    }

    // ---- Helpers ------------------------------------------------------------

    /** A literal IP in the URL is checked at save time; names are resolved and checked on every request. */
    private function assertDestination(string $baseUrl): void
    {
        $parts = RestRules::parseBaseUrl($baseUrl);

        if (is_array($parts) && filter_var(trim($parts['host'], '[]'), FILTER_VALIDATE_IP)) {
            app(NetworkGuard::class)->assertAllowed($parts['host'], $parts['port']);
        }
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private function columns(array $in): array
    {
        $pp = (array) ($in['pagination_params'] ?? []);

        if (! empty($in['since_param'])) {
            $pp['since_param'] = $in['since_param'];
        }

        return [
            'name' => $in['name'], 'base_url' => $in['base_url'], 'auth_type' => $in['auth_type'],
            'auth_header_name' => $in['auth_type'] === 'api_key_header' ? $in['auth_header_name'] : null,
            'request_path' => $in['request_path'], 'query_params_json' => (array) ($in['query_params'] ?? []),
            'records_path' => $in['records_path'], 'id_field' => $in['id_field'], 'updated_field' => ($in['updated_field'] ?? '') ?: null,
            'pagination_type' => $in['pagination_type'], 'pagination_params_json' => $pp,
            'field_map_json' => (array) ($in['field_map'] ?? []),
        ];
    }

    /** @param array<string, mixed> $row */
    private function openSecret(array $row): ?string
    {
        if (($row['auth_type'] ?? 'none') === 'none') {
            return null;
        }

        $sealed = (string) ($row['auth_secret_encrypted'] ?? '');

        if ($sealed === '') {
            throw new ConnectorException('credentials_missing', 'No credential is stored for this connection. Edit the connection and enter it.');
        }

        try {
            return app('encrypter')->decryptString($sealed);
        } catch (\Throwable) {
            throw new ConnectorException('credentials_unreadable', 'The stored credential could not be decrypted (the application key changed). Re-enter it.');
        }
    }

    private function newWebhookSecret(): string
    {
        return 'whsec_'.bin2hex(random_bytes(32));
    }

    public static function webhookUrl(string $id): string
    {
        return url('/api/v1/webhooks/rest/'.$id);
    }

    /** The connection as the API returns it. NEVER contains a secret. @param array<string, mixed> $row @return array<string, mixed> */
    public function view(array $row): array
    {
        $p = parse_url((string) $row['base_url']) ?: [];
        $base = ($p['scheme'] ?? 'https').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '').($p['path'] ?? '');
        $pp = (array) ($row['pagination_params_json'] ?? []);
        $enabled = (bool) ($row['webhook_enabled'] ?? false);

        return [
            'id' => $row['id'], 'name' => $row['name'], 'base_url' => $base, 'auth_type' => $row['auth_type'],
            'auth_header_name' => $row['auth_header_name'],
            'has_secret' => ! empty($row['auth_secret_encrypted']),
            'request_path' => $row['request_path'], 'query_params' => (object) (array) ($row['query_params_json'] ?? []),
            'records_path' => $row['records_path'], 'id_field' => $row['id_field'], 'updated_field' => $row['updated_field'],
            'since_param' => $pp['since_param'] ?? null,
            'pagination_type' => $row['pagination_type'], 'pagination_params' => (object) array_diff_key($pp, ['since_param' => 1]),
            'field_map' => (object) (array) ($row['field_map_json'] ?? []),
            'webhook_enabled' => $enabled, 'webhook_url' => $enabled ? self::webhookUrl((string) $row['id']) : null,
            'status' => $row['status'], 'status_message' => $row['status_message'],
            'last_sync_at' => $row['last_sync_at'], 'last_sync_status' => $row['last_sync_status'], 'last_sync_message' => $row['last_sync_message'],
            'record_count' => (int) $row['record_count'], 'created_date' => $row['created_date'],
        ];
    }
}
