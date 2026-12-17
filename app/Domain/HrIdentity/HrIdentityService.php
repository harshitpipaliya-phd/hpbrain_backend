<?php

declare(strict_types=1);

namespace App\Domain\HrIdentity;

use App\Domain\DatabaseConnector\NetworkGuard;
use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\HrIdentitySource;
use App\Repositories\HrIdentityConnectionRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;

/**
 * Orchestration for Group 5 HR & Identity Connectors (Workday, Darwinbox, Okta, Microsoft Entra ID).
 *
 * PRIVACY-FIRST:
 * - Never ingests emails, phones, compensation, SSN/national IDs, passwords, or private profile PII.
 * - Tenant IDs always come from the verified JWT (or encrypted expiring OAuth state for Entra callback).
 * - Secrets are sealed per tenant with app('encrypter')->encryptString(...) and never returned or logged.
 */
final class HrIdentityService
{
    public function __construct(
        private readonly HrIdentityConnectionRepository $connections,
        private readonly WorkdayClient $workday,
        private readonly DarwinboxClient $darwinbox,
        private readonly OktaClient $okta,
        private readonly EntraService $entra,
        private readonly IngestionService $ingestion,
        private readonly NetworkGuard $guard,
    ) {
    }

    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_hr_connections');
    }

    /** @return array<string, mixed> */
    public function status(string $tenantId): array
    {
        $ready = $this->ready();
        $byService = [
            'workday' => null,
            'darwinbox' => null,
            'okta' => null,
            'entra' => null,
        ];

        if ($ready) {
            foreach ($this->connections->forTenant($tenantId) as $row) {
                $svc = (string) ($row['service'] ?? '');

                if (array_key_exists($svc, $byService)) {
                    $byService[$svc] = $this->view($row);
                }
            }
        }

        $entraCreds = $this->entra->credentialInfo($tenantId);

        return [
            'ready' => $ready,
            'services' => $byService,
            'entra' => [
                'configured' => $entraCreds['configured'],
                'credentials' => [
                    'source' => $entraCreds['source'],
                    'client_id' => $entraCreds['client_id'],
                    'directory' => $entraCreds['directory'],
                    'has_ms_settings_table' => $entraCreds['has_ms_settings_table'],
                ],
                'redirect_uri' => EntraClient::redirectUri(),
                'scopes' => EntraClient::SCOPES,
            ],
        ];
    }

    /**
     * Configures or updates one connector (Workday, Darwinbox, Okta, or Entra).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function configure(string $tenantId, string $service, array $data, string $actor): array
    {
        $service = HrIdentityRules::assertService($service);
        $this->requireReady();

        if ($service === 'entra') {
            $row = $this->entra->saveConfig($tenantId, $data, $actor);

            return $this->view($row);
        }

        $existing = $this->connections->forService($tenantId, $service);

        $fields = match ($service) {
            'workday' => $this->prepareWorkday($data, $existing),
            'darwinbox' => $this->prepareDarwinbox($data, $existing),
            'okta' => $this->prepareOkta($data, $existing),
        };

        if ($existing) {
            if ((string) ($existing['base_url'] ?? '') !== (string) ($fields['base_url'] ?? '')) {
                $fields['sync_state_encrypted'] = null;
                $fields['status'] = 'untested';
                $fields['status_message'] = null;
            }

            $row = $this->connections->update($tenantId, (string) $existing['id'], $fields);
        } else {
            $row = $this->connections->create($tenantId, $service, $fields + [
                'status' => 'untested',
                'created_by' => $actor,
            ]);
        }

        return $this->view($row ?? []);
    }

    public function disconnect(string $tenantId, string $service): void
    {
        $service = HrIdentityRules::assertService($service);

        if (! $this->ready()) {
            return;
        }

        $this->connections->deleteForService($tenantId, $service);
    }

    /** @return array<string, mixed> */
    public function test(string $tenantId, string $service): array
    {
        $service = HrIdentityRules::assertService($service);
        $row = $this->requireConnection($tenantId, $service);

        try {
            $result = match ($service) {
                'workday' => $this->testWorkday($row),
                'darwinbox' => $this->testDarwinbox($row),
                'okta' => $this->testOkta($row),
                'entra' => $this->entra->test($tenantId, $row),
            };
        } catch (HrIdentityException $e) {
            $status = $e->errorCode === 'reauthorize' ? 'reauthorize' : 'error';
            $this->connections->update($tenantId, (string) $row['id'], [
                'status' => $status,
                'status_message' => mb_substr($e->getMessage(), 0, 500),
            ]);

            return [
                'ok' => false,
                'status' => $e->httpStatus,
                'error' => $e->errorCode,
                'message' => $e->getMessage(),
                'columns' => [],
                'sample' => [],
            ];
        } catch (\Throwable $e) {
            Log::error('hr_identity.test_error', ['service' => $service, 'exception' => $e::class]);

            return [
                'ok' => false,
                'status' => null,
                'error' => 'connector_error',
                'message' => 'The test could not be completed. It was logged for the administrator.',
                'columns' => [],
                'sample' => [],
            ];
        }

        $this->connections->update($tenantId, (string) $row['id'], [
            'status' => 'connected',
            'status_message' => null,
        ]);

        return $result;
    }

    /** @return array<string, mixed> */
    public function markQueued(string $tenantId, string $service): array
    {
        $service = HrIdentityRules::assertService($service);
        $row = $this->requireConnection($tenantId, $service);

        if (($row['status'] ?? '') === 'reauthorize') {
            throw new HrIdentityException('reauthorize', 'Authorization expired or was revoked. Reconnect before syncing.', 401);
        }

        $this->assertReadyToSync($service, $row);

        if (! $this->connections->claimSync($tenantId, (string) $row['id'])) {
            throw new HrIdentityException('sync_active', 'A sync is already running for this connector.', 409);
        }

        return $this->view($this->connections->forService($tenantId, $service) ?? $row);
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int, retryable: bool} */
    public function run(string $tenantId, string $service, string $actor): array
    {
        $service = HrIdentityRules::assertService($service);
        $row = $this->requireConnection($tenantId, $service);
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'retryable' => false];
        $dataset = HrIdentitySource::datasetName($service, (string) $row['id']);

        try {
            $since = $this->openSyncState($row);

            if ($service === 'entra') {
                $result = $this->entra->guarded($tenantId, $row, function (EntraClient $entraClient) use ($tenantId, $row, $since, $actor): array {
                    $source = new HrIdentitySource(
                        tenantId: $tenantId,
                        connectionId: (string) $row['id'],
                        service: 'entra',
                        conn: $row,
                        secretPayload: [],
                        workday: $this->workday,
                        darwinbox: $this->darwinbox,
                        okta: $this->okta,
                        entra: $entraClient,
                    );

                    return $this->executeSource($tenantId, 'entra', $row, $source, $since, $actor);
                });
            } else {
                $secretPayload = $this->openSecret($row);
                $source = new HrIdentitySource(
                    tenantId: $tenantId,
                    connectionId: (string) $row['id'],
                    service: $service,
                    conn: $row,
                    secretPayload: $secretPayload,
                    workday: $this->workday,
                    darwinbox: $this->darwinbox,
                    okta: $this->okta,
                    entra: $this->entra->clientForTenant($tenantId),
                );
                $result = $this->executeSource($tenantId, $service, $row, $source, $since, $actor);
            }

            /** @var HrIdentitySource $source */
            $source = $result['source'];
            $res = $result['res'];
            $out = [
                'read' => $result['read'],
                'imported' => (int) $res['success'],
                'updated' => (int) ($res['updated'] ?? 0),
                'skipped' => (int) $res['skipped'],
                'errors' => (int) $res['errors'],
                'retryable' => false,
            ];

            $clean = $out['errors'] === 0;
            $total = Schema::hasTable('hpbrain_operational_records')
                ? DB::table('hpbrain_operational_records')->where('tenant_id', $tenantId)->where('dataset', $dataset)->count()
                : 0;
            $notes = $source->notes();

            if (! $clean) {
                $notes[] = 'Some records could not be written. See the import log.';
            }

            $fields = [
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_status' => $clean ? 'success' : ($out['imported'] + $out['updated'] > 0 ? 'partial' : 'failed'),
                'last_sync_message' => mb_substr(implode(' ', $notes ?: [$out['read'].' directory record(s) read.']), 0, 500),
                'record_count' => $total,
                'status' => 'connected',
                'status_message' => null,
            ];

            if ($clean && ! $source->truncated && $source->resultCheckpoint() !== null) {
                $fields['sync_state_encrypted'] = app('encrypter')->encryptString((string) $source->resultCheckpoint());
            }

            $this->connections->update($tenantId, (string) $row['id'], $fields);
        } catch (HrIdentityException $e) {
            $out['errors'] = 1;
            $out['retryable'] = in_array($e->errorCode, ['rate_limited', 'upstream_unreachable', 'microsoft_unavailable'], true);
            $fields = [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => mb_substr($e->getMessage(), 0, 500),
            ];

            if ($e->errorCode === 'reauthorize') {
                $fields += ['status' => 'reauthorize', 'status_message' => mb_substr($e->getMessage(), 0, 500)];
            } elseif (! $out['retryable']) {
                $fields += ['status' => 'error', 'status_message' => mb_substr($e->getMessage(), 0, 500)];
            }

            $this->connections->update($tenantId, (string) $row['id'], $fields);
        } catch (\Throwable $e) {
            Log::error('hr_identity.sync_error', ['service' => $service, 'exception' => $e::class]);
            $out['errors'] = 1;
            $this->connections->update($tenantId, (string) $row['id'], [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
            ]);
        }

        return $out;
    }

    public function isRunning(array $row): bool
    {
        return ($row['last_sync_status'] ?? null) === 'running'
            && isset($row['updated_date'])
            && strtotime((string) $row['updated_date'].' UTC') > time() - 1800;
    }

    /** Public API view of an HR/Identity connection. NEVER includes secrets or tokens. @param array<string, mixed> $row @return array<string, mixed> */
    public function view(array $row): array
    {
        $status = (string) ($row['status'] ?? 'untested');

        if ($status === 'connected' && $this->isRunning($row)) {
            $status = 'syncing';
        }

        return [
            'id' => $row['id'],
            'service' => $row['service'],
            'base_url' => $row['base_url'] ?? null,
            'auth_type' => $row['auth_type'] ?? null,
            'username_or_key' => $row['username_or_key'] ?? null,
            'has_secret' => ! empty($row['secret_encrypted']),
            'account_name' => $row['account_name'] ?? null,
            'scope' => is_array($row['scope_json'] ?? null) ? $row['scope_json'] : null,
            'field_map' => is_array($row['field_map_json'] ?? null) ? $row['field_map_json'] : null,
            'status' => $status,
            'status_message' => $row['status_message'] ?? null,
            'last_sync_at' => $row['last_sync_at'] ?? null,
            'last_sync_status' => $row['last_sync_status'] ?? null,
            'last_sync_message' => $row['last_sync_message'] ?? null,
            'record_count' => (int) ($row['record_count'] ?? 0),
            'created_date' => $row['created_date'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function prepareWorkday(array $data, ?array $existing): array
    {
        $rawUrl = trim((string) ($data['base_url'] ?? ($existing['base_url'] ?? '')));
        $parsed = HrIdentityRules::parseWorkdayUrl($rawUrl);
        $this->assertNetworkAllowed($parsed['host'], $parsed['port']);

        $authType = strtolower(trim((string) ($data['auth_type'] ?? ($existing['auth_type'] ?? 'basic'))));

        if (! in_array($authType, HrIdentityRules::WORKDAY_AUTH_TYPES, true)) {
            throw new HrIdentityException('bad_auth_type', 'Workday auth_type must be basic or bearer.');
        }

        $username = $authType === 'basic'
            ? trim((string) ($data['username_or_key'] ?? $data['username'] ?? ($existing['username_or_key'] ?? '')))
            : null;

        if ($authType === 'basic' && ($username === null || $username === '')) {
            throw new HrIdentityException('bad_credentials', 'Workday Basic authentication requires an ISU username.');
        }

        $secret = isset($data['secret']) && is_string($data['secret']) ? $data['secret'] : '';

        if ($secret === '' && empty($existing['secret_encrypted'])) {
            throw new HrIdentityException('bad_credentials', $authType === 'basic' ? 'Enter the Workday ISU password.' : 'Enter the Workday Bearer token.');
        }

        $sealed = $secret !== ''
            ? app('encrypter')->encryptString(json_encode(['secret' => $secret]) ?: '{}')
            : (string) $existing['secret_encrypted'];

        $fieldMap = array_key_exists('field_map', $data) && is_array($data['field_map'])
            ? HrIdentityRules::validateFieldMap('workday', $data['field_map'], false)
            : (is_array($existing['field_map_json'] ?? null) ? $existing['field_map_json'] : []);

        return [
            'base_url' => $parsed['normalized'],
            'auth_type' => $authType,
            'username_or_key' => $username,
            'secret_encrypted' => $sealed,
            'account_name' => $parsed['host'],
            'field_map_json' => $fieldMap,
        ];
    }

    /** @return array<string, mixed> */
    private function prepareDarwinbox(array $data, ?array $existing): array
    {
        $rawUrl = trim((string) ($data['base_url'] ?? ($existing['base_url'] ?? '')));
        $parsed = HrIdentityRules::parseDarwinboxUrl($rawUrl);
        $this->assertNetworkAllowed($parsed['host'], $parsed['port']);

        $existingPayload = $existing ? $this->openSecret($existing) : [];
        $apiKey = isset($data['api_key']) && is_string($data['api_key']) ? trim($data['api_key']) : '';
        $datasetKey = isset($data['dataset_key']) && is_string($data['dataset_key'])
            ? trim($data['dataset_key'])
            : (isset($data['secret']) && is_string($data['secret']) ? trim($data['secret']) : '');

        $finalApiKey = $apiKey !== '' ? $apiKey : (string) ($existingPayload['api_key'] ?? '');
        $finalDatasetKey = $datasetKey !== '' ? $datasetKey : (string) ($existingPayload['dataset_key'] ?? '');

        if ($finalApiKey === '' || $finalDatasetKey === '') {
            throw new HrIdentityException('bad_credentials', 'Darwinbox requires both an API key and a dataset/secret key.');
        }

        $sealed = app('encrypter')->encryptString(json_encode([
            'api_key' => $finalApiKey,
            'dataset_key' => $finalDatasetKey,
        ]) ?: '{}');

        $fieldMap = array_key_exists('field_map', $data) && is_array($data['field_map'])
            ? HrIdentityRules::validateFieldMap('darwinbox', $data['field_map'], false)
            : (is_array($existing['field_map_json'] ?? null) ? $existing['field_map_json'] : []);

        return [
            'base_url' => $parsed['normalized'],
            'auth_type' => 'api_key',
            'username_or_key' => null, // Never expose API key in plain column; sealed inside secret_encrypted.
            'secret_encrypted' => $sealed,
            'account_name' => $parsed['host'],
            'field_map_json' => $fieldMap,
        ];
    }

    /** @return array<string, mixed> */
    private function prepareOkta(array $data, ?array $existing): array
    {
        $rawUrl = trim((string) ($data['base_url'] ?? ($existing['base_url'] ?? '')));
        $parsed = HrIdentityRules::parseOktaUrl($rawUrl);
        $this->assertNetworkAllowed($parsed['host'], $parsed['port']);

        $token = isset($data['secret']) && is_string($data['secret'])
            ? trim($data['secret'])
            : (isset($data['api_token']) && is_string($data['api_token']) ? trim($data['api_token']) : '');

        if ($token === '' && empty($existing['secret_encrypted'])) {
            throw new HrIdentityException('bad_credentials', 'Okta requires a read-only SSWS API token.');
        }

        $sealed = $token !== ''
            ? app('encrypter')->encryptString(json_encode(['token' => $token]) ?: '{}')
            : (string) $existing['secret_encrypted'];

        $rawScope = is_array($data['scope'] ?? null) ? $data['scope'] : (is_array($existing['scope_json'] ?? null) ? $existing['scope_json'] : []);
        $syncUsers = array_key_exists('sync_users', $rawScope) ? (bool) $rawScope['sync_users'] : true;
        $syncGroups = array_key_exists('sync_groups', $rawScope) ? (bool) $rawScope['sync_groups'] : true;

        if (! $syncUsers && ! $syncGroups) {
            throw new HrIdentityException('bad_scope', 'Enable at least one of users or groups for Okta sync.');
        }

        return [
            'base_url' => $parsed['normalized'],
            'auth_type' => 'ssws',
            'username_or_key' => null,
            'secret_encrypted' => $sealed,
            'account_name' => $parsed['host'],
            'scope_json' => ['sync_users' => $syncUsers, 'sync_groups' => $syncGroups],
        ];
    }

    /** @return array<string, mixed> */
    private function testWorkday(array $row): array
    {
        $payload = $this->openSecret($row);

        return $this->workday->testAndPreview(
            (string) $row['base_url'],
            (string) $row['auth_type'],
            $row['username_or_key'] !== null ? (string) $row['username_or_key'] : null,
            (string) ($payload['secret'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    private function testDarwinbox(array $row): array
    {
        $payload = $this->openSecret($row);

        return $this->darwinbox->testAndPreview(
            (string) $row['base_url'],
            (string) ($payload['api_key'] ?? ''),
            (string) ($payload['dataset_key'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    private function testOkta(array $row): array
    {
        $payload = $this->openSecret($row);

        return $this->okta->test(
            (string) $row['base_url'],
            (string) ($payload['token'] ?? ''),
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{read: int, res: array<string, mixed>, source: HrIdentitySource}
     */
    private function executeSource(string $tenantId, string $service, array $row, HrIdentitySource $source, ?string $since, string $actor): array
    {
        $fieldMap = [
            'external_ref' => '_src_key',
            'subject_ref' => 'display_name',
            'category' => 'record_type',
            'sub_category' => 'department',
            'owner' => 'job_title',
            'state' => 'status',
            'evidence_timestamp' => 'occurred_at',
        ];
        $this->registerSource($tenantId, $service, $row, $fieldMap, $actor);

        $batch = $source->fetch($since);

        if ($batch->count() === 0) {
            return [
                'read' => 0,
                'res' => ['success' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0],
                'source' => $source,
            ];
        }

        $preview = $this->ingestion->preview($batch, $actor, $fieldMap);
        $res = $this->ingestion->commit((string) $preview['job']['id'], $batch, $fieldMap, $actor);

        return [
            'read' => $batch->count(),
            'res' => $res,
            'source' => $source,
        ];
    }

    /** @param array<string, mixed> $row @param array<string, string> $fieldMap */
    private function registerSource(string $tenantId, string $service, array $row, array $fieldMap, string $actor): void
    {
        $id = (string) $row['id'];
        $sourceKey = HrIdentitySource::sourceKey($service, $id);
        $dataset = HrIdentitySource::datasetName($service, $id);
        $label = match ($service) {
            'workday' => 'Workday · '.($row['account_name'] ?? 'Workforce'),
            'darwinbox' => 'Darwinbox · '.($row['account_name'] ?? 'Employee Master'),
            'okta' => 'Okta · '.($row['account_name'] ?? 'Directory'),
            'entra' => 'Microsoft Entra ID · '.($row['account_name'] ?? 'Directory'),
            default => strtoupper($service),
        };
        $now = gmdate('Y-m-d H:i:s');
        $payload = [
            'display_name' => mb_substr($label, 0, 255),
            'source_type' => 'dataset',
            'config' => json_encode([
                'dataset' => $dataset,
                'connection_id' => $id,
                'service' => $service,
                'measure_optional' => true,
                'sync_mode' => 'upsert',
                'domain' => 'hr',
            ]),
            'field_map' => json_encode($fieldMap),
            'is_active' => 1,
            'updated_date' => $now,
        ];

        if (DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)->where('source_key', $sourceKey)->exists()) {
            DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)->where('source_key', $sourceKey)->update($payload);
        } else {
            DB::table('hpbrain_data_sources')->insert($payload + [
                'id' => (string) Uuid::uuid4(),
                'tenant_id' => $tenantId,
                'source_key' => $sourceKey,
                'created_by' => substr($actor, 0, 255),
                'created_date' => $now,
            ]);
        }
    }

    private function assertReadyToSync(string $service, array $row): void
    {
        if ($service === 'workday') {
            $map = is_array($row['field_map_json'] ?? null) ? $row['field_map_json'] : [];

            if (empty($map['worker_id'])) {
                throw new HrIdentityException('no_field_map', 'Map Workday report columns (at least worker_id) before syncing.', 422);
            }
        } elseif ($service === 'darwinbox') {
            $map = is_array($row['field_map_json'] ?? null) ? $row['field_map_json'] : [];

            if (empty($map['employee_id'])) {
                throw new HrIdentityException('no_field_map', 'Map Darwinbox columns (at least employee_id) before syncing.', 422);
            }
        } elseif ($service === 'entra') {
            $payload = $this->entra->openPayload($row);

            if (empty($payload['refresh_token'])) {
                throw new HrIdentityException('reauthorize', 'Sign in with Microsoft Entra ID before syncing.', 401);
            }
        }
    }

    private function assertNetworkAllowed(string $host, int $port): void
    {
        try {
            $this->guard->assertAllowed($host, $port);
        } catch (\App\Domain\DatabaseConnector\ConnectorException $e) {
            throw new HrIdentityException($e->errorCode, $e->getMessage(), $e->httpStatus);
        }
    }

    /** @return array<string, mixed> */
    private function openSecret(array $row): array
    {
        $sealed = (string) ($row['secret_encrypted'] ?? '');

        if ($sealed === '') {
            return [];
        }

        try {
            $dec = app('encrypter')->decryptString($sealed);
            $data = json_decode($dec, true);

            return is_array($data) ? $data : [];
        } catch (\Throwable) {
            throw new HrIdentityException('reauthorize', 'Stored credentials could not be decrypted. Re-enter credentials.', 401);
        }
    }

    private function openSyncState(array $row): ?string
    {
        $sealed = (string) ($row['sync_state_encrypted'] ?? '');

        if ($sealed === '') {
            return null;
        }

        try {
            return app('encrypter')->decryptString($sealed);
        } catch (\Throwable) {
            return null;
        }
    }

    private function requireReady(): void
    {
        if (! $this->ready()) {
            throw new HrIdentityException(
                'migration_pending',
                'HR & Identity connectors need a one-time database update. Ask an administrator to run the pending migrations.',
                409,
            );
        }
    }

    /** @return array<string, mixed> */
    private function requireConnection(string $tenantId, string $service): array
    {
        HrIdentityRules::assertService($service);
        $this->requireReady();

        return $this->connections->forService($tenantId, $service)
            ?? throw new HrIdentityException('not_connected', ucfirst($service).' connector is not configured.', 404);
    }
}
