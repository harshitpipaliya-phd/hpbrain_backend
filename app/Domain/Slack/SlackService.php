<?php

declare(strict_types=1);

namespace App\Domain\Slack;

use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\SlackSource;
use App\Repositories\SlackConnectionRepository;
use App\Repositories\SlackSettingsRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Slack connector orchestration (public channels -> messages). Tenant ids always come from the verified
 * token (controller) or from the encrypted OAuth state (callback) — never from a request parameter.
 * ONE workspace connection per tenant.
 *
 * Secrets at rest, all sealed with the application key: the Slack app's client secret, the bot token
 * (with its refresh token and expiry when rotation is on), and the sync cursors.
 */
final class SlackService
{
    private const CHANNEL_ID = '/^C[A-Z0-9]{2,30}$/';

    public function __construct(
        private readonly SlackClient $slack,
        private readonly SlackConnectionRepository $connections,
        private readonly SlackSettingsRepository $settings,
        private readonly IngestionService $ingestion,
    ) {
    }

    /** The Slack client for one organization: its own saved Slack app (there is no server-wide fallback). */
    private function client(string $tenantId): SlackClient
    {
        $saved = $this->settings->find($tenantId);

        if ($saved === null) {
            return $this->slack->withCredentials('', '');
        }

        try {
            return $this->slack->withCredentials($saved['client_id'], app('encrypter')->decryptString($saved['client_secret_encrypted']));
        } catch (\Throwable) {
            return $this->slack->withCredentials('', '');   // unreadable (application key changed): the admin re-enters it
        }
    }

    /** Save the organization's Slack app. A different app invalidates the existing sign-in. */
    public function saveCredentials(string $tenantId, string $clientId, string $clientSecret, string $actor): void
    {
        if (! $this->settings->available()) {
            throw new SlackException('migration_pending', 'Slack needs a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }

        $previous = $this->settings->find($tenantId);
        $this->settings->save($tenantId, $clientId, app('encrypter')->encryptString($clientSecret), $actor);

        if (($previous['client_id'] ?? null) !== $clientId) {
            $this->markReauthorize($tenantId, 'The Slack app credentials changed. Add the app to Slack again.');
        }
    }

    public function clearCredentials(string $tenantId): void
    {
        $this->settings->clear($tenantId);
        $this->markReauthorize($tenantId, 'The Slack app credentials were removed. Add the app to Slack again.');
    }

    private function markReauthorize(string $tenantId, string $message): void
    {
        if (! $this->ready()) {
            return;
        }

        $row = $this->connections->forTenant($tenantId);

        if ($row) {
            $this->connections->update($tenantId, (string) $row['id'], ['status' => 'reauthorize', 'status_message' => $message]);
        }
    }

    /** The connector's tables exist only after its migration has been run. */
    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_slack_connections');
    }

    /** @return array<string, mixed> */
    public function status(string $tenantId): array
    {
        $ready = $this->ready();
        $row = $ready ? $this->connections->forTenant($tenantId) : null;
        $saved = $this->settings->find($tenantId);

        return [
            'ready' => $ready,
            'configured' => $this->client($tenantId)->configured(),
            'credentials' => [
                'source' => $saved !== null ? 'app' : null,
                'client_id' => $saved['client_id'] ?? null,   // the secret is never returned
                'can_save' => $this->settings->available(),
            ],
            'redirect_uri' => SlackClient::redirectUri(),
            'connection' => $row ? $this->view($row) : null,
        ];
    }

    /** Encrypted, expiring state binds the Slack round-trip to this tenant and user. */
    public function begin(string $tenantId, string $actor): string
    {
        $this->requireReady();
        $state = app('encrypter')->encryptString(json_encode([
            't' => $tenantId, 'u' => $actor, 's' => 'slack', 'n' => bin2hex(random_bytes(8)),
            'exp' => time() + (int) config('brain.slack.state_ttl_seconds', 600),
        ]) ?: '{}');

        return $this->client($tenantId)->authUrl($state);
    }

    /** @return array{tenant: string, user: string} */
    public function verifyState(string $state): array
    {
        try {
            $d = json_decode(app('encrypter')->decryptString($state), true);
        } catch (DecryptException) {
            throw new SlackException('bad_state', 'The sign-in link is not valid. Start again from Enterprise Connect.', 400);
        }

        if (! is_array($d) || ($d['s'] ?? null) !== 'slack' || ! isset($d['t'], $d['u'], $d['exp']) || (int) $d['exp'] < time()) {
            throw new SlackException('bad_state', 'The sign-in link expired. Start again from Enterprise Connect.', 400);
        }

        return ['tenant' => (string) $d['t'], 'user' => (string) $d['u']];
    }

    /** @return array<string, mixed> the connection view */
    public function complete(string $code, string $state): array
    {
        $who = $this->verifyState($state);
        $this->requireReady();
        $tokens = $this->client($who['tenant'])->exchangeCode($code);

        if ($tokens['team_id'] === '') {
            throw new SlackException('authorization_failed', 'Slack did not complete the sign-in. Please try adding the app again.');
        }

        $sealed = $this->seal($tokens['access_token'], $tokens['refresh_token'], $tokens['expires_in'] !== null ? time() + $tokens['expires_in'] : null);
        $name = mb_substr($tokens['team_name'], 0, 255);
        $existing = $this->connections->forTenant($who['tenant']);

        if ($existing) {
            $fields = ['token_encrypted' => $sealed, 'team_id' => $tokens['team_id'], 'team_name' => $name, 'account_name' => $name, 'status' => 'connected', 'status_message' => null];

            if ((string) ($existing['team_id'] ?? '') !== $tokens['team_id']) {
                // A different workspace is a different data set: never carry the old scope or cursor over.
                $fields += ['scope_json' => null, 'sync_state_encrypted' => null, 'last_sync_status' => null, 'last_sync_message' => null];
            }

            $row = $this->connections->update($who['tenant'], (string) $existing['id'], $fields);
        } else {
            $row = $this->connections->create($who['tenant'], [
                'team_id' => $tokens['team_id'], 'team_name' => $name, 'account_name' => $name, 'token_encrypted' => $sealed, 'created_by' => $who['user'],
            ]);
        }

        return $this->view((array) $row);
    }

    // ---- Channels and scope --------------------------------------------------

    /** @return array<int, array{id: string, name: string, num_members: int, is_member: bool}> */
    public function channels(string $tenantId): array
    {
        $row = $this->requireConnection($tenantId);

        return $this->guarded($tenantId, $row, fn (SlackClient $c) => $c->channels());
    }

    /**
     * @param  array<string, mixed>  $d {channel_ids, days_back}
     * @return array<string, mixed>
     */
    public function chooseScope(string $tenantId, array $d): array
    {
        $row = $this->requireConnection($tenantId);
        $ids = array_values(array_unique(array_map('strval', (array) $d['channel_ids'])));

        foreach ($ids as $id) {
            if (preg_match(self::CHANNEL_ID, $id) !== 1) {
                throw new SlackException('bad_id', 'That Slack channel id is not valid.');
            }
        }

        $names = $this->guarded($tenantId, $row, function (SlackClient $c) use ($ids): array {
            $out = [];

            foreach ($ids as $id) {
                $ch = $c->channel($id);

                if ($ch['is_private']) {
                    throw new SlackException('not_public', 'Only public channels can be imported.');
                }

                $out[$id] = self::label($ch['name']);
            }

            return $out;
        });

        $updated = $this->connections->update($tenantId, (string) $row['id'], [
            'scope_json' => ['channel_ids' => $ids, 'channel_names' => $names, 'days_back' => (int) $d['days_back']],
            // A different scope is a different data set: start from scratch.
            'sync_state_encrypted' => null, 'last_sync_status' => null, 'last_sync_message' => null,
        ]);

        return $this->view((array) $updated);
    }

    private static function label(string $s): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s)), 0, 255);
    }

    // ---- Disconnect ----------------------------------------------------------

    /**
     * Forget the link: best-effort auth.revoke (a failure never blocks the delete), then the row — and
     * with it the sealed token and cursors — is deleted. Imported records stay.
     */
    public function disconnect(string $tenantId): void
    {
        if (! $this->ready()) {
            return;
        }

        $row = $this->connections->forTenant($tenantId);

        if (! $row) {
            return;
        }

        try {
            $t = $this->open((string) ($row['token_encrypted'] ?? ''));
            $this->client($tenantId)->withSession($t['a'], null, null)->revoke();
        } catch (\Throwable) {
            // best effort only
        }

        $this->connections->delete($tenantId, (string) $row['id']);
    }

    // ---- Sync ----------------------------------------------------------------

    /** True when a sync for this connection started in the last 30 minutes and has not finished. */
    public function isRunning(array $row): bool
    {
        return ($row['last_sync_status'] ?? null) === 'running'
            && isset($row['updated_date']) && strtotime((string) $row['updated_date'].' UTC') > time() - 1800;
    }

    /** Marks the run as started (atomically); throws if one is already active. @return array<string, mixed> */
    public function markQueued(string $tenantId): array
    {
        $row = $this->requireConnection($tenantId);

        if (! is_array($row['scope_json'] ?? null) || $row['scope_json'] === []) {
            throw new SlackException('no_scope', 'Choose the channels first.');
        }

        if (! $this->connections->claimSync($tenantId, (string) $row['id'])) {
            throw new SlackException('sync_active', 'A sync is already running for this connection.', 409);
        }

        return $this->view((array) $this->connections->forTenant($tenantId));
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int, retryable: bool} */
    public function run(string $tenantId, string $actor): array
    {
        $row = $this->requireConnection($tenantId);
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'retryable' => false];
        $dataset = SlackSource::datasetName((string) $row['id']);

        try {
            $result = $this->guarded($tenantId, $row, function (SlackClient $c) use ($tenantId, $row, $actor): array {
                $id = (string) $row['id'];
                $scope = is_array($row['scope_json'] ?? null) ? $row['scope_json'] : [];
                $source = new SlackSource($tenantId, $id, $c, $scope, (string) ($row['account_name'] ?? ''), (string) ($row['team_id'] ?? ''));
                $fieldMap = ['external_ref' => '_src_key', 'subject_ref' => 'channel_name', 'evidence_timestamp' => 'occurred_at', 'category' => 'kind'];
                $this->registerSource($tenantId, $row, $fieldMap, $actor);

                $batch = $source->fetch($this->openState($row));
                $preview = $this->ingestion->preview($batch, $actor, $fieldMap);
                $res = $this->ingestion->commit((string) $preview['job']['id'], $batch, $fieldMap, $actor);

                return ['read' => $batch->count(), 'res' => $res, 'source' => $source];
            });

            /** @var SlackSource $source */
            $source = $result['source'];
            $res = $result['res'];
            $out = ['read' => $result['read'], 'imported' => (int) $res['success'], 'updated' => (int) ($res['updated'] ?? 0), 'skipped' => (int) $res['skipped'], 'errors' => (int) $res['errors'], 'retryable' => false];
            $clean = $out['errors'] === 0;
            $total = DB::table('hpbrain_operational_records')->where('tenant_id', $tenantId)->where('dataset', $dataset)->count();
            $notes = $source->notes();
            $notes[] = 'Messages deleted in Slack are not removed from Brain.';

            if (! $clean) {
                $notes[] = 'Some messages could not be written. See the import log.';
            }

            $fields = [
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_status' => $clean ? 'success' : ($out['imported'] + $out['updated'] > 0 ? 'partial' : 'failed'),
                'last_sync_message' => mb_substr(implode(' ', $notes), 0, 500),
                'record_count' => $total,
                'status' => 'connected', 'status_message' => null,
            ];

            // Only a clean, complete read advances the saved cursor.
            if ($clean) {
                $next = $source->resultCheckpoint();

                if ($next !== null) {
                    $fields['sync_state_encrypted'] = app('encrypter')->encryptString($next);
                } elseif ($source->stateWasReset()) {
                    $fields['sync_state_encrypted'] = null;
                }
            }

            $this->connections->update($tenantId, (string) $row['id'], $fields);
        } catch (SlackException $e) {
            $out['errors'] = 1;
            $out['retryable'] = in_array($e->errorCode, ['slack_unavailable', 'rate_limited'], true);
            $fields = ['last_sync_status' => 'failed', 'last_sync_message' => $e->getMessage(), 'last_sync_at' => gmdate('Y-m-d H:i:s')];

            if ($e->errorCode === 'reauthorize') {
                $fields += ['status' => 'reauthorize', 'status_message' => $e->getMessage()];
            } elseif (! $out['retryable']) {
                $fields += ['status' => 'error', 'status_message' => $e->getMessage()];
            }

            $this->connections->update($tenantId, (string) $row['id'], $fields);
        } catch (\Throwable $e) {
            Log::error('slack.sync_error', ['exception' => $e::class]);
            $out['errors'] = 1;
            $this->connections->update($tenantId, (string) $row['id'], [
                'last_sync_status' => 'failed', 'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
            ]);
        }

        return $out;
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
            'id' => $row['id'], 'service' => 'slack',
            'account_email' => null, 'account_name' => $row['account_name'] ?? ($row['team_name'] ?? null),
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
            throw new SlackException('migration_pending', 'Slack needs a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }
    }

    /** @return array<string, mixed> */
    private function requireConnection(string $tenantId): array
    {
        $this->requireReady();

        return $this->connections->forTenant($tenantId) ?? throw new SlackException('not_connected', 'Slack is not connected.', 404);
    }

    // ---- token handling ------------------------------------------------------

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

        return ['a' => $d['a'], 'r' => is_string($d['r'] ?? null) ? $d['r'] : null, 'e' => isset($d['e']) ? (int) $d['e'] : null];
    }

    /**
     * Opens the sealed token and runs $fn with a Slack client bound to it (refreshing and re-sealing it when
     * rotation is on). A revoked grant marks the connection so the UI can ask the user to reconnect.
     *
     * @template T
     * @param  array<string, mixed>  $row
     * @param  callable(SlackClient): T  $fn
     * @return T
     */
    private function guarded(string $tenantId, array $row, callable $fn): mixed
    {
        try {
            $t = $this->open((string) ($row['token_encrypted'] ?? ''));
        } catch (\Throwable) {
            $this->connections->update($tenantId, (string) $row['id'], ['status' => 'reauthorize', 'status_message' => 'Stored Slack access could not be read. Reconnect.']);

            throw new SlackException('reauthorize', 'Stored Slack access could not be read. Reconnect Slack.', 401);
        }

        $session = $this->client($tenantId)->withSession($t['a'], $t['r'], $t['e'], function (string $access, ?string $refresh, ?int $exp) use ($tenantId, $row): void {
            $this->connections->update($tenantId, (string) $row['id'], ['token_encrypted' => $this->seal($access, $refresh, $exp)]);
        });

        try {
            return $fn($session);
        } catch (SlackException $e) {
            if ($e->errorCode === 'reauthorize') {
                $this->connections->update($tenantId, (string) $row['id'], ['status' => 'reauthorize', 'status_message' => 'Slack access was revoked or expired.']);
            }

            throw $e;
        }
    }

    /** @param array<string, mixed> $row @param array<string, string> $fieldMap */
    private function registerSource(string $tenantId, array $row, array $fieldMap, string $actor): void
    {
        $id = (string) $row['id'];
        $sourceKey = SlackSource::sourceKey($id);
        $now = gmdate('Y-m-d H:i:s');
        $payload = [
            'display_name' => mb_substr('Slack · '.($row['account_name'] ?? 'workspace'), 0, 255),
            'source_type' => 'dataset',
            'config' => json_encode([
                'dataset' => SlackSource::datasetName($id), 'connection_id' => $id,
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
