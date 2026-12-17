<?php

declare(strict_types=1);

namespace App\Domain\HrIdentity;

use App\Repositories\HrIdentityConnectionRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Independent Microsoft Entra ID orchestration for HR & Identity directory sync.
 *
 * Does NOT touch app/Domain/Microsoft/* or MicrosoftController.php.
 * Supports two credential sources for convenience:
 *   1. Credentials saved directly on the Entra HR connector (`hpbrain_hr_connections`).
 *   2. Optionally reusing the tenant's existing `hpbrain_ms_settings` table (checked via
 *      `Schema::hasTable('hpbrain_ms_settings')`) when no Entra-specific app secret is stored.
 */
final class EntraService
{
    public function __construct(
        private readonly EntraClient $entra,
        private readonly HrIdentityConnectionRepository $connections,
    ) {
    }

    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_hr_connections');
    }

    /**
     * Resolves Entra app credentials for this tenant without exposing secrets.
     *
     * @return array{source: 'entra'|'microsoft_settings'|null, client_id: ?string, directory: string, configured: bool, has_ms_settings_table: bool}
     */
    public function credentialInfo(string $tenantId): array
    {
        $hasMsTable = Schema::hasTable('hpbrain_ms_settings');
        $row = $this->ready() ? $this->connections->forService($tenantId, 'entra') : null;
        $secretPayload = $this->openPayload($row);

        if ($row !== null && ! empty($row['username_or_key']) && ! empty($secretPayload['client_secret'])) {
            return [
                'source' => 'entra',
                'client_id' => (string) $row['username_or_key'],
                'directory' => (string) ($row['base_url'] ?: 'organizations'),
                'configured' => true,
                'has_ms_settings_table' => $hasMsTable,
            ];
        }

        if ($hasMsTable) {
            $ms = DB::table('hpbrain_ms_settings')->where('tenant_id', $tenantId)->first();

            if ($ms !== null && ! empty($ms->client_id) && ! empty($ms->client_secret_encrypted)) {
                try {
                    $dec = app('encrypter')->decryptString((string) $ms->client_secret_encrypted);

                    if ($dec !== '') {
                        return [
                            'source' => 'microsoft_settings',
                            'client_id' => (string) $ms->client_id,
                            'directory' => (string) ($ms->directory ?: 'organizations'),
                            'configured' => true,
                            'has_ms_settings_table' => true,
                        ];
                    }
                } catch (\Throwable) {
                    // Unreadable hpbrain_ms_settings secret: fall through as unconfigured.
                }
            }
        }

        return [
            'source' => null,
            'client_id' => null,
            'directory' => 'organizations',
            'configured' => false,
            'has_ms_settings_table' => $hasMsTable,
        ];
    }

    public function clientForTenant(string $tenantId): EntraClient
    {
        $row = $this->ready() ? $this->connections->forService($tenantId, 'entra') : null;
        $payload = $this->openPayload($row);

        if ($row !== null && ! empty($row['username_or_key']) && ! empty($payload['client_secret'])) {
            return $this->entra->withCredentials(
                (string) $row['username_or_key'],
                (string) $payload['client_secret'],
                (string) ($row['base_url'] ?: 'organizations'),
            );
        }

        if (Schema::hasTable('hpbrain_ms_settings')) {
            $ms = DB::table('hpbrain_ms_settings')->where('tenant_id', $tenantId)->first();

            if ($ms !== null && ! empty($ms->client_id) && ! empty($ms->client_secret_encrypted)) {
                try {
                    $secret = app('encrypter')->decryptString((string) $ms->client_secret_encrypted);

                    return $this->entra->withCredentials(
                        (string) $ms->client_id,
                        $secret,
                        (string) ($ms->directory ?: 'organizations'),
                    );
                } catch (\Throwable) {
                    return $this->entra->withCredentials('', '', 'organizations');
                }
            }
        }

        return $this->entra->withCredentials('', '', 'organizations');
    }

    /**
     * Saves Entra app credentials (optional if reusing hpbrain_ms_settings) and directory/scope.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function saveConfig(string $tenantId, array $data, string $actor): array
    {
        $this->requireReady();
        $existing = $this->connections->forService($tenantId, 'entra');
        $payload = $this->openPayload($existing);

        $scope = $this->normalizeScope($data['scope'] ?? ($existing['scope_json'] ?? null));
        $directory = trim((string) ($data['directory'] ?? ($existing['base_url'] ?? '')));

        if ($directory === '') {
            $info = $this->credentialInfo($tenantId);
            $directory = $info['directory'] ?: 'organizations';
        }

        if (! HrIdentityRules::validDirectory($directory)) {
            throw new HrIdentityException('bad_directory', 'Directory must be a tenant GUID, domain name, or common, organizations, or consumers.');
        }

        $clearCreds = ! empty($data['clear_credentials']);
        $clientId = isset($data['client_id']) ? trim((string) $data['client_id']) : null;
        $clientSecret = isset($data['client_secret']) ? (string) $data['client_secret'] : '';

        if ($clearCreds) {
            unset($payload['client_secret'], $payload['refresh_token']);
            $newClientId = null;
            $status = 'reauthorize';
            $statusMessage = 'Entra app credentials were removed. Configure credentials and connect again.';
        } else {
            $newClientId = $clientId !== null && $clientId !== '' ? $clientId : ($existing['username_or_key'] ?? null);

            if ($clientSecret !== '') {
                if ($newClientId === null || $newClientId === '') {
                    throw new HrIdentityException('bad_credentials', 'Enter the Entra application Client ID alongside the secret.');
                }

                $payload['client_secret'] = $clientSecret;
            } elseif ($clientId !== null && $clientId !== '' && empty($payload['client_secret'])) {
                throw new HrIdentityException('bad_credentials', 'Enter the Entra application Client Secret.');
            }

            $credsChanged = $existing !== null && (
                ($newClientId !== null && $newClientId !== ($existing['username_or_key'] ?? null))
                || ($directory !== ($existing['base_url'] ?? 'organizations'))
                || $clientSecret !== ''
            );

            if ($credsChanged && empty($payload['refresh_token'])) {
                $status = 'untested';
                $statusMessage = null;
            } elseif ($credsChanged) {
                unset($payload['refresh_token']);
                $status = 'reauthorize';
                $statusMessage = 'Entra app credentials changed. Connect with Microsoft again.';
            } else {
                $status = (string) ($existing['status'] ?? (! empty($payload['refresh_token']) ? 'connected' : 'untested'));
                $statusMessage = $existing['status_message'] ?? null;
            }
        }

        $sealed = $payload === [] ? null : app('encrypter')->encryptString(json_encode($payload) ?: '{}');

        $fields = [
            'base_url' => $directory,
            'auth_type' => 'oauth2',
            'username_or_key' => $newClientId,
            'secret_encrypted' => $sealed,
            'scope_json' => $scope,
            'status' => $status,
            'status_message' => $statusMessage,
        ];

        if ($existing) {
            return $this->connections->update($tenantId, (string) $existing['id'], $fields) ?? [];
        }

        return $this->connections->create($tenantId, 'entra', $fields + [
            'created_by' => $actor,
        ]);
    }

    /** Generates the Microsoft Entra ID OAuth URL with encrypted expiring state. */
    public function begin(string $tenantId, string $actor): string
    {
        $this->requireReady();
        $client = $this->clientForTenant($tenantId);

        if (! $client->configured()) {
            throw new HrIdentityException(
                'not_configured',
                'Configure Microsoft Entra ID app credentials (or Microsoft 365 settings) before connecting.',
                409,
            );
        }

        $state = app('encrypter')->encryptString(json_encode([
            't' => $tenantId,
            'u' => $actor,
            's' => 'entra',
            'n' => bin2hex(random_bytes(8)),
            'exp' => time() + (int) config('brain.hr_identity.state_ttl_seconds', 600),
        ]) ?: '{}');

        return $client->authUrl($state);
    }

    /** @return array{tenant: string, user: string} */
    public function verifyState(string $state): array
    {
        try {
            $d = json_decode(app('encrypter')->decryptString($state), true);
        } catch (DecryptException) {
            throw new HrIdentityException('bad_state', 'The Microsoft Entra sign-in link is invalid. Start again.', 400);
        }

        if (! is_array($d) || ($d['s'] ?? null) !== 'entra' || ! isset($d['t'], $d['u'], $d['exp']) || (int) $d['exp'] < time()) {
            throw new HrIdentityException('bad_state', 'The Microsoft Entra sign-in link expired. Start again.', 400);
        }

        return ['tenant' => (string) $d['t'], 'user' => (string) $d['u']];
    }

    /** Exchanges OAuth code and seals the refresh token per tenant. @return array<string, mixed> */
    public function complete(string $code, string $state): array
    {
        $who = $this->verifyState($state);
        $this->requireReady();
        $tenantId = $who['tenant'];

        $client = $this->clientForTenant($tenantId);
        $tokens = $client->exchangeCode($code);

        if ($tokens['refresh_token'] === '') {
            throw new HrIdentityException(
                'no_refresh_token',
                'Microsoft did not issue a refresh token. Ensure offline_access scope is approved.',
                422,
            );
        }

        $orgName = null;

        try {
            $orgName = $client->withAccessToken($tokens['access_token'])->organizationName();
        } catch (\Throwable) {
            // Organization display name is optional; do not fail sign-in if Directory.Read.All org call fails.
        }

        $existing = $this->connections->forService($tenantId, 'entra');
        $payload = $this->openPayload($existing);
        $payload['refresh_token'] = $tokens['refresh_token'];

        $info = $this->credentialInfo($tenantId);
        $sealed = app('encrypter')->encryptString(json_encode($payload) ?: '{}');

        $fields = [
            'base_url' => $existing['base_url'] ?? $info['directory'],
            'auth_type' => 'oauth2',
            'account_name' => $orgName ?? ($existing['account_name'] ?? 'Microsoft Entra ID'),
            'secret_encrypted' => $sealed,
            'scope_json' => $existing['scope_json'] ?? ['sync_users' => true, 'sync_groups' => true],
            'status' => 'connected',
            'status_message' => null,
        ];

        if ($existing) {
            return $this->connections->update($tenantId, (string) $existing['id'], $fields) ?? [];
        }

        return $this->connections->create($tenantId, 'entra', $fields + [
            'username_or_key' => $info['source'] === 'entra' ? $info['client_id'] : null,
            'created_by' => $who['user'],
        ]);
    }

    /** @return array<string, mixed> */
    public function test(string $tenantId, array $row): array
    {
        return $this->guarded($tenantId, $row, function (EntraClient $client): array {
            $users = $client->fetchUsers(5);
            $groups = $client->fetchGroups(5);

            return [
                'ok' => true,
                'status' => $client->lastStatus ?? 200,
                'sample' => array_slice($users['records'], 0, 5),
                'user_count_in_sample' => count($users['records']),
                'group_count_in_sample' => count($groups['records']),
            ];
        });
    }

    /**
     * Runs $fn with a live EntraClient backed by the tenant's sealed refresh token.
     * Rotates the sealed refresh token automatically when Microsoft issues a new one.
     *
     * @template T
     * @param  array<string, mixed>  $row
     * @param  callable(EntraClient): T  $fn
     * @return T
     */
    public function guarded(string $tenantId, array $row, callable $fn): mixed
    {
        $payload = $this->openPayload($row);
        $refresh = (string) ($payload['refresh_token'] ?? '');

        if ($refresh === '') {
            $this->connections->update($tenantId, (string) $row['id'], [
                'status' => 'reauthorize',
                'status_message' => 'Microsoft Entra ID is not connected. Sign in with Microsoft.',
            ]);

            throw new HrIdentityException('reauthorize', 'Microsoft Entra ID is not connected. Sign in with Microsoft.', 401);
        }

        $client = $this->clientForTenant($tenantId)->withSession($refresh, function (string $rotated) use ($tenantId, $row): void {
            $latest = $this->connections->find($tenantId, (string) $row['id']) ?? $row;
            $p = $this->openPayload($latest);
            $p['refresh_token'] = $rotated;
            $this->connections->update($tenantId, (string) $row['id'], [
                'secret_encrypted' => app('encrypter')->encryptString(json_encode($p) ?: '{}'),
            ]);
        });

        try {
            return $fn($client);
        } catch (HrIdentityException $e) {
            if ($e->errorCode === 'reauthorize') {
                $this->connections->update($tenantId, (string) $row['id'], [
                    'status' => 'reauthorize',
                    'status_message' => $e->getMessage(),
                ]);
            }

            throw $e;
        }
    }

    /** @return array<string, mixed> */
    public function openPayload(?array $row): array
    {
        if ($row === null || empty($row['secret_encrypted'])) {
            return [];
        }

        try {
            $dec = app('encrypter')->decryptString((string) $row['secret_encrypted']);
            $data = json_decode($dec, true);

            return is_array($data) ? $data : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  mixed  $raw
     * @return array{sync_users: bool, sync_groups: bool}
     */
    private function normalizeScope(mixed $raw): array
    {
        $arr = is_array($raw) ? $raw : [];
        $users = array_key_exists('sync_users', $arr) ? (bool) $arr['sync_users'] : true;
        $groups = array_key_exists('sync_groups', $arr) ? (bool) $arr['sync_groups'] : true;

        if (! $users && ! $groups) {
            throw new HrIdentityException('bad_scope', 'Enable at least one of users or groups for Entra ID sync.');
        }

        return ['sync_users' => $users, 'sync_groups' => $groups];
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
}
