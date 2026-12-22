<?php

declare(strict_types=1);

namespace App\Domain\Microsoft;

use App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\OneDriveSource;
use App\Domain\Ingestion\Sources\OutlookSource;
use App\Domain\Ingestion\Sources\SharePointSource;
use App\Domain\Ingestion\Sources\TeamsSource;
use App\Repositories\MicrosoftConnectionRepository;
use App\Repositories\MicrosoftSettingsRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Microsoft 365 connector orchestration (SharePoint, Outlook, OneDrive, Teams). Tenant ids always
 * come from the verified token (controller) or from the encrypted OAuth state
 * (callback) — never from a request parameter. One connection per (tenant, service).
 *
 * Secrets at rest, all sealed with the application key: the Entra app's client
 * secret, each connection's refresh token, and the Graph delta links. Access
 * tokens are never stored.
 */
final class MicrosoftService
{
    public function __construct(
        private readonly MicrosoftGraphClient $graph,
        private readonly MicrosoftConnectionRepository $connections,
        private readonly MicrosoftSettingsRepository $settings,
        private readonly IngestionService $ingestion,
        private readonly GraphEnrichmentPipelineService $enrichment,
    ) {
    }

    /** The Graph client for one organization: its own saved Entra app, else the server-wide one. */
    private function client(string $tenantId): MicrosoftGraphClient
    {
        $saved = $this->settings->find($tenantId);

        if ($saved === null) {
            return $this->graph;
        }

        try {
            return $this->graph->withCredentials($saved['client_id'], app('encrypter')->decryptString($saved['client_secret_encrypted']), $saved['directory']);
        } catch (\Throwable) {
            // Unreadable (application key changed): behave as "not configured" so the admin re-enters it.
            return $this->graph->withCredentials('', '', $saved['directory']);
        }
    }

    /** @return 'app'|'server'|null */
    private function credentialSource(string $tenantId): ?string
    {
        if ($this->settings->find($tenantId) !== null) {
            return 'app';
        }

        return $this->graph->configured() ? 'server' : null;
    }

    /** Save the organization's Entra app. A different app or directory invalidates every existing sign-in. */
    public function saveCredentials(string $tenantId, string $clientId, string $clientSecret, ?string $directory, string $actor): void
    {
        if (! $this->settings->available()) {
            throw new MicrosoftException('migration_pending', 'Microsoft 365 needs a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }

        $previous = $this->settings->find($tenantId);
        $directory = $directory !== null && $directory !== '' ? $directory : ($previous['directory'] ?? (string) (config('brain.microsoft.directory') ?: 'organizations'));

        if (! MicrosoftGraphClient::validDirectory($directory)) {
            throw new MicrosoftException('bad_directory', 'The directory must be a tenant id (GUID), a domain name, or common, organizations or consumers.');
        }

        $changed = ($previous['client_id'] ?? null) !== $clientId || ($previous['directory'] ?? null) !== $directory;
        $this->settings->save($tenantId, $clientId, app('encrypter')->encryptString($clientSecret), $directory, $actor);

        if ($changed) {
            $this->markAllReauthorize($tenantId, 'The Microsoft app credentials changed. Sign in again.');
        }
    }

    public function clearCredentials(string $tenantId): void
    {
        $this->settings->clear($tenantId);
        $this->markAllReauthorize($tenantId, 'The Microsoft app credentials were removed. Sign in again.');
    }

    private function markAllReauthorize(string $tenantId, string $message): void
    {
        if (! $this->ready()) {
            return;
        }

        foreach ($this->connections->forTenant($tenantId) as $row) {
            $this->connections->update($tenantId, (string) $row['id'], ['status' => 'reauthorize', 'status_message' => $message]);
        }
    }

    /** The connector's tables exist only after its migration has been run. */
    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_ms_connections');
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
                'source' => $this->credentialSource($tenantId),
                'client_id' => $saved['client_id'] ?? null,   // the secret is never returned
                'directory' => $this->client($tenantId)->directory(),
                'can_save' => $this->settings->available(),
            ],
            'redirect_uri' => MicrosoftGraphClient::redirectUri(),
            'services' => [
                'sharepoint' => $rows['sharepoint'] ?? null, 'outlook' => $rows['outlook'] ?? null,
                'onedrive' => $rows['onedrive'] ?? null, 'teams' => $rows['teams'] ?? null,
            ],
        ];
    }

    /** Encrypted, expiring state binds the Microsoft round-trip to this tenant, user AND service. */
    public function begin(string $tenantId, string $actor, string $service): string
    {
        MicrosoftGraphClient::assertService($service);
        $this->requireReady();
        $state = app('encrypter')->encryptString(json_encode([
            't' => $tenantId, 'u' => $actor, 's' => $service, 'n' => bin2hex(random_bytes(8)),
            'exp' => time() + (int) config('brain.microsoft.state_ttl_seconds', 600),
        ]) ?: '{}');

        return $this->client($tenantId)->authUrl($service, $state);
    }

    /** @return array{tenant: string, user: string, service: string} */
    public function verifyState(string $state): array
    {
        try {
            $d = json_decode(app('encrypter')->decryptString($state), true);
        } catch (DecryptException) {
            throw new MicrosoftException('bad_state', 'The sign-in link is not valid. Start again from Enterprise Connect.', 400);
        }

        if (! is_array($d) || ! isset($d['t'], $d['u'], $d['s'], $d['exp']) || (int) $d['exp'] < time()
            || ! in_array($d['s'], MicrosoftGraphClient::SERVICES, true)) {
            throw new MicrosoftException('bad_state', 'The sign-in link expired. Start again from Enterprise Connect.', 400);
        }

        return ['tenant' => (string) $d['t'], 'user' => (string) $d['u'], 'service' => (string) $d['s']];
    }

    /**
     * The service named inside an authentic state, even an expired one — only so the callback can say
     * which card to refresh. Returns null for anything that does not decrypt. Grants nothing.
     */
    public function stateService(string $state): ?string
    {
        try {
            $d = json_decode(app('encrypter')->decryptString($state), true);
        } catch (\Throwable) {
            return null;
        }

        return is_array($d) && in_array($d['s'] ?? null, MicrosoftGraphClient::SERVICES, true) ? (string) $d['s'] : null;
    }

    /** @return array<string, mixed> the connection view */
    public function complete(string $code, string $state): array
    {
        $who = $this->verifyState($state);
        $this->requireReady();
        $client = $this->client($who['tenant']);
        $tokens = $client->exchangeCode($who['service'], $code);
        $me = $client->withAccessToken($who['service'], $tokens['access_token'])->me();
        $sealed = app('encrypter')->encryptString($tokens['refresh_token']);
        $existing = $this->connections->forService($who['tenant'], $who['service']);

        if ($existing) {
            $fields = [
                'refresh_token_encrypted' => $sealed, 'account_email' => $me['email'], 'account_name' => mb_substr($me['name'], 0, 255),
                'status' => 'connected', 'status_message' => null,
            ];

            if (strcasecmp((string) ($existing['account_email'] ?? ''), $me['email']) !== 0) {
                // A different account is a different data set: never carry the old scope or cursor over.
                $fields += ['scope_json' => null, 'delta_state_encrypted' => null, 'last_sync_status' => null, 'last_sync_message' => null];
            }

            $row = $this->connections->update($who['tenant'], (string) $existing['id'], $fields);
        } else {
            $row = $this->connections->create($who['tenant'], $who['service'], [
                'refresh_token_encrypted' => $sealed, 'account_email' => $me['email'], 'account_name' => mb_substr($me['name'], 0, 255),
                'created_by' => $who['user'],
            ]);
        }

        return $this->view((array) $row);
    }

    // ---- SharePoint browsing and scope --------------------------------------

    /** @return array<int, array<string, string>> */
    public function sites(string $tenantId, string $search): array
    {
        $row = $this->requireConnection($tenantId, 'sharepoint');

        return $this->guarded($tenantId, $row, fn (MicrosoftGraphClient $g) => $g->searchSites($search));
    }

    /** @return array<int, array<string, string>> */
    public function drives(string $tenantId, string $siteId): array
    {
        $row = $this->requireConnection($tenantId, 'sharepoint');

        return $this->guarded($tenantId, $row, fn (MicrosoftGraphClient $g) => $g->siteDrives($siteId));
    }

    /** @return array<int, array<string, string>> */
    public function folders(string $tenantId, string $driveId, string $parent): array
    {
        $row = $this->requireConnection($tenantId, 'sharepoint');

        return $this->guarded($tenantId, $row, fn (MicrosoftGraphClient $g) => $g->driveFolders($driveId, $parent));
    }

    /**
     * Choose the document library (and optionally a folder in it). The drive and folder are
     * verified with Graph using THIS connection's token, and the folder path is taken from
     * Graph, not from the request.
     *
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    public function chooseSharePointScope(string $tenantId, array $d): array
    {
        $row = $this->requireConnection($tenantId, 'sharepoint');
        $siteId = MicrosoftGraphClient::safeId((string) $d['site_id'], 'site id');
        $driveId = MicrosoftGraphClient::safeId((string) $d['drive_id'], 'drive id');
        $folderId = isset($d['folder_id']) && $d['folder_id'] !== '' ? MicrosoftGraphClient::safeId((string) $d['folder_id'], 'folder id') : null;

        [$drive, $folder] = $this->guarded($tenantId, $row, fn (MicrosoftGraphClient $g) => [$g->drive($driveId), $folderId !== null ? $g->folder($driveId, $folderId) : null]);

        return $this->saveScope($tenantId, $row, [
            'site_id' => $siteId, 'site_name' => self::label((string) ($d['site_name'] ?? '')),
            'drive_id' => $driveId, 'drive_name' => self::label($drive['name']),
            'folder_id' => $folder['id'] ?? null, 'folder_name' => isset($folder) ? self::label($folder['name']) : null,
            'folder_path' => $folder['path'] ?? null,
        ]);
    }

    // ---- Outlook browsing and scope -----------------------------------------

    /** @return array<int, array<string, mixed>> */
    public function mailFolders(string $tenantId): array
    {
        $row = $this->requireConnection($tenantId, 'outlook');

        return $this->guarded($tenantId, $row, fn (MicrosoftGraphClient $g) => $g->mailFolders());
    }

    /**
     * @param  array<string, mixed>  $d {folder_ids, include_calendar, days_back}
     * @return array<string, mixed>
     */
    public function chooseOutlookScope(string $tenantId, array $d): array
    {
        $row = $this->requireConnection($tenantId, 'outlook');
        $ids = array_values(array_unique(array_map(fn ($i) => MicrosoftGraphClient::safeId((string) $i, 'folder id'), (array) $d['folder_ids'])));
        $names = $this->guarded($tenantId, $row, function (MicrosoftGraphClient $g) use ($ids): array {
            $out = [];

            foreach ($ids as $id) {
                $out[$id] = self::label($g->mailFolder($id)['name']);
            }

            return $out;
        });

        return $this->saveScope($tenantId, $row, [
            'folder_ids' => $ids, 'folder_names' => $names,
            'include_calendar' => (bool) $d['include_calendar'], 'days_back' => (int) $d['days_back'],
        ]);
    }

    // ---- OneDrive browsing and scope ----------------------------------------

    /** @return array{drive: array{id: string, name: string}, folders: array<int, array<string, string>>} folders of the signed-in user's own drive */
    public function oneDriveFolders(string $tenantId, string $parent): array
    {
        $row = $this->requireConnection($tenantId, 'onedrive');

        return $this->guarded($tenantId, $row, function (MicrosoftGraphClient $g) use ($parent): array {
            $drive = $g->myDrive();

            return ['drive' => $drive, 'folders' => $g->driveFolders($drive['id'], $parent)];
        });
    }

    /**
     * Whole drive, or one folder of it. The drive is the signed-in user's own (read from Graph, never
     * from the request); the folder is verified with this connection's token and its path comes from Graph.
     *
     * @param  array<string, mixed>  $d {folder_id?}
     * @return array<string, mixed>
     */
    public function chooseOneDriveScope(string $tenantId, array $d): array
    {
        $row = $this->requireConnection($tenantId, 'onedrive');
        $folderId = isset($d['folder_id']) && $d['folder_id'] !== '' ? MicrosoftGraphClient::safeId((string) $d['folder_id'], 'folder id') : null;

        [$drive, $folder] = $this->guarded($tenantId, $row, function (MicrosoftGraphClient $g) use ($folderId): array {
            $drive = $g->myDrive();

            return [$drive, $folderId !== null ? $g->folder($drive['id'], $folderId) : null];
        });

        return $this->saveScope($tenantId, $row, [
            'drive_id' => $drive['id'], 'drive_name' => self::label($drive['name']),
            'folder_id' => $folder['id'] ?? null, 'folder_name' => isset($folder) ? self::label($folder['name']) : null,
            'folder_path' => $folder['path'] ?? null,
        ]);
    }

    // ---- Teams browsing and scope -------------------------------------------

    /** @return array<int, array{team_id: string, team_name: string, channel_id: string, channel_name: string}> */
    public function teamsChannels(string $tenantId): array
    {
        $row = $this->requireConnection($tenantId, 'teams');

        return $this->guarded($tenantId, $row, function (MicrosoftGraphClient $g): array {
            $out = [];

            foreach (array_slice($g->joinedTeams(), 0, 50) as $team) {
                try {
                    $channels = $g->teamChannels($team['id']);
                } catch (MicrosoftException $e) {
                    if (in_array($e->errorCode, ['forbidden', 'not_found', 'bad_id'], true)) {
                        continue;   // a team whose channels this account cannot list is simply not offered
                    }

                    throw $e;
                }

                foreach (array_slice($channels, 0, 100) as $c) {
                    $out[] = ['team_id' => $team['id'], 'team_name' => self::label($team['name']), 'channel_id' => $c['id'], 'channel_name' => self::label($c['name'])];
                }
            }

            return $out;
        });
    }

    /**
     * Every channel is verified with Graph using THIS connection's token (so only channels the
     * signed-in account can read are accepted) and the saved names come from Graph, not the request.
     *
     * @param  array<string, mixed>  $d {channels: [{team_id, channel_id}], days_back}
     * @return array<string, mixed>
     */
    public function chooseTeamsScope(string $tenantId, array $d): array
    {
        $row = $this->requireConnection($tenantId, 'teams');
        $pairs = [];

        foreach ((array) $d['channels'] as $c) {
            $team = (string) $c['team_id'];
            $channel = (string) $c['channel_id'];
            MicrosoftGraphClient::teamsId($team, 'team id');
            MicrosoftGraphClient::teamsId($channel, 'channel id');
            $pairs[$team.'|'.$channel] = [$team, $channel];
        }

        $channels = $this->guarded($tenantId, $row, function (MicrosoftGraphClient $g) use ($pairs): array {
            $out = [];
            $teamNames = [];

            foreach ($pairs as [$team, $channel]) {
                $teamNames[$team] ??= self::label($g->team($team)['name']);
                $out[] = [
                    'team_id' => $team, 'team_name' => $teamNames[$team],
                    'channel_id' => $channel, 'channel_name' => self::label($g->channel($team, $channel)['name']),
                ];
            }

            return $out;
        });

        return $this->saveScope($tenantId, $row, ['channels' => $channels, 'days_back' => (int) $d['days_back']]);
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $scope @return array<string, mixed> */
    private function saveScope(string $tenantId, array $row, array $scope): array
    {
        $updated = $this->connections->update($tenantId, (string) $row['id'], [
            'scope_json' => $scope,
            // A different scope is a different data set: start from scratch.
            'delta_state_encrypted' => null, 'last_sync_status' => null, 'last_sync_message' => null,
        ]);

        return $this->view((array) $updated);
    }

    /** @return class-string<SharePointSource|OutlookSource|TeamsSource> */
    private static function sourceClass(string $service): string
    {
        return match ($service) {
            'sharepoint' => SharePointSource::class, 'onedrive' => OneDriveSource::class,
            'teams' => TeamsSource::class, default => OutlookSource::class,
        };
    }

    private static function label(string $s): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s)), 0, 255);
    }

    // ---- Disconnect ----------------------------------------------------------

    /**
     * Forget the link: the row, and with it the sealed refresh token and delta state, is deleted.
     * Microsoft offers no revoke call for a single refresh token without admin-side action, so
     * nothing is sent to Microsoft; the user or admin can remove the app's access in their
     * Microsoft account / Entra ID. Imported records stay.
     */
    public function disconnect(string $tenantId, string $service): void
    {
        MicrosoftGraphClient::assertService($service);

        if (! $this->ready()) {
            return;
        }

        $row = $this->connections->forService($tenantId, $service);

        if ($row) {
            $this->connections->delete($tenantId, (string) $row['id']);
        }
    }

    // ---- Sync ----------------------------------------------------------------

    /** True when a sync for this connection started in the last 30 minutes and has not finished. */
    public function isRunning(array $row): bool
    {
        return ($row['last_sync_status'] ?? null) === 'running'
            && isset($row['updated_date']) && strtotime((string) $row['updated_date'].' UTC') > time() - 1800;
    }

    /** Marks the run as started (atomically); throws if one is already active. @return array<string, mixed> */
    public function markQueued(string $tenantId, string $service): array
    {
        $row = $this->requireConnection($tenantId, $service);

        if (! is_array($row['scope_json'] ?? null) || $row['scope_json'] === []) {
            throw new MicrosoftException('no_scope', match ($service) {
                'sharepoint' => 'Choose a site and document library first.',
                'onedrive' => 'Choose what to import from OneDrive first.',
                'teams' => 'Choose the Teams channels first.',
                default => 'Choose the mail folders first.',
            });
        }

        if (! $this->connections->claimSync($tenantId, (string) $row['id'])) {
            throw new MicrosoftException('sync_active', 'A sync is already running for this connection.', 409);
        }

        return $this->view((array) $this->connections->forService($tenantId, $service));
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int, retryable: bool} */
    public function run(string $tenantId, string $service, string $actor): array
    {
        $row = $this->requireConnection($tenantId, $service);
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'retryable' => false];
        $dataset = self::sourceClass($service)::datasetName((string) $row['id']);

        try {
            $result = $this->guarded($tenantId, $row, function (MicrosoftGraphClient $g) use ($tenantId, $row, $actor, $service): array {
                $id = (string) $row['id'];
                $scope = is_array($row['scope_json'] ?? null) ? $row['scope_json'] : [];
                $account = (string) ($row['account_email'] ?? '');
                $class = self::sourceClass($service);
                $source = new $class($tenantId, $id, $g, $scope, $account);
                $fieldMap = match ($service) {
                    'sharepoint', 'onedrive' => ['external_ref' => '_src_key', 'subject_ref' => 'name', 'evidence_timestamp' => 'modified_time', 'category' => 'mime_type'],
                    'teams' => ['external_ref' => '_src_key', 'subject_ref' => 'channel', 'evidence_timestamp' => 'created_at', 'category' => 'kind'],
                    default => ['external_ref' => '_src_key', 'subject_ref' => 'subject', 'evidence_timestamp' => 'occurred_at', 'category' => 'kind'],
                };
                $this->registerSource($tenantId, $row, $service, $fieldMap, $actor);

                $batch = $source->fetch($this->openState($row));
                $preview = $this->ingestion->preview($batch, $actor, $fieldMap);
                $res = $this->ingestion->commit((string) $preview['job']['id'], $batch, $fieldMap, $actor);
                // Primary sync commits first; enrichment is a best-effort
                // side effect. Note: Graph sources are stream-backed, so
                // this is a second full read of the batch (a second real
                // Graph API call per item) — see StorageConnectorService::
                // run()'s identical note for why that's an accepted,
                // pre-existing IngestionBatch trade-off, not new here.
                $this->enrichBatch($tenantId, $service, $batch);

                return ['read' => $batch->count(), 'res' => $res, 'source' => $source];
            });

            /** @var SharePointSource|OutlookSource|TeamsSource $source */
            $source = $result['source'];
            $res = $result['res'];
            $out = ['read' => $result['read'], 'imported' => (int) $res['success'], 'updated' => (int) ($res['updated'] ?? 0), 'skipped' => (int) $res['skipped'], 'errors' => (int) $res['errors'], 'retryable' => false];
            $clean = $out['errors'] === 0;
            $total = DB::table('hpbrain_operational_records')->where('tenant_id', $tenantId)->where('dataset', $dataset)->count();
            $notes = $source->notes();

            if (($removed = $this->presentInBrain($tenantId, $dataset, $source->removedKeys())) > 0) {
                $notes[] = $removed.' removed upstream (kept in Brain; removals are not propagated).';
            }

            if (! $clean) {
                $notes[] = 'Some items could not be written. See the import log.';
            }

            $fields = [
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_status' => $clean ? 'success' : ($out['imported'] + $out['updated'] > 0 ? 'partial' : 'failed'),
                'last_sync_message' => $notes === [] ? null : mb_substr(implode(' ', $notes), 0, 500),
                'record_count' => $total,
                'status' => 'connected', 'status_message' => null,
            ];

            // Only a clean, complete read advances the saved cursor; a cursor Graph rejected is dropped.
            if ($clean) {
                $next = $source->resultCheckpoint();

                if ($next !== null) {
                    $fields['delta_state_encrypted'] = app('encrypter')->encryptString($next);
                } elseif ($source->stateWasReset()) {
                    $fields['delta_state_encrypted'] = null;
                }
            }

            $this->connections->update($tenantId, (string) $row['id'], $fields);
        } catch (MicrosoftException $e) {
            $out['errors'] = 1;
            $out['retryable'] = in_array($e->errorCode, ['microsoft_unavailable', 'rate_limited'], true);
            $fields = ['last_sync_status' => 'failed', 'last_sync_message' => $e->getMessage(), 'last_sync_at' => gmdate('Y-m-d H:i:s')];

            if ($e->errorCode === 'reauthorize') {
                $fields += ['status' => 'reauthorize', 'status_message' => $e->getMessage()];
            } elseif (! $out['retryable']) {
                $fields += ['status' => 'error', 'status_message' => $e->getMessage()];
            }

            $this->connections->update($tenantId, (string) $row['id'], $fields);
        } catch (\Throwable $e) {
            Log::error('microsoft.sync_error', ['service' => $service, 'exception' => $e::class]);
            $out['errors'] = 1;
            $this->connections->update($tenantId, (string) $row['id'], [
                'last_sync_status' => 'failed', 'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
            ]);
        }

        return $out;
    }

    /**
     * Self-Evolving KG — SharePoint/OneDrive, Teams, and Outlook rows differ
     * in which field carries the title/sender, so this reads defensively
     * across all three shapes rather than branching on $service. `text` is
     * only populated for eligible content (SharePoint: text-like files
     * under 2MB only, binary/Office/PDF get metadata only; Teams/Outlook:
     * always, clipped to ~4000 chars) — a metadata-only row correctly scores
     * low_confidence in GraphEnrichmentEngine rather than auto-accepting an
     * unread file. Same try/catch-swallow resilience as
     * StorageConnectorService::enrichBatch() — a KG-side failure must never
     * break the real Microsoft 365 sync.
     */
    private function enrichBatch(string $tenantId, string $service, IngestionBatch $batch): void
    {
        foreach ($batch->rows() as $row) {
            try {
                $sourceRef = (string) ($row['_src_key'] ?? '');
                if ($sourceRef === '') {
                    continue;
                }

                $title = (string) ($row['name'] ?? $row['subject'] ?? $sourceRef);
                $author = $row['sender'] ?? null;

                $this->enrichment->process(
                    sourceType: 'document',
                    payload: array_filter([
                        'document_id' => $sourceRef,
                        'title' => $title,
                        'content' => (string) ($row['text'] ?? ''),
                        'document_type' => (string) ($row['mime_type'] ?? $row['kind'] ?? 'KnowledgeAsset'),
                        'author' => $author,
                        'extracted_at' => (string) ($row['modified_time'] ?? $row['created_at'] ?? $row['occurred_at'] ?? gmdate('c')),
                    ], static fn ($v) => $v !== null),
                    tenant: $tenantId,
                    domainContext: 'EB',
                    dedupKey: "microsoft:{$service}:{$sourceRef}",
                );
            } catch (\Throwable $e) {
                Log::warning('microsoft.enrichment_failed', [
                    'tenant' => $tenantId,
                    'service' => $service,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /** @param array<int, string> $keys how many of these natural keys are already stored (removals Graph reported) */
    private function presentInBrain(string $tenantId, string $dataset, array $keys): int
    {
        $n = 0;

        foreach (array_chunk(array_values(array_unique($keys)), 500) as $chunk) {
            $n += DB::table('hpbrain_operational_records')->where('tenant_id', $tenantId)->where('dataset', $dataset)->whereIn('natural_key', $chunk)->count();
        }

        return $n;
    }

    /** @param array<string, mixed> $row */
    private function openState(array $row): ?string
    {
        $sealed = (string) ($row['delta_state_encrypted'] ?? '');

        if ($sealed === '') {
            return null;
        }

        try {
            return app('encrypter')->decryptString($sealed);
        } catch (\Throwable) {
            return null;   // unreadable (application key changed): read everything again
        }
    }

    /**
     * The connection as the API returns it. Never includes any secret.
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
            'id' => $row['id'], 'service' => $row['service'] ?? null,
            'account_email' => $row['account_email'] ?? null, 'account_name' => $row['account_name'] ?? null,
            'scope' => is_array($row['scope_json'] ?? null) ? $row['scope_json'] : null,
            'status' => $status, 'status_message' => $row['status_message'] ?? null,
            'last_sync_at' => $row['last_sync_at'] ?? null, 'last_sync_status' => $row['last_sync_status'] ?? null,
            'last_sync_message' => $row['last_sync_message'] ?? null, 'record_count' => (int) ($row['record_count'] ?? 0),
            'created_date' => $row['created_date'] ?? null,
        ];
    }

    private function requireReady(): void
    {
        if (! $this->ready()) {
            throw new MicrosoftException('migration_pending', 'Microsoft 365 needs a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }
    }

    /** @return array<string, mixed> */
    private function requireConnection(string $tenantId, string $service): array
    {
        MicrosoftGraphClient::assertService($service);
        $this->requireReady();

        return $this->connections->forService($tenantId, $service)
            ?? throw new MicrosoftException('not_connected', (['sharepoint' => 'SharePoint', 'onedrive' => 'OneDrive', 'teams' => 'Teams'][$service] ?? 'Outlook').' is not connected.', 404);
    }

    /**
     * Opens the sealed refresh token and runs $fn with a Graph client that mints, refreshes and
     * (when Microsoft rotates it) re-seals the token. A revoked grant marks the connection so the
     * UI can ask the user to reconnect.
     *
     * @template T
     * @param  array<string, mixed>  $row
     * @param  callable(MicrosoftGraphClient): T  $fn
     * @return T
     */
    private function guarded(string $tenantId, array $row, callable $fn): mixed
    {
        try {
            $refresh = app('encrypter')->decryptString((string) ($row['refresh_token_encrypted'] ?? ''));
        } catch (\Throwable) {
            $this->connections->update($tenantId, (string) $row['id'], ['status' => 'reauthorize', 'status_message' => 'Stored Microsoft access could not be read. Reconnect.']);

            throw new MicrosoftException('reauthorize', 'Stored Microsoft access could not be read. Reconnect the service.', 401);
        }

        $session = $this->client($tenantId)->withSession((string) $row['service'], $refresh, function (string $rotated) use ($tenantId, $row): void {
            $this->connections->update($tenantId, (string) $row['id'], ['refresh_token_encrypted' => app('encrypter')->encryptString($rotated)]);
        });

        try {
            return $fn($session);
        } catch (MicrosoftException $e) {
            if ($e->errorCode === 'reauthorize') {
                $this->connections->update($tenantId, (string) $row['id'], ['status' => 'reauthorize', 'status_message' => 'Microsoft access was revoked or expired.']);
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
        $label = match ($service) {
            'sharepoint' => 'SharePoint · '.($row['scope_json']['drive_name'] ?? 'library'),
            'onedrive' => 'OneDrive · '.($row['account_email'] ?? 'drive'),
            'teams' => 'Teams · '.($row['account_email'] ?? 'channels'),
            default => 'Outlook · '.($row['account_email'] ?? 'mailbox'),
        };
        $now = gmdate('Y-m-d H:i:s');
        $payload = [
            'display_name' => mb_substr($label, 0, 255),
            'source_type' => 'dataset',
            'config' => json_encode([
                'dataset' => $dataset, 'connection_id' => $id,
                'measure_optional' => true, 'sync_mode' => 'upsert', 'domain' => 'generic',
            ]),
            'field_map' => json_encode($fieldMap), 'is_active' => 1, 'updated_date' => $now,
        ];

        $exists = DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)->where('source_key', $sourceKey)->exists();

        if ($exists) {
            DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)->where('source_key', $sourceKey)->update($payload);
        } else {
            DB::table('hpbrain_data_sources')->insert($payload + [
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(), 'tenant_id' => $tenantId, 'source_key' => $sourceKey,
                'created_by' => substr($actor, 0, 255), 'created_date' => $now,
            ]);
        }
    }
}
