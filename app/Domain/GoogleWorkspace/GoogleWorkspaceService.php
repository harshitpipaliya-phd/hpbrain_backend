<?php

declare(strict_types=1);

namespace App\Domain\GoogleWorkspace;

use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\CalendarSource;
use App\Domain\Ingestion\Sources\GmailSource;
use App\Repositories\DriveSettingsRepository;
use App\Repositories\GoogleWorkspaceConnectionRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Gmail + Google Calendar connector orchestration. Tenant ids always come from the verified token
 * (controller) or from the encrypted OAuth state (callback) — never from a request parameter.
 * One connection per (tenant, service).
 *
 * The Google OAuth client is the organization's EXISTING one (hpbrain_drive_settings, entered once
 * in the Google Drive / app-keys form), else the server-wide Drive client. Secrets at rest, sealed
 * with the application key: each connection's refresh token and sync cursor. Access tokens are never stored.
 */
final class GoogleWorkspaceService
{
    public function __construct(
        private readonly GoogleWorkspaceClient $google,
        private readonly GoogleWorkspaceConnectionRepository $connections,
        private readonly DriveSettingsRepository $settings,
        private readonly IngestionService $ingestion,
    ) {
    }

    /** The Google client for one organization: its saved Google app keys, else the server-wide ones. */
    private function client(string $tenantId): GoogleWorkspaceClient
    {
        $saved = $this->settings->find($tenantId);

        if ($saved === null) {
            return $this->google;
        }

        try {
            return $this->google->withCredentials($saved['client_id'], app('encrypter')->decryptString($saved['client_secret_encrypted']));
        } catch (\Throwable) {
            return $this->google->withCredentials('', '');   // unreadable (application key changed): act as "not configured"
        }
    }

    /** @return 'app'|'server'|null */
    private function credentialSource(string $tenantId): ?string
    {
        if ($this->settings->find($tenantId) !== null) {
            return 'app';
        }

        return $this->google->configured() ? 'server' : null;
    }

    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_gws_connections');
    }

    /** @return array<string, mixed> */
    public function status(string $tenantId): array
    {
        $ready = $this->ready();
        $rows = [];

        foreach ($ready ? $this->connections->forTenant($tenantId) : [] as $row) {
            $rows[(string) $row['service']] = $this->view($row);
        }

        return [
            'ready' => $ready,
            'configured' => $this->client($tenantId)->configured(),
            'credentials' => [
                'source' => $this->credentialSource($tenantId),
                'client_id' => $this->settings->find($tenantId)['client_id'] ?? null,   // the secret is never returned
            ],
            'redirect_uri' => GoogleWorkspaceClient::redirectUri(),
            'services' => ['gmail' => $rows['gmail'] ?? null, 'calendar' => $rows['calendar'] ?? null],
        ];
    }

    /** Encrypted, expiring state binds the Google round-trip to this tenant, user AND service. */
    public function begin(string $tenantId, string $actor, string $service): string
    {
        GoogleWorkspaceClient::assertService($service);
        $this->requireReady();
        $state = app('encrypter')->encryptString(json_encode([
            't' => $tenantId, 'u' => $actor, 's' => $service, 'n' => bin2hex(random_bytes(8)),
            'exp' => time() + (int) config('brain.google_workspace.state_ttl_seconds', 600),
        ]) ?: '{}');

        return $this->client($tenantId)->authUrl($service, $state);
    }

    /** @return array{tenant: string, user: string, service: string} */
    public function verifyState(string $state): array
    {
        try {
            $d = json_decode(app('encrypter')->decryptString($state), true);
        } catch (DecryptException) {
            throw new GoogleWorkspaceException('bad_state', 'The sign-in link is not valid. Start again from Enterprise Connect.', 400);
        }

        if (! is_array($d) || ! isset($d['t'], $d['u'], $d['s'], $d['exp']) || (int) $d['exp'] < time()
            || ! in_array($d['s'], GoogleWorkspaceClient::SERVICES, true)) {
            throw new GoogleWorkspaceException('bad_state', 'The sign-in link expired. Start again from Enterprise Connect.', 400);
        }

        return ['tenant' => (string) $d['t'], 'user' => (string) $d['u'], 'service' => (string) $d['s']];
    }

    /** The service named inside an authentic state, even an expired one — only so the callback can say which card to refresh. Grants nothing. */
    public function stateService(string $state): ?string
    {
        try {
            $d = json_decode(app('encrypter')->decryptString($state), true);
        } catch (\Throwable) {
            return null;
        }

        return is_array($d) && in_array($d['s'] ?? null, GoogleWorkspaceClient::SERVICES, true) ? (string) $d['s'] : null;
    }

    /** @return array<string, mixed> the connection view */
    public function complete(string $code, string $state): array
    {
        $who = $this->verifyState($state);
        $this->requireReady();
        $client = $this->client($who['tenant']);
        $tokens = $client->exchangeCode($code);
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
                $fields += ['scope_json' => null, 'sync_state_encrypted' => null, 'last_sync_status' => null, 'last_sync_message' => null];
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

    // ---- browsing and scope --------------------------------------------------

    /** @return array<int, array<string, mixed>> labels worth choosing (drafts, spam and trash are never offered) */
    public function labels(string $tenantId): array
    {
        $row = $this->requireConnection($tenantId, 'gmail');

        return $this->guarded($tenantId, $row, fn (GoogleWorkspaceClient $g) => self::offerableLabels($g->labels()));
    }

    /** @param array<int, array{id: string, name: string, type: string}> $all @return array<int, array{id: string, name: string, type: string}> */
    private static function offerableLabels(array $all): array
    {
        $out = array_values(array_filter($all, fn (array $l) => ! in_array($l['id'], ['DRAFT', 'SPAM', 'TRASH', 'CHAT'], true)));
        usort($out, fn (array $a, array $b) => [$a['type'] === 'system' ? 0 : 1, strtolower($a['name'])] <=> [$b['type'] === 'system' ? 0 : 1, strtolower($b['name'])]);

        return $out;
    }

    /** @param array<string, mixed> $d {label_ids, days_back} @return array<string, mixed> */
    public function chooseGmailScope(string $tenantId, array $d): array
    {
        $row = $this->requireConnection($tenantId, 'gmail');
        $ids = array_values(array_unique(array_map(fn ($i) => GoogleWorkspaceClient::safeId((string) $i, 'label id'), (array) $d['label_ids'])));
        $names = $this->guarded($tenantId, $row, function (GoogleWorkspaceClient $g) use ($ids): array {
            $known = [];

            foreach (self::offerableLabels($g->labels()) as $l) {
                $known[$l['id']] = $l['name'];
            }

            $out = [];

            foreach ($ids as $id) {
                if (! isset($known[$id])) {
                    throw new GoogleWorkspaceException('bad_scope', 'One of the chosen labels was not found in this mailbox.');
                }

                $out[$id] = self::label($known[$id]);
            }

            return $out;
        });

        return $this->saveScope($tenantId, $row, ['label_ids' => $ids, 'label_names' => $names, 'days_back' => (int) $d['days_back']]);
    }

    /** @return array<int, array<string, mixed>> */
    public function calendars(string $tenantId): array
    {
        $row = $this->requireConnection($tenantId, 'calendar');

        return $this->guarded($tenantId, $row, fn (GoogleWorkspaceClient $g) => $g->calendars());
    }

    /** @param array<string, mixed> $d {calendar_ids, days_back} @return array<string, mixed> */
    public function chooseCalendarScope(string $tenantId, array $d): array
    {
        $row = $this->requireConnection($tenantId, 'calendar');
        $ids = array_values(array_unique(array_map(fn ($i) => GoogleWorkspaceClient::safeId((string) $i, 'calendar id'), (array) $d['calendar_ids'])));
        $names = $this->guarded($tenantId, $row, function (GoogleWorkspaceClient $g) use ($ids): array {
            $known = [];

            foreach ($g->calendars() as $c) {
                $known[$c['id']] = $c['name'];
            }

            $out = [];

            foreach ($ids as $id) {
                if (! isset($known[$id])) {
                    throw new GoogleWorkspaceException('bad_scope', 'One of the chosen calendars was not found for this account.');
                }

                $out[$id] = self::label($known[$id]);
            }

            return $out;
        });

        return $this->saveScope($tenantId, $row, ['calendar_ids' => $ids, 'calendar_names' => $names, 'days_back' => (int) $d['days_back']]);
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $scope @return array<string, mixed> */
    private function saveScope(string $tenantId, array $row, array $scope): array
    {
        $updated = $this->connections->update($tenantId, (string) $row['id'], [
            'scope_json' => $scope,
            // A different scope is a different data set: start from scratch.
            'sync_state_encrypted' => null, 'last_sync_status' => null, 'last_sync_message' => null,
        ]);

        return $this->view((array) $updated);
    }

    private static function label(string $s): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s)), 0, 255);
    }

    // ---- disconnect ----------------------------------------------------------

    /**
     * Forget the link: the row, and with it the sealed refresh token and cursor, is deleted. Nothing is
     * sent to Google: revoking would end the app's whole grant for this Google user, which the Drive
     * connector (same app) may also be using. The user can remove access at myaccount.google.com.
     * Imported records stay.
     */
    public function disconnect(string $tenantId, string $service): void
    {
        GoogleWorkspaceClient::assertService($service);

        if (! $this->ready()) {
            return;
        }

        $row = $this->connections->forService($tenantId, $service);

        if ($row) {
            $this->connections->delete($tenantId, (string) $row['id']);
        }
    }

    // ---- sync ----------------------------------------------------------------

    /** @param array<string, mixed> $row */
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
            throw new GoogleWorkspaceException('no_scope', $service === 'gmail' ? 'Choose the Gmail labels first.' : 'Choose the calendars first.');
        }

        if (! $this->connections->claimSync($tenantId, (string) $row['id'])) {
            throw new GoogleWorkspaceException('sync_active', 'A sync is already running for this connection.', 409);
        }

        return $this->view((array) $this->connections->forService($tenantId, $service));
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int, retryable: bool} */
    public function run(string $tenantId, string $service, string $actor): array
    {
        $row = $this->requireConnection($tenantId, $service);
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'retryable' => false];
        $dataset = $service === 'gmail' ? GmailSource::datasetName((string) $row['id']) : CalendarSource::datasetName((string) $row['id']);

        try {
            $result = $this->guarded($tenantId, $row, function (GoogleWorkspaceClient $g) use ($tenantId, $row, $actor, $service): array {
                $id = (string) $row['id'];
                $scope = is_array($row['scope_json'] ?? null) ? $row['scope_json'] : [];
                $account = (string) ($row['account_email'] ?? '');
                $source = $service === 'gmail'
                    ? new GmailSource($tenantId, $id, $g, $scope, $account)
                    : new CalendarSource($tenantId, $id, $g, $scope, $account);
                $fieldMap = ['external_ref' => '_src_key', 'subject_ref' => 'subject', 'evidence_timestamp' => 'occurred_at', 'category' => 'kind'];
                $this->registerSource($tenantId, $row, $service, $fieldMap, $actor);

                $batch = $source->fetch($this->openState($row));
                $preview = $this->ingestion->preview($batch, $actor, $fieldMap);
                $res = $this->ingestion->commit((string) $preview['job']['id'], $batch, $fieldMap, $actor);

                return ['read' => $batch->count(), 'res' => $res, 'source' => $source];
            });

            /** @var GmailSource|CalendarSource $source */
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

            // Only a clean, complete read advances the saved cursor; one Google rejected is dropped.
            if ($clean) {
                $next = $source->resultCheckpoint();

                if ($next !== null) {
                    $fields['sync_state_encrypted'] = app('encrypter')->encryptString($next);
                } elseif ($source->stateWasReset()) {
                    $fields['sync_state_encrypted'] = null;
                }
            }

            $this->connections->update($tenantId, (string) $row['id'], $fields);
        } catch (GoogleWorkspaceException $e) {
            $out['errors'] = 1;
            $out['retryable'] = in_array($e->errorCode, ['google_unavailable', 'rate_limited'], true);
            $fields = ['last_sync_status' => 'failed', 'last_sync_message' => $e->getMessage(), 'last_sync_at' => gmdate('Y-m-d H:i:s')];

            if ($e->errorCode === 'reauthorize') {
                $fields += ['status' => 'reauthorize', 'status_message' => $e->getMessage()];
            } elseif (! $out['retryable']) {
                $fields += ['status' => 'error', 'status_message' => $e->getMessage()];
            }

            $this->connections->update($tenantId, (string) $row['id'], $fields);
        } catch (\Throwable $e) {
            Log::error('google_workspace.sync_error', ['service' => $service, 'exception' => $e::class]);
            $out['errors'] = 1;
            $this->connections->update($tenantId, (string) $row['id'], [
                'last_sync_status' => 'failed', 'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
            ]);
        }

        return $out;
    }

    /** @param array<int, string> $keys how many of these natural keys are already stored (removals Google reported) */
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
        $sealed = (string) ($row['sync_state_encrypted'] ?? '');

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
            throw new GoogleWorkspaceException('migration_pending', 'Gmail and Google Calendar need a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }
    }

    /** @return array<string, mixed> */
    private function requireConnection(string $tenantId, string $service): array
    {
        GoogleWorkspaceClient::assertService($service);
        $this->requireReady();

        return $this->connections->forService($tenantId, $service)
            ?? throw new GoogleWorkspaceException('not_connected', ($service === 'gmail' ? 'Gmail' : 'Google Calendar').' is not connected.', 404);
    }

    /**
     * Opens the sealed refresh token and runs $fn with a client that mints and refreshes access tokens.
     * A revoked grant marks the connection so the UI can ask the user to reconnect.
     *
     * @template T
     * @param  array<string, mixed>  $row
     * @param  callable(GoogleWorkspaceClient): T  $fn
     * @return T
     */
    private function guarded(string $tenantId, array $row, callable $fn): mixed
    {
        try {
            $refresh = app('encrypter')->decryptString((string) ($row['refresh_token_encrypted'] ?? ''));
        } catch (\Throwable) {
            $this->connections->update($tenantId, (string) $row['id'], ['status' => 'reauthorize', 'status_message' => 'Stored Google access could not be read. Reconnect.']);

            throw new GoogleWorkspaceException('reauthorize', 'Stored Google access could not be read. Reconnect the service.', 401);
        }

        $session = $this->client($tenantId)->withSession((string) $row['service'], $refresh, function (string $rotated) use ($tenantId, $row): void {
            $this->connections->update($tenantId, (string) $row['id'], ['refresh_token_encrypted' => app('encrypter')->encryptString($rotated)]);
        });

        try {
            return $fn($session);
        } catch (GoogleWorkspaceException $e) {
            if ($e->errorCode === 'reauthorize') {
                $this->connections->update($tenantId, (string) $row['id'], ['status' => 'reauthorize', 'status_message' => 'Google access was revoked or expired.']);
            }

            throw $e;
        }
    }

    /** @param array<string, mixed> $row @param array<string, string> $fieldMap */
    private function registerSource(string $tenantId, array $row, string $service, array $fieldMap, string $actor): void
    {
        $id = (string) $row['id'];
        $sourceKey = $service === 'gmail' ? GmailSource::sourceKey($id) : CalendarSource::sourceKey($id);
        $dataset = $service === 'gmail' ? GmailSource::datasetName($id) : CalendarSource::datasetName($id);
        $label = ($service === 'gmail' ? 'Gmail · ' : 'Google Calendar · ').($row['account_email'] ?? 'account');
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
