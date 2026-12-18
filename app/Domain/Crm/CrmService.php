<?php

declare(strict_types=1);

namespace App\Domain\Crm;

use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\CrmSource;
use App\Repositories\CrmConnectionRepository;
use App\Repositories\CrmSettingsRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;

/**
 * Orchestration for Salesforce, HubSpot, and Zoho CRM connectors.
 *
 * Tenant id always comes from the verified JWT (controller) or encrypted expiring OAuth state
 * (public callback). Secrets, OAuth tokens, and incremental checkpoints are encrypted at rest
 * with Laravel Encrypter and never returned or logged.
 */
final class CrmService
{
    public function __construct(
        private readonly CrmClient $crm,
        private readonly CrmConnectionRepository $connections,
        private readonly CrmSettingsRepository $settings,
        private readonly IngestionService $ingestion,
    ) {
    }

    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_crm_connections') && Schema::hasTable('hpbrain_crm_settings');
    }

    /** @return array<string, mixed> */
    public function status(string $tenantId): array
    {
        $ready = $this->ready();
        $savedAll = $this->settings->allForTenant($tenantId);
        $connByService = [];

        foreach ($ready ? $this->connections->forTenant($tenantId) : [] as $row) {
            $connByService[(string) $row['service']] = $this->view($row);
        }

        $services = [];

        foreach (CrmRules::SERVICES as $service) {
            $saved = $savedAll[$service] ?? null;
            $client = $this->client($tenantId, $service, $saved);
            $services[$service] = [
                'configured' => $client->configured(),
                'credentials' => [
                    'source' => $saved !== null ? 'app' : null,
                    'client_id' => $saved['client_id'] ?? null,
                    'options' => $this->publicOptions($service, $saved['options'] ?? []),
                    'can_save' => $this->settings->available(),
                ],
                'connection' => $connByService[$service] ?? null,
            ];
        }

        return [
            'ready' => $ready,
            'redirect_uri' => CrmClient::redirectUri(),
            'services' => $services,
        ];
    }

    /** @param array<string, mixed> $rawOptions */
    public function saveCredentials(string $tenantId, string $service, string $clientId, string $clientSecret, array $rawOptions, string $actor): void
    {
        CrmRules::assertService($service);

        if (! $this->settings->available()) {
            throw new CrmException('migration_pending', 'CRM connectors need a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }

        $options = $this->normalizeOptions($service, $rawOptions);
        $previous = $this->settings->find($tenantId, $service);
        $changed = ($previous['client_id'] ?? null) !== $clientId
            || $this->publicOptions($service, $previous['options'] ?? []) !== $options;

        $this->settings->save($tenantId, $service, $clientId, app('encrypter')->encryptString($clientSecret), $options, $actor);

        if ($changed) {
            $this->markReauthorize($tenantId, $service, 'The app credentials changed. Reconnect to continue.');
        }
    }

    public function clearCredentials(string $tenantId, string $service): void
    {
        CrmRules::assertService($service);
        $this->settings->clear($tenantId, $service);
        $this->markReauthorize($tenantId, $service, 'The app credentials were removed. Reconnect to continue.');
    }

    /** Encrypted expiring state binding tenant, user, and CRM service. */
    public function begin(string $tenantId, string $actor, string $service): string
    {
        CrmRules::assertService($service);
        $this->requireReady();

        $state = app('encrypter')->encryptString(json_encode([
            't' => $tenantId,
            'u' => $actor,
            's' => $service,
            'n' => bin2hex(random_bytes(8)),
            'exp' => time() + (int) config('brain.crm.state_ttl_seconds', 600),
        ]) ?: '{}');

        return $this->client($tenantId, $service)->authUrl($state);
    }

    /** Extracts the CRM service from an encrypted state without failing on expiry, for callback redirect UX. */
    public function stateService(string $state): ?string
    {
        try {
            $d = json_decode(app('encrypter')->decryptString($state), true);
            $s = is_array($d) ? ($d['s'] ?? null) : null;

            return is_string($s) && in_array($s, CrmRules::SERVICES, true) ? $s : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{tenant: string, user: string, service: string} */
    public function verifyState(string $state): array
    {
        try {
            $d = json_decode(app('encrypter')->decryptString($state), true);
        } catch (DecryptException) {
            throw new CrmException('bad_state', 'The sign-in link is not valid. Start again from Enterprise Connect.', 400);
        }

        if (! is_array($d)
            || ! is_string($d['s'] ?? null)
            || ! in_array($d['s'], CrmRules::SERVICES, true)
            || ! isset($d['t'], $d['u'], $d['exp'])
            || (int) $d['exp'] < time()
        ) {
            throw new CrmException('bad_state', 'The sign-in link expired. Start again from Enterprise Connect.', 400);
        }

        return ['tenant' => (string) $d['t'], 'user' => (string) $d['u'], 'service' => $d['s']];
    }

    /** @return array<string, mixed> connection view */
    public function complete(string $code, string $state): array
    {
        $who = $this->verifyState($state);
        $this->requireReady();

        $tenant = $who['tenant'];
        $service = $who['service'];
        $tokens = $this->client($tenant, $service)->exchangeCode($code);

        $sealed = $this->seal(
            $tokens['access_token'],
            $tokens['refresh_token'],
            $tokens['expires_in'] !== null ? time() + $tokens['expires_in'] : null,
        );

        $existing = $this->connections->forService($tenant, $service);

        if ($existing) {
            $fields = [
                'instance_url' => $tokens['instance_url'],
                'account_name' => mb_substr($tokens['account_name'], 0, 255),
                'refresh_token_encrypted' => $sealed,
                'status' => 'connected',
                'status_message' => null,
            ];

            if ((string) ($existing['instance_url'] ?? '') !== $tokens['instance_url']) {
                // Different CRM instance/org: never carry over the old scope or cursor.
                $fields += [
                    'scope_json' => null,
                    'sync_state_encrypted' => null,
                    'last_sync_status' => null,
                    'last_sync_message' => null,
                    'record_count' => 0,
                ];
            }

            $row = $this->connections->update($tenant, (string) $existing['id'], $fields);
        } else {
            $row = $this->connections->create($tenant, $service, [
                'instance_url' => $tokens['instance_url'],
                'account_name' => mb_substr($tokens['account_name'], 0, 255),
                'account_email' => null,
                'refresh_token_encrypted' => $sealed,
                'created_by' => $who['user'],
            ]);
        }

        return $this->view((array) $row);
    }

    /**
     * @param  array<string, mixed>  $data  {objects: string[], days_back: int}
     * @return array<string, mixed>
     */
    public function chooseScope(string $tenantId, string $service, array $data): array
    {
        CrmRules::assertService($service);
        $row = $this->requireConnection($tenantId, $service);

        $allowed = CrmRules::allowedObjects($service);
        $objects = array_values(array_unique(array_map('strval', (array) ($data['objects'] ?? []))));

        if ($objects === []) {
            throw new CrmException('bad_scope', 'Choose at least one CRM object.', 422);
        }

        foreach ($objects as $obj) {
            if (! in_array($obj, $allowed, true)) {
                throw new CrmException('bad_scope', 'One or more selected objects are not allowed for this CRM.', 422);
            }
        }

        $days = (int) ($data['days_back'] ?? 0);

        if (! in_array($days, CrmRules::DAYS_BACK, true)) {
            throw new CrmException('bad_scope', 'days_back must be 30, 90, 180, or 365.', 422);
        }

        $updated = $this->connections->update($tenantId, (string) $row['id'], [
            'scope_json' => ['objects' => $objects, 'days_back' => $days],
            'sync_state_encrypted' => null,
            'last_sync_status' => null,
            'last_sync_message' => null,
        ]);

        return $this->view((array) $updated);
    }

    public function disconnect(string $tenantId, string $service): void
    {
        CrmRules::assertService($service);

        if (! $this->ready()) {
            return;
        }

        $row = $this->connections->forService($tenantId, $service);

        if (! $row) {
            return;
        }

        try {
            $t = $this->open((string) ($row['refresh_token_encrypted'] ?? ''));
            $this->client($tenantId, $service)->revoke($t['r'] ?? $t['a']);
        } catch (\Throwable) {
            // best effort only
        }

        $this->connections->delete($tenantId, (string) $row['id']);
    }

    public function isRunning(array $row): bool
    {
        return ($row['last_sync_status'] ?? null) === 'running'
            && isset($row['updated_date'])
            && strtotime((string) $row['updated_date'].' UTC') > time() - 1800;
    }

    /** @return array<string, mixed> */
    public function markQueued(string $tenantId, string $service): array
    {
        CrmRules::assertService($service);
        $row = $this->requireConnection($tenantId, $service);

        if (($row['status'] ?? '') === 'reauthorize') {
            throw new CrmException('reauthorize', 'CRM access was revoked or expired. Reconnect first.', 401);
        }

        if (! is_array($row['scope_json'] ?? null) || empty($row['scope_json']['objects'])) {
            throw new CrmException('no_scope', 'Choose which CRM objects to sync first.', 422);
        }

        if (! $this->connections->claimSync($tenantId, (string) $row['id'])) {
            throw new CrmException('sync_active', 'A sync is already running for this CRM connection.', 409);
        }

        return $this->view((array) $this->connections->forService($tenantId, $service));
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int, retryable: bool} */
    public function run(string $tenantId, string $service, string $actor): array
    {
        CrmRules::assertService($service);
        $row = $this->requireConnection($tenantId, $service);
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'retryable' => false];
        $dataset = CrmSource::datasetName($service, (string) $row['id']);

        try {
            $result = $this->guarded($tenantId, $service, $row, function (CrmClient $c) use ($tenantId, $service, $row, $actor): array {
                $id = (string) $row['id'];
                $scope = is_array($row['scope_json'] ?? null) ? $row['scope_json'] : [];
                $account = (string) ($row['account_name'] ?? $row['instance_url'] ?? $service);
                $source = new CrmSource($tenantId, $id, $service, $c, $scope, $account);
                $fieldMap = [
                    'external_ref' => '_src_key',
                    'subject_ref' => 'name_or_title',
                    'evidence_timestamp' => 'occurred_at',
                    'category' => 'object_type',
                    'owner' => 'owner',
                    'state' => 'stage_or_status',
                ];
                $this->registerSource($tenantId, $service, $row, $fieldMap, $actor);

                $batch = $source->fetch($this->openState($row));
                $preview = $this->ingestion->preview($batch, $actor, $fieldMap);
                $res = $this->ingestion->commit((string) $preview['job']['id'], $batch, $fieldMap, $actor);

                return ['read' => $batch->count(), 'res' => $res, 'source' => $source];
            });

            /** @var CrmSource $source */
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
            $total = DB::table('hpbrain_operational_records')->where('tenant_id', $tenantId)->where('dataset', $dataset)->count();
            $notes = $source->notes();
            $notes[] = 'Records deleted in the CRM are not removed from Brain.';

            if (! $clean) {
                $notes[] = 'Some records could not be written. See the import log.';
            }

            $fields = [
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_status' => $clean ? 'success' : ($out['imported'] + $out['updated'] > 0 ? 'partial' : 'failed'),
                'last_sync_message' => mb_substr(implode(' ', $notes), 0, 500),
                'record_count' => $total,
                'status' => 'connected',
                'status_message' => null,
            ];

            if ($clean) {
                $next = $source->resultCheckpoint();

                if ($next !== null) {
                    $fields['sync_state_encrypted'] = app('encrypter')->encryptString($next);
                } elseif ($source->stateWasReset()) {
                    $fields['sync_state_encrypted'] = null;
                }
            }

            $this->connections->update($tenantId, (string) $row['id'], $fields);
        } catch (CrmException $e) {
            $out['errors'] = 1;
            $out['retryable'] = in_array($e->errorCode, ['crm_unavailable', 'rate_limited'], true);
            $fields = [
                'last_sync_status' => 'failed',
                'last_sync_message' => $e->getMessage(),
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
            ];

            if ($e->errorCode === 'reauthorize') {
                $fields += ['status' => 'reauthorize', 'status_message' => $e->getMessage()];
            } elseif (! $out['retryable']) {
                $fields += ['status' => 'error', 'status_message' => $e->getMessage()];
            }

            $this->connections->update($tenantId, (string) $row['id'], $fields);
        } catch (\Throwable $e) {
            Log::error('crm.sync_error', ['service' => $service, 'exception' => $e::class]);
            $out['errors'] = 1;
            $this->connections->update($tenantId, (string) $row['id'], [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
            ]);
        }

        return $out;
    }

    /**
     * Public API view of a CRM connection. Never includes secrets or tokens.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function view(array $row): array
    {
        $status = (string) ($row['status'] ?? 'connected');

        if ($status === 'connected' && $this->isRunning($row)) {
            $status = 'syncing';
        }

        return [
            'id' => $row['id'],
            'service' => $row['service'],
            'instance_url' => $row['instance_url'] ?? null,
            'account_email' => $row['account_email'] ?? null,
            'account_name' => $row['account_name'] ?? null,
            'scope' => is_array($row['scope_json'] ?? null) ? $row['scope_json'] : null,
            'status' => $status,
            'status_message' => $row['status_message'] ?? null,
            'last_sync_at' => $row['last_sync_at'] ?? null,
            'last_sync_status' => $row['last_sync_status'] ?? null,
            'last_sync_message' => $row['last_sync_message'] ?? null,
            'record_count' => (int) ($row['record_count'] ?? 0),
            'created_date' => $row['created_date'] ?? null,
        ];
    }

    /** @param array{client_id: string, client_secret_encrypted: string, options: array<string, mixed>}|null $saved */
    private function client(string $tenantId, string $service, ?array $saved = null): CrmClient
    {
        $saved ??= $this->settings->find($tenantId, $service);

        if ($saved === null) {
            return $this->crm->withConfig($service, '', '', []);
        }

        try {
            $secret = app('encrypter')->decryptString($saved['client_secret_encrypted']);

            return $this->crm->withConfig($service, $saved['client_id'], $secret, $saved['options']);
        } catch (\Throwable) {
            return $this->crm->withConfig($service, '', '', $saved['options']);
        }
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, string>
     */
    private function normalizeOptions(string $service, array $raw): array
    {
        return match ($service) {
            'salesforce' => ['env' => CrmRules::validateSalesforceEnv(is_string($raw['env'] ?? null) ? $raw['env'] : null)],
            'zohocrm' => ['dc' => CrmRules::validateZohoDc(is_string($raw['dc'] ?? null) ? $raw['dc'] : null)],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, string>
     */
    private function publicOptions(string $service, array $options): array
    {
        return match ($service) {
            'salesforce' => ['env' => CrmRules::validateSalesforceEnv(is_string($options['env'] ?? null) ? $options['env'] : null)],
            'zohocrm' => ['dc' => CrmRules::validateZohoDc(is_string($options['dc'] ?? null) ? $options['dc'] : null)],
            default => [],
        };
    }

    private function markReauthorize(string $tenantId, string $service, string $message): void
    {
        if (! $this->ready()) {
            return;
        }

        $row = $this->connections->forService($tenantId, $service);

        if ($row) {
            $this->connections->update($tenantId, (string) $row['id'], [
                'status' => 'reauthorize',
                'status_message' => $message,
            ]);
        }
    }

    private function requireReady(): void
    {
        if (! $this->ready()) {
            throw new CrmException('migration_pending', 'CRM connectors need a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }
    }

    /** @return array<string, mixed> */
    private function requireConnection(string $tenantId, string $service): array
    {
        $this->requireReady();

        return $this->connections->forService($tenantId, $service)
            ?? throw new CrmException('not_connected', 'This CRM connector is not connected.', 404);
    }

    /** @param array<string, mixed> $row */
    private function openState(array $row): ?string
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

    private function seal(string $access, ?string $refresh, ?int $expiresAt): string
    {
        return app('encrypter')->encryptString(json_encode(['a' => $access, 'r' => $refresh, 'e' => $expiresAt]) ?: '{}');
    }

    /** @return array{a: string, r: ?string, e: ?int} */
    private function open(string $sealed): array
    {
        $d = json_decode(app('encrypter')->decryptString($sealed), true);

        if (! is_array($d) || ! is_string($d['a'] ?? null) || $d['a'] === '') {
            throw new \RuntimeException('unreadable');
        }

        return [
            'a' => $d['a'],
            'r' => is_string($d['r'] ?? null) && $d['r'] !== '' ? $d['r'] : null,
            'e' => isset($d['e']) ? (int) $d['e'] : null,
        ];
    }

    /**
     * @template T
     *
     * @param  array<string, mixed>  $row
     * @param  callable(CrmClient): T  $fn
     * @return T
     */
    private function guarded(string $tenantId, string $service, array $row, callable $fn): mixed
    {
        try {
            $t = $this->open((string) ($row['refresh_token_encrypted'] ?? ''));
        } catch (\Throwable) {
            $this->connections->update($tenantId, (string) $row['id'], [
                'status' => 'reauthorize',
                'status_message' => 'Stored CRM access could not be read. Reconnect.',
            ]);

            throw new CrmException('reauthorize', 'Stored CRM access could not be read. Reconnect.', 401);
        }

        $session = $this->client($tenantId, $service)->withSession(
            $t['a'],
            $t['r'],
            $t['e'],
            is_string($row['instance_url'] ?? null) ? $row['instance_url'] : null,
            function (string $access, ?string $refresh, ?int $exp) use ($tenantId, $row): void {
                $this->connections->update($tenantId, (string) $row['id'], [
                    'refresh_token_encrypted' => $this->seal($access, $refresh, $exp),
                ]);
            },
        );

        try {
            return $fn($session);
        } catch (CrmException $e) {
            if ($e->errorCode === 'reauthorize') {
                $this->connections->update($tenantId, (string) $row['id'], [
                    'status' => 'reauthorize',
                    'status_message' => 'CRM access was revoked or expired.',
                ]);
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $fieldMap
     */
    private function registerSource(string $tenantId, string $service, array $row, array $fieldMap, string $actor): void
    {
        $id = (string) $row['id'];
        $sourceKey = CrmSource::sourceKey($service, $id);
        $now = gmdate('Y-m-d H:i:s');
        $label = match ($service) {
            'salesforce' => 'Salesforce',
            'hubspot' => 'HubSpot',
            'zohocrm' => 'Zoho CRM',
            default => $service,
        };

        $payload = [
            'display_name' => mb_substr($label.' · '.($row['account_name'] ?? 'CRM'), 0, 255),
            'source_type' => 'dataset',
            'config' => json_encode([
                'dataset' => CrmSource::datasetName($service, $id),
                'connection_id' => $id,
                'measure_optional' => true,
                'sync_mode' => 'upsert',
                'domain' => 'generic',
            ]),
            'field_map' => json_encode($fieldMap),
            'is_active' => 1,
            'updated_date' => $now,
        ];

        $exists = DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)->where('source_key', $sourceKey)->exists();

        if ($exists) {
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
}
