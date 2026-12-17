<?php

declare(strict_types=1);

namespace App\Domain\AnalyticsConnectors;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use App\Domain\Ingestion\FieldMap;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\AnalyticsConnectorSource;
use App\Repositories\AnalyticsConnectionRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;

/**
 * Orchestration for Group 6 Analytics Connectors (Snowflake, BigQuery, Power BI, Tableau).
 *
 * Tenant ALWAYS comes from the verified JWT (or encrypted expiring OAuth state for the
 * public Power BI callback). All secrets are sealed per tenant with `app('encrypter')`
 * and never returned or logged.
 */
final class AnalyticsService
{
    public function __construct(
        private readonly AnalyticsConnectionRepository $connections,
        private readonly IngestionService $ingestion,
    ) {
    }

    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_analytics_connections');
    }

    public function assertReady(): void
    {
        if (! $this->ready()) {
            throw new ConnectorException(
                'migration_pending',
                'Analytics connectors need a one-time database update. Ask an administrator to run the pending migrations.',
                409,
            );
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function list(string $tenantId, string $service): array
    {
        $service = AnalyticsRules::assertService($service);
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
        $service = AnalyticsRules::assertService($service);
        $this->assertReady();

        return $this->connections->find($tenantId, $service, $id)
            ?? throw new ConnectorException('not_found', 'Analytics connection not found.', 404);
    }

    public function nameTaken(string $tenantId, string $service, string $name, ?string $exceptId = null): bool
    {
        $service = AnalyticsRules::assertService($service);
        $this->assertReady();

        return $this->connections->nameTaken($tenantId, $service, $name, $exceptId);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function create(string $tenantId, string $service, string $actor, array $in): array
    {
        $service = AnalyticsRules::assertService($service);
        $this->assertReady();
        $this->assertDestination($service, (string) $in['account_or_url']);

        $secretEncrypted = null;
        if (($in['secret'] ?? '') !== '') {
            if ($service === 'powerbi') {
                $secretEncrypted = $this->sealPowerBiSecret(['client_secret' => (string) $in['secret']]);
            } else {
                $secretEncrypted = app('encrypter')->encryptString((string) $in['secret']);
            }
        }

        return $this->connections->create($tenantId, [
            'service' => $service,
            'name' => $in['name'],
            'account_or_url' => $in['account_or_url'],
            'auth_type' => $in['auth_type'],
            'secret_encrypted' => $secretEncrypted,
            'config_json' => (array) ($in['config'] ?? []),
            'status' => 'untested',
            'created_by' => substr($actor, 0, 64),
        ]);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function update(string $tenantId, string $service, string $id, array $in): array
    {
        $service = AnalyticsRules::assertService($service);
        $existing = $this->require($tenantId, $service, $id);
        $this->assertDestination($service, (string) $in['account_or_url']);

        $cfg = (array) ($in['config'] ?? []);
        if ($service === 'powerbi') {
            $existingCfg = (array) ($existing['config_json'] ?? []);
            if (isset($existingCfg['oauth_connected']) && ! array_key_exists('oauth_connected', $cfg)) {
                $cfg['oauth_connected'] = $existingCfg['oauth_connected'];
            }
        }

        $fields = [
            'name' => $in['name'],
            'account_or_url' => $in['account_or_url'],
            'auth_type' => $in['auth_type'],
            'config_json' => $cfg,
        ];

        if (($in['secret'] ?? '') !== '') {
            if ($service === 'powerbi') {
                $payload = $this->openPowerBiPayload($existing);
                $payload['client_secret'] = (string) $in['secret'];
                $fields['secret_encrypted'] = $this->sealPowerBiSecret($payload);
            } else {
                $fields['secret_encrypted'] = app('encrypter')->encryptString((string) $in['secret']);
            }
        }

        $changed = array_key_exists('secret_encrypted', $fields)
            || ($existing['account_or_url'] ?? '') !== $fields['account_or_url']
            || ($existing['auth_type'] ?? '') !== $fields['auth_type'];

        if ($service === 'powerbi') {
            $oldCfg = (array) ($existing['config_json'] ?? []);
            if (($oldCfg['client_id'] ?? null) !== ($cfg['client_id'] ?? null)
                || ($oldCfg['directory'] ?? null) !== ($cfg['directory'] ?? null)
                || array_key_exists('secret_encrypted', $fields)) {
                $cfg['oauth_connected'] = false;
                $fields['config_json'] = $cfg;
                $fields['status'] = 'reauthorize';
                $fields['status_message'] = 'Power BI app credentials changed. Connect Power BI again.';
            }
        } else {
            $changed = $changed || json_encode($existing['config_json'] ?? null) !== json_encode($cfg);
            if ($changed) {
                $fields['checkpoint_json'] = null;
                $fields['status'] = 'untested';
                $fields['status_message'] = null;
            }
        }

        return $this->connections->update($tenantId, $id, $fields) ?? [];
    }

    public function delete(string $tenantId, string $service, string $id): void
    {
        $service = AnalyticsRules::assertService($service);
        $this->require($tenantId, $service, $id);
        $this->connections->delete($tenantId, $service, $id);
    }

    /** @return array<string, mixed> */
    public function test(string $tenantId, string $service, string $id): array
    {
        $service = AnalyticsRules::assertService($service);
        $row = $this->require($tenantId, $service, $id);

        try {
            $result = match ($service) {
                'snowflake' => app(SnowflakeClient::class)->test($row, $this->openSecret($row)),
                'bigquery' => app(BigQueryClient::class)->test($row, $this->openSecret($row)),
                'powerbi' => app(PowerBiClient::class)->test(
                    $tenantId,
                    $row,
                    $this->openPowerBiPayload($row),
                    fn (array $updated) => $this->connections->update($tenantId, $id, ['secret_encrypted' => $this->sealPowerBiSecret($updated)]),
                ),
                'tableau' => app(TableauClient::class)->test($row, $this->openSecret($row)),
            };
        } catch (ConnectorException $e) {
            $status = $e->errorCode === 'reauthorize' ? 'reauthorize' : 'error';
            $this->connections->update($tenantId, $id, [
                'status' => $status,
                'status_message' => mb_substr($e->getMessage(), 0, 500),
            ]);

            return [
                'ok' => false,
                'error' => $e->errorCode,
                'message' => $e->getMessage(),
                'status' => $this->lastHttpStatus($service),
                'sample' => [],
            ];
        } catch (\Throwable $e) {
            Log::error('analytics.test_error', ['service' => $service, 'exception' => $e::class]);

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

    /**
     * @param  array<string, string|null>  $filters
     * @return array<string, mixed>
     */
    public function discover(string $tenantId, string $service, string $id, array $filters = []): array
    {
        $service = AnalyticsRules::assertService($service);
        $row = $this->require($tenantId, $service, $id);

        $result = match ($service) {
            'snowflake' => app(SnowflakeClient::class)->discover($row, $this->openSecret($row), $filters['schema'] ?? null, $filters['table'] ?? null),
            'bigquery' => app(BigQueryClient::class)->discover($row, $this->openSecret($row), $filters['dataset'] ?? null, $filters['table'] ?? null),
            'powerbi' => app(PowerBiClient::class)->discover(
                $tenantId,
                $row,
                $this->openPowerBiPayload($row),
                fn (array $updated) => $this->connections->update($tenantId, $id, ['secret_encrypted' => $this->sealPowerBiSecret($updated)]),
            ),
            'tableau' => app(TableauClient::class)->discover($row, $this->openSecret($row)),
        };

        $this->connections->update($tenantId, $id, ['status' => 'connected', 'status_message' => null]);

        return $result;
    }

    // ---- Power BI OAuth -----------------------------------------------------

    /**
     * Start Power BI OAuth web flow. Reuses an existing connection (by `connection_id` or default
     * name) or creates one when needed, then returns the Entra authorization URL.
     *
     * @param  array<string, mixed>  $in
     * @return array{url: string, connection: array<string, mixed>}
     */
    public function beginPowerBiOAuth(string $tenantId, string $actor, array $in): array
    {
        $this->assertReady();
        $connId = trim((string) ($in['connection_id'] ?? ''));

        if ($connId !== '') {
            $row = $this->require($tenantId, 'powerbi', $connId);
        } else {
            $existing = $this->connections->listForService($tenantId, 'powerbi');
            if ($existing !== []) {
                $row = $existing[0];
            } else {
                $name = trim((string) ($in['name'] ?? 'Power BI')) ?: 'Power BI';
                $row = $this->connections->create($tenantId, [
                    'service' => 'powerbi',
                    'name' => mb_substr($name, 0, 150),
                    'account_or_url' => AnalyticsRules::POWERBI_API_BASE,
                    'auth_type' => 'oauth',
                    'secret_encrypted' => null,
                    'config_json' => [],
                    'status' => 'untested',
                    'created_by' => substr($actor, 0, 64),
                ]);
            }
        }

        // Apply optional OAuth app credentials if provided in the connect call.
        $cfg = (array) ($row['config_json'] ?? []);
        $payload = $this->openPowerBiPayload($row);
        $dirty = false;

        if (! empty($in['client_id']) && is_string($in['client_id'])) {
            $cfg['client_id'] = trim($in['client_id']);
            $dirty = true;
        }
        if (! empty($in['directory']) && is_string($in['directory'])) {
            if (! AnalyticsRules::validDirectory($in['directory'])) {
                throw new ConnectorException('bad_directory', 'The Microsoft directory must be a tenant GUID, domain, or common/organizations.');
            }
            $cfg['directory'] = trim($in['directory']);
            $dirty = true;
        }
        $update = [];
        if ($dirty) {
            $update['config_json'] = $cfg;
        }
        if (! empty($in['client_secret']) && is_string($in['client_secret'])) {
            $payload['client_secret'] = trim($in['client_secret']);
            $update['secret_encrypted'] = $this->sealPowerBiSecret($payload);
        }
        if ($update !== []) {
            $row = $this->connections->update($tenantId, (string) $row['id'], $update) ?? $row;
        }

        $state = app('encrypter')->encryptString(json_encode([
            't' => $tenantId,
            'u' => $actor,
            'c' => (string) $row['id'],
            's' => 'powerbi',
            'n' => bin2hex(random_bytes(8)),
            'exp' => time() + (int) config('brain.analytics.state_ttl_seconds', 600),
        ]) ?: '{}');

        $url = app(PowerBiClient::class)->authUrl($tenantId, $row, $payload, $state);

        return ['url' => $url, 'connection' => $this->view($row)];
    }

    /** @return array{tenant: string, user: string, connection_id: string} */
    public function verifyPowerBiState(string $state): array
    {
        try {
            $d = json_decode(app('encrypter')->decryptString($state), true);
        } catch (DecryptException) {
            throw new ConnectorException('bad_state', 'The Power BI sign-in link is not valid. Start again from Enterprise Connect.', 400);
        }

        if (! is_array($d)
            || ($d['s'] ?? null) !== 'powerbi'
            || empty($d['t'])
            || empty($d['u'])
            || empty($d['c'])
            || ! isset($d['exp'])
            || (int) $d['exp'] < time()) {
            throw new ConnectorException('bad_state', 'The Power BI sign-in link expired. Start again from Enterprise Connect.', 400);
        }

        return [
            'tenant' => (string) $d['t'],
            'user' => (string) $d['u'],
            'connection_id' => (string) $d['c'],
        ];
    }

    /** @return array<string, mixed> connection view */
    public function completePowerBiOAuth(string $code, string $state): array
    {
        $who = $this->verifyPowerBiState($state);
        $this->assertReady();
        $row = $this->require($who['tenant'], 'powerbi', $who['connection_id']);
        $payload = $this->openPowerBiPayload($row);

        $tokens = app(PowerBiClient::class)->exchangeCode($who['tenant'], $row, $payload, $code);
        $payload['access_token'] = $tokens['access_token'];
        if ($tokens['refresh_token'] !== null) {
            $payload['refresh_token'] = $tokens['refresh_token'];
        }
        $payload['expires_at'] = $tokens['expires_at'];

        $cfg = (array) ($row['config_json'] ?? []);
        $cfg['oauth_connected'] = true;

        $updated = $this->connections->update($who['tenant'], (string) $row['id'], [
            'secret_encrypted' => $this->sealPowerBiSecret($payload),
            'config_json' => $cfg,
            'status' => 'connected',
            'status_message' => null,
        ]);

        return $this->view($updated ?? $row);
    }

    // ---- Sync ---------------------------------------------------------------

    /** @return array<string, mixed> */
    public function queueSync(string $tenantId, string $service, string $id): array
    {
        $service = AnalyticsRules::assertService($service);
        $row = $this->require($tenantId, $service, $id);
        $this->assertReadyToSync($service, $row);

        if (! $this->connections->claimSync($tenantId, $id)) {
            throw new ConnectorException('sync_active', 'A sync is already running for this connection.', 409);
        }

        return $this->require($tenantId, $service, $id);
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int} */
    public function runSync(string $tenantId, string $service, string $id, string $actor): array
    {
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        $row = $this->connections->find($tenantId, $service, $id);

        if ($row === null) {
            return $out;
        }

        try {
            $secret = $service === 'powerbi' ? '' : $this->openSecret($row);
            $pbiPayload = $service === 'powerbi' ? $this->openPowerBiPayload($row) : [];

            $source = new AnalyticsConnectorSource(
                $tenantId,
                $service,
                $row,
                $secret,
                app(SnowflakeClient::class),
                app(BigQueryClient::class),
                app(PowerBiClient::class),
                app(TableauClient::class),
                $pbiPayload,
                fn (array $updated) => $this->connections->update($tenantId, $id, ['secret_encrypted' => $this->sealPowerBiSecret($updated)]),
            );

            $since = is_array($row['checkpoint_json'] ?? null)
                ? (isset($row['checkpoint_json']['watermark']) ? (string) $row['checkpoint_json']['watermark'] : null)
                : null;

            $batch = $source->fetch($since);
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
                'last_sync_message' => mb_substr(implode(' ', $notes ?: [$read.' record(s) synced.']), 0, 500),
                'record_count' => $this->recordCount($tenantId, $service, $id),
                'status' => 'connected',
                'status_message' => null,
            ];

            if ($clean && ! $source->truncated && $source->resultCheckpoint() !== null) {
                $fields['checkpoint_json'] = ['watermark' => $source->resultCheckpoint()];
            }

            $this->connections->update($tenantId, $id, $fields);
        } catch (ConnectorException $e) {
            $out['errors'] = 1;
            $msg = mb_substr($e->getMessage(), 0, 500);
            $this->connections->update($tenantId, $id, [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => $msg,
                'status' => $e->errorCode === 'reauthorize' ? 'reauthorize' : 'error',
                'status_message' => $msg,
            ]);
        } catch (\Throwable $e) {
            Log::error('analytics.sync_error', ['service' => $service, 'exception' => $e::class]);
            $out['errors'] = 1;
            $msg = 'The analytics sync stopped unexpectedly and was logged for the administrator.';
            $this->connections->update($tenantId, $id, [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => $msg,
                'status' => 'error',
                'status_message' => $msg,
            ]);
        }

        return $out;
    }

    /**
     * Safe API representation of a connection. NEVER exposes `secret_encrypted` or any secret.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function view(array $row): array
    {
        $cfg = (array) ($row['config_json'] ?? []);

        return [
            'id' => $row['id'],
            'service' => $row['service'],
            'name' => $row['name'],
            'account_or_url' => $row['account_or_url'],
            'auth_type' => $row['auth_type'],
            'has_secret' => ! empty($row['secret_encrypted']),
            'config' => (object) $cfg,
            'status' => $row['status'],
            'status_message' => $row['status_message'],
            'last_sync_at' => $row['last_sync_at'],
            'last_sync_status' => $row['last_sync_status'],
            'last_sync_message' => $row['last_sync_message'],
            'record_count' => (int) ($row['record_count'] ?? 0),
            'created_date' => $row['created_date'] ?? null,
        ];
    }

    // ---- Internal helpers ---------------------------------------------------

    /**
     * @param  array<string, mixed>  $row
     * @return array{imported: int, updated: int, skipped: int, errors: int}
     */
    private function commit(array $row, string $service, IngestionBatch $batch, string $actor): array
    {
        if ($batch->count() === 0) {
            return ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        }

        $tenantId = (string) $row['tenant_id'];
        $cfg = (array) ($row['config_json'] ?? []);

        if ($service === 'snowflake' || $service === 'bigquery') {
            $colMap = (array) ($cfg['column_map'] ?? []);
            $fieldMap = [];
            foreach (array_keys($colMap) as $canonical) {
                if (in_array($canonical, FieldMap::CANONICAL, true)) {
                    $fieldMap[$canonical] = $canonical;
                }
            }
            $hasMeasure = ! empty($colMap['measure']);
        } else {
            $fieldMap = [
                'external_ref' => 'external_ref',
                'subject_ref' => 'subject_ref',
                'title' => 'title',
                'category' => 'category',
                'sub_category' => 'sub_category',
                'owner' => 'owner',
                'state' => 'state',
                'evidence_timestamp' => 'evidence_timestamp',
            ];
            $hasMeasure = false;
        }

        $this->registerSource($tenantId, $service, $row, $fieldMap, $hasMeasure, $actor);
        $preview = $this->ingestion->preview($batch, $actor, $fieldMap);
        $res = $this->ingestion->commit((string) $preview['job']['id'], $batch, $fieldMap, $actor);

        return [
            'imported' => (int) $res['success'],
            'updated' => (int) ($res['updated'] ?? 0),
            'skipped' => (int) $res['skipped'],
            'errors' => (int) $res['errors'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $fieldMap
     */
    private function registerSource(string $tenantId, string $service, array $row, array $fieldMap, bool $hasMeasure, string $actor): void
    {
        $id = (string) $row['id'];
        $sourceKey = AnalyticsConnectorSource::sourceKey($service, $id);
        $now = gmdate('Y-m-d H:i:s');
        $label = match ($service) {
            'snowflake' => 'Snowflake',
            'bigquery' => 'Google BigQuery',
            'powerbi' => 'Power BI',
            'tableau' => 'Tableau',
            default => ucfirst($service),
        };

        $payload = [
            'display_name' => mb_substr($label.' · '.$row['name'], 0, 255),
            'source_type' => 'dataset',
            'config' => json_encode([
                'dataset' => AnalyticsConnectorSource::datasetName($service, $id),
                'connection_id' => $id,
                'service' => $service,
                'measure_optional' => ! $hasMeasure,
                'sync_mode' => 'upsert',
                'domain' => 'generic',
            ]),
            'field_map' => json_encode($fieldMap),
            'is_active' => 1,
            'updated_date' => $now,
        ];

        if (DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)->where('source_key', $sourceKey)->exists()) {
            DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)->where('source_key', $sourceKey)->update($payload);
        } else {
            DB::table('hpbrain_data_sources')->insert($payload + [
                'id' => Uuid::uuid4()->toString(),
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
                ->where('dataset', AnalyticsConnectorSource::datasetName($service, $id))
                ->count()
            : 0;
    }

    private function assertDestination(string $service, string $accountOrUrl): void
    {
        if ($service === 'snowflake') {
            AnalyticsRules::snowflakeHost($accountOrUrl);

            return;
        }

        if ($service === 'tableau') {
            $parts = AnalyticsRules::parseTableauServerUrl($accountOrUrl);

            if (is_string($parts)) {
                throw new ConnectorException('invalid_url', $parts);
            }

            if (filter_var(trim($parts['host'], '[]'), FILTER_VALIDATE_IP)) {
                app(NetworkGuard::class)->assertAllowed($parts['host'], $parts['port']);
            }
        }
    }

    /** @param array<string, mixed> $row */
    private function assertReadyToSync(string $service, array $row): void
    {
        $cfg = (array) ($row['config_json'] ?? []);

        if ($service === 'snowflake' || $service === 'bigquery') {
            if (empty($cfg['table']) || ($service === 'bigquery' && empty($cfg['dataset']))) {
                throw new ConnectorException('missing_table', 'Choose a table or view before syncing.');
            }
            if (($err = AnalyticsRules::validateColumnMap((array) ($cfg['column_map'] ?? []))) !== null) {
                throw new ConnectorException('invalid_column_map', $err);
            }

            return;
        }

        if ($service === 'powerbi') {
            $payload = $this->openPowerBiPayload($row);
            if (empty($payload['access_token']) && empty($payload['refresh_token'])) {
                throw new ConnectorException('reauthorize', 'Connect Power BI with Microsoft Entra before syncing.', 401);
            }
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

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function openPowerBiPayload(array $row): array
    {
        $sealed = (string) ($row['secret_encrypted'] ?? '');

        if ($sealed === '') {
            return [];
        }

        try {
            $raw = app('encrypter')->decryptString($sealed);
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : ['client_secret' => $raw];
        } catch (\Throwable) {
            throw new ConnectorException('credentials_unreadable', 'The stored Power BI credentials could not be decrypted. Re-enter or reconnect.');
        }
    }

    /** @param array<string, mixed> $payload */
    private function sealPowerBiSecret(array $payload): string
    {
        return app('encrypter')->encryptString(json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}');
    }

    private function lastHttpStatus(string $service): ?int
    {
        return match ($service) {
            'snowflake' => app(SnowflakeClient::class)->http()->lastStatus,
            'bigquery' => app(BigQueryClient::class)->http()->lastStatus,
            'powerbi' => app(PowerBiClient::class)->http()->lastStatus,
            'tableau' => app(TableauClient::class)->http()->lastStatus,
            default => null,
        };
    }
}
