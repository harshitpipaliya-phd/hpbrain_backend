<?php

declare(strict_types=1);

namespace App\Domain\AtlassianNotion;

use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\ConfluenceSource;
use App\Domain\Ingestion\Sources\JiraSource;
use App\Repositories\AtlassianConnectionRepository;
use App\Repositories\AtlassianSettingsRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Atlassian Cloud orchestration (Confluence Cloud + Jira Cloud).
 *
 * Tenant ids always come from the verified JWT (controller) or the encrypted expiring OAuth
 * state (callback). Shared OAuth 2.0 (3LO) app credentials live in hpbrain_atlassian_settings;
 * each service has its own connection row in hpbrain_atlassian_connections.
 */
final class AtlassianService
{
    public const MAX_SPACES = 10;
    public const MAX_PROJECTS = 10;

    public function __construct(
        private readonly AtlassianClient $atlassian,
        private readonly AtlassianConnectionRepository $connections,
        private readonly AtlassianSettingsRepository $settings,
        private readonly IngestionService $ingestion,
    ) {
    }

    private function client(string $tenantId): AtlassianClient
    {
        $saved = $this->settings->find($tenantId);

        if ($saved === null) {
            return $this->atlassian->withCredentials('', '');
        }

        try {
            return $this->atlassian->withCredentials(
                $saved['client_id'],
                app('encrypter')->decryptString($saved['client_secret_encrypted'])
            );
        } catch (\Throwable) {
            return $this->atlassian->withCredentials('', '');
        }
    }

    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_atlassian_connections');
    }

    public function saveCredentials(string $tenantId, string $clientId, string $clientSecret, string $actor): void
    {
        if (! $this->settings->available()) {
            throw new AtlassianNotionException('migration_pending', 'Atlassian connectors need a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }

        $previous = $this->settings->find($tenantId);
        $this->settings->save($tenantId, $clientId, app('encrypter')->encryptString($clientSecret), $actor);

        if (($previous['client_id'] ?? null) !== $clientId) {
            $this->markAllReauthorize($tenantId, 'The Atlassian app credentials changed. Sign in again.');
        }
    }

    public function clearCredentials(string $tenantId): void
    {
        $this->settings->clear($tenantId);
        $this->markAllReauthorize($tenantId, 'The Atlassian app credentials were removed. Sign in again.');
    }

    private function markAllReauthorize(string $tenantId, string $message): void
    {
        if (! $this->ready()) {
            return;
        }

        foreach ($this->connections->forTenant($tenantId) as $row) {
            $this->connections->update($tenantId, (string) $row['id'], [
                'status' => 'reauthorize',
                'status_message' => $message,
            ]);
        }
    }

    /** @return array<string, mixed> */
    public function status(string $tenantId): array
    {
        $ready = $this->ready();
        $rows = [];

        foreach ($ready ? $this->connections->forTenant($tenantId) : [] as $row) {
            $rows[(string) $row['service']] = $this->view($row);
        }

        $saved = $this->settings->find($tenantId);

        return [
            'ready' => $ready,
            'configured' => $this->client($tenantId)->configured(),
            'credentials' => [
                'source' => $saved !== null ? 'app' : null,
                'client_id' => $saved['client_id'] ?? null,
                'can_save' => $this->settings->available(),
            ],
            'redirect_uri' => AtlassianClient::redirectUri(),
            'services' => [
                'confluence' => $rows['confluence'] ?? null,
                'jira' => $rows['jira'] ?? null,
            ],
        ];
    }

    /** Encrypted, expiring state binds the Atlassian round-trip to tenant, user, and service. */
    public function begin(string $tenantId, string $actor, string $service): string
    {
        AtlassianClient::assertService($service);
        $this->requireReady();

        $state = app('encrypter')->encryptString(json_encode([
            't' => $tenantId,
            'u' => $actor,
            's' => $service,
            'n' => bin2hex(random_bytes(8)),
            'exp' => time() + (int) config('brain.atlassian_notion.atlassian.state_ttl_seconds', 600),
        ]) ?: '{}');

        return $this->client($tenantId)->authUrl($service, $state);
    }

    /** @return array{tenant: string, user: string, service: string} */
    public function verifyState(string $state): array
    {
        try {
            $d = json_decode(app('encrypter')->decryptString($state), true);
        } catch (DecryptException) {
            throw new AtlassianNotionException('bad_state', 'The sign-in link is not valid. Start again from Enterprise Connect.', 400);
        }

        if (! is_array($d) || ! isset($d['t'], $d['u'], $d['s'], $d['exp'])
            || (int) $d['exp'] < time()
            || ! in_array($d['s'], AtlassianClient::SERVICES, true)) {
            throw new AtlassianNotionException('bad_state', 'The sign-in link expired. Start again from Enterprise Connect.', 400);
        }

        return ['tenant' => (string) $d['t'], 'user' => (string) $d['u'], 'service' => (string) $d['s']];
    }

    public function stateService(string $state): ?string
    {
        try {
            $d = json_decode(app('encrypter')->decryptString($state), true);
        } catch (\Throwable) {
            return null;
        }

        return is_array($d) && in_array($d['s'] ?? null, AtlassianClient::SERVICES, true) ? (string) $d['s'] : null;
    }

    /** @return array<string, mixed> */
    public function complete(string $code, string $state): array
    {
        $who = $this->verifyState($state);
        $this->requireReady();

        $client = $this->client($who['tenant']);
        $tokens = $client->exchangeCode($code);
        $expiresAt = $tokens['expires_in'] !== null ? time() + $tokens['expires_in'] : null;
        $session = $client->withSession($tokens['access_token'], $tokens['refresh_token'], $expiresAt);

        $resources = $session->accessibleResources();
        $me = $session->me();
        $firstSite = $resources[0] ?? null;
        $cloudId = $firstSite['id'] ?? null;
        $siteUrl = $firstSite['url'] ?? null;
        $accountEmail = $me['email'] ?? null;
        $accountName = $me['name'] ?? ($firstSite['name'] ?? 'Atlassian Cloud');
        $sealed = $this->seal($tokens['access_token'], $tokens['refresh_token'], $expiresAt);

        $existing = $this->connections->forService($who['tenant'], $who['service']);

        if ($existing) {
            $fields = [
                'token_encrypted' => $sealed,
                'cloud_id' => $cloudId,
                'site_url' => $siteUrl,
                'account_email' => $accountEmail,
                'account_name' => mb_substr((string) $accountName, 0, 255),
                'status' => 'connected',
                'status_message' => null,
            ];

            if ($cloudId !== null && (string) ($existing['cloud_id'] ?? '') !== '' && (string) $existing['cloud_id'] !== $cloudId) {
                $fields += [
                    'scope_json' => null,
                    'sync_state_encrypted' => null,
                    'last_sync_status' => null,
                    'last_sync_message' => null,
                ];
            }

            $row = $this->connections->update($who['tenant'], (string) $existing['id'], $fields);
        } else {
            $row = $this->connections->create($who['tenant'], $who['service'], [
                'token_encrypted' => $sealed,
                'cloud_id' => $cloudId,
                'site_url' => $siteUrl,
                'account_email' => $accountEmail,
                'account_name' => mb_substr((string) $accountName, 0, 255),
                'created_by' => $who['user'],
            ]);
        }

        return $this->view((array) $row);
    }

    // ---- Sites & Scope Browsing ----------------------------------------------

    /** @return array<int, array{id: string, name: string, url: string, scopes: array<int, string>}> */
    public function sites(string $tenantId, string $service): array
    {
        $row = $this->requireConnection($tenantId, $service);

        return $this->guarded($tenantId, $row, fn (AtlassianClient $c) => $c->accessibleResources());
    }

    /** @return array<int, array{id: string, key: string, name: string, type: string, status: string}> */
    public function confluenceSpaces(string $tenantId, string $siteId): array
    {
        $row = $this->requireConnection($tenantId, 'confluence');
        $cid = AtlassianClient::safeCloudId($siteId);

        return $this->guarded($tenantId, $row, function (AtlassianClient $c) use ($cid): array {
            $this->requireAccessibleSite($c, $cid);

            return $c->confluenceSpaces($cid);
        });
    }

    /**
     * @param  array<int, string>  $spaceIds
     * @return array<string, mixed>
     */
    public function chooseConfluenceScope(string $tenantId, string $siteId, array $spaceIds): array
    {
        $row = $this->requireConnection($tenantId, 'confluence');
        $cid = AtlassianClient::safeCloudId($siteId);
        $ids = array_values(array_unique(array_map(fn ($id) => AtlassianClient::safeSpaceId((string) $id), $spaceIds)));

        if ($ids === [] || count($ids) > self::MAX_SPACES) {
            throw new AtlassianNotionException('bad_scope', 'Choose between 1 and '.self::MAX_SPACES.' Confluence spaces.');
        }

        [$site, $names] = $this->guarded($tenantId, $row, function (AtlassianClient $c) use ($cid, $ids): array {
            $site = $this->requireAccessibleSite($c, $cid);
            $names = [];

            foreach ($ids as $sid) {
                $space = $c->confluenceSpace($cid, $sid);
                $names[$sid] = AtlassianText::label($space['name']);
            }

            return [$site, $names];
        });

        $updated = $this->connections->update($tenantId, (string) $row['id'], [
            'cloud_id' => $site['id'],
            'site_url' => $site['url'],
            'scope_json' => [
                'site_id' => $site['id'],
                'site_name' => $site['name'],
                'site_url' => $site['url'],
                'space_ids' => $ids,
                'space_names' => $names,
            ],
            'sync_state_encrypted' => null,
            'last_sync_status' => null,
            'last_sync_message' => null,
        ]);

        return $this->view((array) $updated);
    }

    /** @return array<int, array{id: string, key: string, name: string, project_type: string}> */
    public function jiraProjects(string $tenantId, string $siteId): array
    {
        $row = $this->requireConnection($tenantId, 'jira');
        $cid = AtlassianClient::safeCloudId($siteId);

        return $this->guarded($tenantId, $row, function (AtlassianClient $c) use ($cid): array {
            $this->requireAccessibleSite($c, $cid);

            return $c->jiraProjects($cid);
        });
    }

    /**
     * @param  array<int, string>  $projectKeys
     * @return array<string, mixed>
     */
    public function chooseJiraScope(string $tenantId, string $siteId, array $projectKeys): array
    {
        $row = $this->requireConnection($tenantId, 'jira');
        $cid = AtlassianClient::safeCloudId($siteId);
        $keys = array_values(array_unique(array_map(fn ($k) => AtlassianClient::safeProjectKey((string) $k), $projectKeys)));

        if ($keys === [] || count($keys) > self::MAX_PROJECTS) {
            throw new AtlassianNotionException('bad_scope', 'Choose between 1 and '.self::MAX_PROJECTS.' Jira projects.');
        }

        [$site, $names] = $this->guarded($tenantId, $row, function (AtlassianClient $c) use ($cid, $keys): array {
            $site = $this->requireAccessibleSite($c, $cid);
            $names = [];

            foreach ($keys as $key) {
                $proj = $c->jiraProject($cid, $key);
                $names[$key] = AtlassianText::label($proj['name']);
            }

            return [$site, $names];
        });

        $updated = $this->connections->update($tenantId, (string) $row['id'], [
            'cloud_id' => $site['id'],
            'site_url' => $site['url'],
            'scope_json' => [
                'site_id' => $site['id'],
                'site_name' => $site['name'],
                'site_url' => $site['url'],
                'project_keys' => $keys,
                'project_names' => $names,
            ],
            'sync_state_encrypted' => null,
            'last_sync_status' => null,
            'last_sync_message' => null,
        ]);

        return $this->view((array) $updated);
    }

    /** @return array{id: string, name: string, url: string, scopes: array<int, string>} */
    private function requireAccessibleSite(AtlassianClient $client, string $cloudId): array
    {
        foreach ($client->accessibleResources() as $site) {
            if ($site['id'] === $cloudId) {
                return $site;
            }
        }

        throw new AtlassianNotionException('not_found', 'That Atlassian site is not accessible with this connection.', 404);
    }

    // ---- Disconnect & Sync ---------------------------------------------------

    public function disconnect(string $tenantId, string $service): void
    {
        AtlassianClient::assertService($service);

        if (! $this->ready()) {
            return;
        }

        $row = $this->connections->forService($tenantId, $service);

        if ($row) {
            $this->connections->delete($tenantId, (string) $row['id']);
        }
    }

    /** @param array<string, mixed> $row */
    public function isRunning(array $row): bool
    {
        return ($row['last_sync_status'] ?? null) === 'running'
            && isset($row['updated_date'])
            && strtotime((string) $row['updated_date'].' UTC') > time() - 1800;
    }

    /** @return array<string, mixed> */
    public function markQueued(string $tenantId, string $service): array
    {
        $row = $this->requireConnection($tenantId, $service);

        if (! is_array($row['scope_json'] ?? null) || $row['scope_json'] === []) {
            throw new AtlassianNotionException('no_scope', $service === 'confluence'
                ? 'Choose a Confluence site and spaces first.'
                : 'Choose a Jira site and projects first.');
        }

        if (! $this->connections->claimSync($tenantId, (string) $row['id'])) {
            throw new AtlassianNotionException('sync_active', 'A sync is already running for this connection.', 409);
        }

        return $this->view((array) $this->connections->forService($tenantId, $service));
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int, retryable: bool} */
    public function run(string $tenantId, string $service, string $actor): array
    {
        $row = $this->requireConnection($tenantId, $service);
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'retryable' => false];
        $class = self::sourceClass($service);
        $dataset = $class::datasetName((string) $row['id']);

        try {
            $result = $this->guarded($tenantId, $row, function (AtlassianClient $c) use ($tenantId, $row, $service, $actor, $class): array {
                $id = (string) $row['id'];
                $scope = is_array($row['scope_json'] ?? null) ? $row['scope_json'] : [];
                $account = (string) ($row['account_email'] ?? ($row['account_name'] ?? 'Atlassian'));
                $source = new $class($tenantId, $id, $c, $scope, $account);
                $fieldMap = $service === 'confluence'
                    ? ['external_ref' => '_src_key', 'subject_ref' => 'title', 'evidence_timestamp' => 'modified_at', 'category' => 'space_name']
                    : ['external_ref' => '_src_key', 'subject_ref' => 'summary', 'evidence_timestamp' => 'updated_at', 'category' => 'issue_type'];
                $this->registerSource($tenantId, $row, $service, $fieldMap, $actor);

                $batch = $source->fetch($this->openState($row));
                $preview = $this->ingestion->preview($batch, $actor, $fieldMap);
                $res = $this->ingestion->commit((string) $preview['job']['id'], $batch, $fieldMap, $actor);

                return ['read' => $batch->count(), 'res' => $res, 'source' => $source];
            });

            /** @var ConfluenceSource|JiraSource $source */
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
            $total = DB::table('hpbrain_operational_records')
                ->where('tenant_id', $tenantId)
                ->where('dataset', $dataset)
                ->count();
            $notes = $source->notes();

            if (! $clean) {
                $notes[] = 'Some items could not be written. See the import log.';
            }

            $fields = [
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_status' => $clean ? 'success' : ($out['imported'] + $out['updated'] > 0 ? 'partial' : 'failed'),
                'last_sync_message' => $notes === [] ? null : mb_substr(implode(' ', $notes), 0, 500),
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
        } catch (AtlassianNotionException $e) {
            $out['errors'] = 1;
            $out['retryable'] = in_array($e->errorCode, ['atlassian_unavailable', 'rate_limited'], true);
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
            Log::error('atlassian.sync_error', ['service' => $service, 'exception' => $e::class]);
            $out['errors'] = 1;
            $this->connections->update($tenantId, (string) $row['id'], [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
            ]);
        }

        return $out;
    }

    /** @return class-string<ConfluenceSource|JiraSource> */
    private static function sourceClass(string $service): string
    {
        return $service === 'confluence' ? ConfluenceSource::class : JiraSource::class;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public function view(array $row): array
    {
        $status = (string) ($row['status'] ?? 'connected');

        if ($status === 'connected' && $this->isRunning($row)) {
            $status = 'syncing';
        }

        return [
            'id' => $row['id'],
            'service' => $row['service'] ?? null,
            'cloud_id' => $row['cloud_id'] ?? null,
            'site_url' => $row['site_url'] ?? null,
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

    private function requireReady(): void
    {
        if (! $this->ready()) {
            throw new AtlassianNotionException('migration_pending', 'Atlassian connectors need a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }
    }

    /** @return array<string, mixed> */
    private function requireConnection(string $tenantId, string $service): array
    {
        AtlassianClient::assertService($service);
        $this->requireReady();

        return $this->connections->forService($tenantId, $service)
            ?? throw new AtlassianNotionException('not_connected', ($service === 'confluence' ? 'Confluence' : 'Jira').' is not connected.', 404);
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
            'r' => is_string($d['r'] ?? null) ? $d['r'] : null,
            'e' => isset($d['e']) ? (int) $d['e'] : null,
        ];
    }

    /**
     * @template T
     * @param  array<string, mixed>  $row
     * @param  callable(AtlassianClient): T  $fn
     * @return T
     */
    private function guarded(string $tenantId, array $row, callable $fn): mixed
    {
        try {
            $t = $this->open((string) ($row['token_encrypted'] ?? ''));
        } catch (\Throwable) {
            $this->connections->update($tenantId, (string) $row['id'], [
                'status' => 'reauthorize',
                'status_message' => 'Stored Atlassian access could not be read. Reconnect.',
            ]);

            throw new AtlassianNotionException('reauthorize', 'Stored Atlassian access could not be read. Reconnect.', 401);
        }

        $session = $this->client($tenantId)->withSession(
            $t['a'],
            $t['r'],
            $t['e'],
            function (string $access, ?string $refresh, ?int $exp) use ($tenantId, $row): void {
                $this->connections->update($tenantId, (string) $row['id'], [
                    'token_encrypted' => $this->seal($access, $refresh, $exp),
                ]);
            }
        );

        try {
            return $fn($session);
        } catch (AtlassianNotionException $e) {
            if ($e->errorCode === 'reauthorize') {
                $this->connections->update($tenantId, (string) $row['id'], [
                    'status' => 'reauthorize',
                    'status_message' => 'Atlassian access was revoked or expired.',
                ]);
            }

            throw $e;
        }
    }

    /** @param array<string, mixed> $row @param array<string, string> $fieldMap */
    private function registerSource(string $tenantId, array $row, string $service, array $fieldMap, string $actor): void
    {
        $id = (string) $row['id'];
        $class = self::sourceClass($service);
        $sourceKey = $class::sourceKey($id);
        $dataset = $class::datasetName($id);
        $siteLabel = (string) ($row['scope_json']['site_name'] ?? ($row['account_name'] ?? 'cloud'));
        $label = ($service === 'confluence' ? 'Confluence · ' : 'Jira · ').$siteLabel;
        $now = gmdate('Y-m-d H:i:s');
        $payload = [
            'display_name' => mb_substr($label, 0, 255),
            'source_type' => 'dataset',
            'config' => json_encode([
                'dataset' => $dataset,
                'connection_id' => $id,
                'measure_optional' => true,
                'sync_mode' => 'upsert',
                'domain' => 'generic',
            ]),
            'field_map' => json_encode($fieldMap),
            'is_active' => 1,
            'updated_date' => $now,
        ];

        $exists = DB::table('hpbrain_data_sources')
            ->where('tenant_id', $tenantId)
            ->where('source_key', $sourceKey)
            ->exists();

        if ($exists) {
            DB::table('hpbrain_data_sources')
                ->where('tenant_id', $tenantId)
                ->where('source_key', $sourceKey)
                ->update($payload);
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
}
