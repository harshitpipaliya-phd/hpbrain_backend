<?php

declare(strict_types=1);

namespace App\Domain\AnalyticsConnectors;

use App\Domain\DatabaseConnector\ConnectorException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only, METADATA-ONLY Power BI REST API client (`https://api.powerbi.com/v1.0/myorg`).
 *
 * Security & privacy invariants:
 * - Independent of `app/Domain/Microsoft/*` (never modifies it). Can optionally read
 *   `hpbrain_ms_settings` (when that table exists) for shared Entra app credentials OR use
 *   Power BI-specific `client_id` / `client_secret` / `directory` saved on the connection.
 * - Fixed API host `https://api.powerbi.com/v1.0/myorg` and Entra host `login.microsoftonline.com`.
 * - Ingests METADATA ONLY (workspaces, reports, datasets, dashboards, last refresh status/time,
 *   owners, endorsement). Never calls `executeQueries` or reads dataset row contents.
 */
final class PowerBiClient
{
    public const SCOPES = 'https://analysis.windows.net/powerbi/api/Workspace.Read.All https://analysis.windows.net/powerbi/api/Report.Read.All https://analysis.windows.net/powerbi/api/Dataset.Read.All https://analysis.windows.net/powerbi/api/Dashboard.Read.All offline_access';

    public function __construct(private readonly AnalyticsHttpClient $http)
    {
    }

    public function http(): AnalyticsHttpClient
    {
        return $this->http;
    }

    public static function redirectUri(): string
    {
        $configured = config('brain.analytics.powerbi_redirect_uri');

        return is_string($configured) && $configured !== ''
            ? $configured
            : url('/api/v1/analytics-connectors/powerbi/callback');
    }

    public function hasMsSettings(string $tenantId): bool
    {
        if (! Schema::hasTable('hpbrain_ms_settings')) {
            return false;
        }

        $row = DB::table('hpbrain_ms_settings')->where('tenant_id', $tenantId)->first();

        return $row !== null && ! empty($row->client_id) && ! empty($row->client_secret_encrypted);
    }

    /**
     * Resolve Entra OAuth app credentials: connection-specific values first, then optional
     * `hpbrain_ms_settings` (when present) as a convenience fallback.
     *
     * @param  array<string, mixed>  $conn
     * @param  array<string, mixed>  $secretPayload
     * @return array{client_id: string, client_secret: string, directory: string, source: string}
     */
    public function resolveOAuthApp(string $tenantId, array $conn, array $secretPayload): array
    {
        $cfg = (array) ($conn['config_json'] ?? []);
        $clientId = trim((string) ($cfg['client_id'] ?? ''));
        $clientSecret = trim((string) ($secretPayload['client_secret'] ?? ''));
        $directory = trim((string) ($cfg['directory'] ?? ''));

        if ($clientId !== '' && $clientSecret !== '') {
            $dir = $directory !== '' && AnalyticsRules::validDirectory($directory) ? $directory : 'organizations';

            return [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'directory' => $dir,
                'source' => 'connection',
            ];
        }

        if (Schema::hasTable('hpbrain_ms_settings')) {
            $ms = DB::table('hpbrain_ms_settings')->where('tenant_id', $tenantId)->first();

            if ($ms !== null && ! empty($ms->client_id) && ! empty($ms->client_secret_encrypted)) {
                try {
                    $decrypted = app('encrypter')->decryptString((string) $ms->client_secret_encrypted);
                    $msDir = trim((string) ($ms->directory ?? 'organizations'));

                    return [
                        'client_id' => (string) $ms->client_id,
                        'client_secret' => $decrypted,
                        'directory' => $directory !== '' && AnalyticsRules::validDirectory($directory) ? $directory : ($msDir !== '' ? $msDir : 'organizations'),
                        'source' => 'ms_settings',
                    ];
                } catch (\Throwable) {
                    // Unreadable shared secret — fall through to missing_oauth_credentials
                }
            }
        }

        throw new ConnectorException(
            'not_configured',
            'Enter a Microsoft Entra Client ID and Client Secret for Power BI (or configure Microsoft 365 settings first).',
            422,
        );
    }

    /**
     * @param  array<string, mixed>  $conn
     * @param  array<string, mixed>  $secretPayload
     */
    public function authUrl(string $tenantId, array $conn, array $secretPayload, string $state): string
    {
        $app = $this->resolveOAuthApp($tenantId, $conn, $secretPayload);

        return 'https://login.microsoftonline.com/'.rawurlencode($app['directory']).'/oauth2/v2.0/authorize?'.http_build_query([
            'client_id' => $app['client_id'],
            'response_type' => 'code',
            'redirect_uri' => self::redirectUri(),
            'response_mode' => 'query',
            'scope' => self::SCOPES,
            'state' => $state,
            'prompt' => 'select_account',
        ]);
    }

    /**
     * Exchange authorization code for Power BI OAuth tokens.
     *
     * @param  array<string, mixed>  $conn
     * @param  array<string, mixed>  $secretPayload
     * @return array{access_token: string, refresh_token: ?string, expires_at: ?int}
     */
    public function exchangeCode(string $tenantId, array $conn, array $secretPayload, string $code): array
    {
        $app = $this->resolveOAuthApp($tenantId, $conn, $secretPayload);

        return $this->requestToken($app['directory'], [
            'client_id' => $app['client_id'],
            'client_secret' => $app['client_secret'],
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::redirectUri(),
            'scope' => self::SCOPES,
        ]);
    }

    /**
     * @param  array<string, mixed>  $conn
     * @param  array<string, mixed>  $secretPayload
     * @param  (\Closure(array<string, mixed>): void)|null  $onTokenRotate
     * @return array{ok: bool, status: int|null, workspace_count: int, sample: array<int, array<string, mixed>>}
     */
    public function test(string $tenantId, array $conn, array $secretPayload, ?\Closure $onTokenRotate = null): array
    {
        $token = $this->validAccessToken($tenantId, $conn, $secretPayload, $onTokenRotate);
        $res = $this->apiGet($token, '/groups?$top=20');
        $groups = (array) ($res['json']['value'] ?? []);

        $sample = [];
        foreach (array_slice($groups, 0, 5) as $g) {
            $sample[] = [
                'id' => (string) ($g['id'] ?? ''),
                'name' => (string) ($g['name'] ?? ''),
                'type' => (string) ($g['type'] ?? 'Workspace'),
                'state' => (string) ($g['state'] ?? 'Active'),
            ];
        }

        return [
            'ok' => true,
            'status' => $res['status'],
            'workspace_count' => count($groups),
            'sample' => $sample,
        ];
    }

    /**
     * Discover workspaces and metadata summary (workspaces, reports, datasets, dashboards).
     *
     * @param  array<string, mixed>  $conn
     * @param  array<string, mixed>  $secretPayload
     * @param  (\Closure(array<string, mixed>): void)|null  $onTokenRotate
     * @return array{workspaces: array<int, array<string, mixed>>}
     */
    public function discover(string $tenantId, array $conn, array $secretPayload, ?\Closure $onTokenRotate = null): array
    {
        $token = $this->validAccessToken($tenantId, $conn, $secretPayload, $onTokenRotate);
        $res = $this->apiGet($token, '/groups?$top=50');
        $groups = (array) ($res['json']['value'] ?? []);

        $workspaces = [];
        foreach ($groups as $g) {
            $id = (string) ($g['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $workspaces[] = [
                'id' => $id,
                'name' => (string) ($g['name'] ?? $id),
                'type' => (string) ($g['type'] ?? 'Workspace'),
                'state' => (string) ($g['state'] ?? ''),
                'is_read_only' => (bool) ($g['isReadOnly'] ?? false),
            ];
        }

        return ['workspaces' => $workspaces];
    }

    /**
     * Collect METADATA ONLY across selected (or all up to cap) workspaces:
     * workspaces, reports, datasets (+ last refresh status/time + endorsement), dashboards.
     *
     * @param  array<string, mixed>  $conn
     * @param  array<string, mixed>  $secretPayload
     * @param  (\Closure(array<string, mixed>): void)|null  $onTokenRotate
     * @return array{items: array<int, array<string, mixed>>, truncated: bool}
     */
    public function collectMetadata(string $tenantId, array $conn, array $secretPayload, ?\Closure $onTokenRotate = null): array
    {
        $token = $this->validAccessToken($tenantId, $conn, $secretPayload, $onTokenRotate);
        $cfg = (array) ($conn['config_json'] ?? []);
        $selectedIds = array_values(array_filter(array_map('strval', (array) ($cfg['workspace_ids'] ?? []))));
        $maxWorkspaces = (int) config('brain.analytics.powerbi_max_workspaces', 20);
        $maxRefreshes = (int) config('brain.analytics.powerbi_max_refresh_lookups', 50);

        $groupsRes = $this->apiGet($token, '/groups?$top=100');
        $allGroups = (array) ($groupsRes['json']['value'] ?? []);

        $groups = [];
        foreach ($allGroups as $g) {
            $gid = (string) ($g['id'] ?? '');
            if ($gid === '') {
                continue;
            }
            if ($selectedIds !== [] && ! in_array($gid, $selectedIds, true)) {
                continue;
            }
            $groups[] = $g;
        }

        $truncated = count($groups) > $maxWorkspaces;
        $groups = array_slice($groups, 0, $maxWorkspaces);

        $items = [];
        $refreshLookups = 0;

        foreach ($groups as $g) {
            $gid = (string) $g['id'];
            $gName = (string) ($g['name'] ?? $gid);

            $items[] = [
                'kind' => 'workspace',
                'id' => $gid,
                'name' => $gName,
                'workspace_id' => $gid,
                'workspace_name' => $gName,
                'owner' => '',
                'state' => (string) ($g['state'] ?? 'Active'),
                'endorsement' => '',
                'updated_at' => '',
                'web_url' => '',
                'metadata' => ['type' => (string) ($g['type'] ?? 'Workspace'), 'is_read_only' => (bool) ($g['isReadOnly'] ?? false)],
            ];

            // Reports metadata
            $reportsRes = $this->apiGet($token, '/groups/'.rawurlencode($gid).'/reports?$top=100');
            foreach ((array) ($reportsRes['json']['value'] ?? []) as $rep) {
                $rid = (string) ($rep['id'] ?? '');
                if ($rid === '') {
                    continue;
                }
                $items[] = [
                    'kind' => 'report',
                    'id' => $rid,
                    'name' => (string) ($rep['name'] ?? $rid),
                    'workspace_id' => $gid,
                    'workspace_name' => $gName,
                    'owner' => (string) ($rep['modifiedBy'] ?? $rep['createdBy'] ?? ''),
                    'state' => (string) ($rep['reportType'] ?? 'PowerBIReport'),
                    'endorsement' => (string) ($rep['endorsementDetails']['endorsement'] ?? ''),
                    'updated_at' => (string) ($rep['modifiedDateTime'] ?? $rep['createdDateTime'] ?? ''),
                    'web_url' => (string) ($rep['webUrl'] ?? ''),
                    'metadata' => ['dataset_id' => (string) ($rep['datasetId'] ?? '')],
                ];
            }

            // Datasets metadata + last refresh status/time (NEVER row contents)
            $datasetsRes = $this->apiGet($token, '/groups/'.rawurlencode($gid).'/datasets?$top=100');
            foreach ((array) ($datasetsRes['json']['value'] ?? []) as $ds) {
                $did = (string) ($ds['id'] ?? '');
                if ($did === '') {
                    continue;
                }

                $refreshStatus = '';
                $refreshTime = (string) ($ds['createdDate'] ?? '');

                if (! empty($ds['isRefreshable']) && $refreshLookups < $maxRefreshes) {
                    $refreshLookups++;
                    try {
                        $refRes = $this->apiGet($token, '/groups/'.rawurlencode($gid).'/datasets/'.rawurlencode($did).'/refreshes?$top=1');
                        $lastRef = (array) (($refRes['json']['value'][0] ?? []) ?: []);
                        if ($lastRef !== []) {
                            $refreshStatus = (string) ($lastRef['status'] ?? '');
                            $refreshTime = (string) ($lastRef['endTime'] ?? $lastRef['startTime'] ?? $refreshTime);
                        }
                    } catch (ConnectorException $e) {
                        if (in_array($e->errorCode, ['auth_failed', 'rate_limited'], true)) {
                            throw $e;
                        }
                        // Non-refreshable or forbidden refresh history on a single dataset is non-fatal.
                    }
                }

                $items[] = [
                    'kind' => 'dataset',
                    'id' => $did,
                    'name' => (string) ($ds['name'] ?? $did),
                    'workspace_id' => $gid,
                    'workspace_name' => $gName,
                    'owner' => (string) ($ds['configuredBy'] ?? ''),
                    'state' => $refreshStatus !== '' ? $refreshStatus : ((bool) ($ds['isRefreshable'] ?? false) ? 'Refreshable' : 'Static'),
                    'endorsement' => (string) ($ds['endorsementDetails']['endorsement'] ?? ''),
                    'updated_at' => $refreshTime,
                    'web_url' => (string) ($ds['webUrl'] ?? ''),
                    'metadata' => [
                        'is_refreshable' => (bool) ($ds['isRefreshable'] ?? false),
                        'target_storage_mode' => (string) ($ds['targetStorageMode'] ?? ''),
                        'last_refresh_status' => $refreshStatus,
                    ],
                ];
            }

            // Dashboards metadata
            $dashRes = $this->apiGet($token, '/groups/'.rawurlencode($gid).'/dashboards?$top=100');
            foreach ((array) ($dashRes['json']['value'] ?? []) as $db) {
                $dbId = (string) ($db['id'] ?? '');
                if ($dbId === '') {
                    continue;
                }
                $items[] = [
                    'kind' => 'dashboard',
                    'id' => $dbId,
                    'name' => (string) ($db['displayName'] ?? $dbId),
                    'workspace_id' => $gid,
                    'workspace_name' => $gName,
                    'owner' => '',
                    'state' => (bool) ($db['isReadOnly'] ?? false) ? 'ReadOnly' : 'Active',
                    'endorsement' => (string) ($db['endorsementDetails']['endorsement'] ?? ''),
                    'updated_at' => '',
                    'web_url' => (string) ($db['webUrl'] ?? ''),
                    'metadata' => ['is_read_only' => (bool) ($db['isReadOnly'] ?? false)],
                ];
            }
        }

        return ['items' => $items, 'truncated' => $truncated];
    }

    /**
     * @param  array<string, mixed>  $conn
     * @param  array<string, mixed>  $secretPayload
     * @param  (\Closure(array<string, mixed>): void)|null  $onTokenRotate
     */
    private function validAccessToken(string $tenantId, array $conn, array $secretPayload, ?\Closure $onTokenRotate): string
    {
        $access = trim((string) ($secretPayload['access_token'] ?? ''));
        $refresh = trim((string) ($secretPayload['refresh_token'] ?? ''));
        $expiresAt = isset($secretPayload['expires_at']) ? (int) $secretPayload['expires_at'] : null;

        if ($access !== '' && ($expiresAt === null || $expiresAt > time() + 60)) {
            return $access;
        }

        if ($refresh !== '') {
            $app = $this->resolveOAuthApp($tenantId, $conn, $secretPayload);
            $rotated = $this->requestToken($app['directory'], [
                'client_id' => $app['client_id'],
                'client_secret' => $app['client_secret'],
                'grant_type' => 'refresh_token',
                'refresh_token' => $refresh,
                'scope' => self::SCOPES,
            ]);

            $updated = $secretPayload;
            $updated['access_token'] = $rotated['access_token'];
            if ($rotated['refresh_token'] !== null) {
                $updated['refresh_token'] = $rotated['refresh_token'];
            }
            $updated['expires_at'] = $rotated['expires_at'];

            if ($onTokenRotate !== null) {
                $onTokenRotate($updated);
            }

            return $rotated['access_token'];
        }

        throw new ConnectorException('reauthorize', 'Power BI is not signed in or its token expired. Connect Power BI again.', 401);
    }

    /**
     * @param  array<string, string>  $form
     * @return array{access_token: string, refresh_token: ?string, expires_at: ?int}
     */
    private function requestToken(string $directory, array $form): array
    {
        $url = 'https://login.microsoftonline.com/'.rawurlencode($directory).'/oauth2/v2.0/token';
        $res = $this->http->request('POST', $url, ['Accept' => 'application/json'], $form, false, 15, true, true);
        $json = is_array($res['json']) ? $res['json'] : [];
        $access = trim((string) ($json['access_token'] ?? ''));

        if ($access === '') {
            throw new ConnectorException('authorization_failed', 'Microsoft Entra did not issue a Power BI access token.', 401);
        }

        $refresh = isset($json['refresh_token']) && is_string($json['refresh_token']) && $json['refresh_token'] !== ''
            ? $json['refresh_token']
            : null;
        $expiresIn = isset($json['expires_in']) ? (int) $json['expires_in'] : null;

        return [
            'access_token' => $access,
            'refresh_token' => $refresh,
            'expires_at' => $expiresIn !== null ? time() + max(60, $expiresIn) : null,
        ];
    }

    /** @return array{status: int, body: string, json: mixed} */
    private function apiGet(string $accessToken, string $pathAndQuery): array
    {
        $url = AnalyticsRules::POWERBI_API_BASE.'/'.ltrim($pathAndQuery, '/');

        return $this->http->request('GET', $url, [
            'Authorization' => 'Bearer '.$accessToken,
            'Accept' => 'application/json',
        ]);
    }
}
