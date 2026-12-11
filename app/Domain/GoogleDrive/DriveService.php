<?php

declare(strict_types=1);

namespace App\Domain\GoogleDrive;

use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\GoogleDriveSource;
use App\Repositories\DriveConnectionRepository;
use App\Repositories\DriveSettingsRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Google Drive connector orchestration. Tenant ids always come from the
 * verified token (controller) or from the signed OAuth state (callback) —
 * never from a request parameter.
 */
final class DriveService
{
    public function __construct(
        private readonly GoogleDriveClient $drive,
        private readonly DriveConnectionRepository $connections,
        private readonly DriveSettingsRepository $settings,
        private readonly IngestionService $ingestion,
    ) {
    }

    /** The Google client for one organization: its own saved credentials, else the server-wide ones. */
    private function drive(string $tenantId): GoogleDriveClient
    {
        $saved = $this->settings->find($tenantId);

        if ($saved === null) {
            return $this->drive;
        }

        try {
            return $this->drive->withCredentials($saved['client_id'], app('encrypter')->decryptString($saved['client_secret_encrypted']));
        } catch (\Throwable) {
            // Unreadable (application key changed): behave as "not configured" so the admin re-enters it.
            return $this->drive->withCredentials('', '');
        }
    }

    /** @return 'app'|'server'|null where this organization's Google client comes from */
    private function credentialSource(string $tenantId): ?string
    {
        if ($this->settings->find($tenantId) !== null) {
            return 'app';
        }

        return $this->drive->configured() ? 'server' : null;
    }

    /** Save the organization's Google OAuth client. A different client invalidates any existing sign-in. */
    public function saveCredentials(string $tenantId, string $clientId, string $clientSecret, string $actor): void
    {
        if (! $this->settings->available()) {
            throw new DriveException('migration_pending', 'Google Drive needs a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }

        $changed = ($this->settings->find($tenantId)['client_id'] ?? null) !== $clientId;
        $this->settings->save($tenantId, $clientId, app('encrypter')->encryptString($clientSecret), $actor);
        $row = $this->ready() ? $this->connections->forTenant($tenantId) : null;

        if ($row && $changed) {
            $this->connections->update($tenantId, (string) $row['id'], ['status' => 'reauthorize', 'status_message' => 'The Google app credentials changed. Sign in again.']);
        }
    }

    public function clearCredentials(string $tenantId): void
    {
        $this->settings->clear($tenantId);
        $row = $this->ready() ? $this->connections->forTenant($tenantId) : null;

        if ($row) {
            $this->connections->update($tenantId, (string) $row['id'], ['status' => 'reauthorize', 'status_message' => 'The Google app credentials were removed. Sign in again.']);
        }
    }

    /** The connector's table exists only after its migration has been run. */
    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_drive_connections');
    }

    /** @return array{configured: bool, ready: bool, redirect_uri: string, connection: array<string, mixed>|null} */
    public function status(string $tenantId): array
    {
        $ready = $this->ready();
        $row = $ready ? $this->connections->forTenant($tenantId) : null;

        return [
            'ready' => $ready,
            'configured' => $this->drive($tenantId)->configured(),
            'credentials' => [
                'source' => $this->credentialSource($tenantId),
                'client_id' => $this->settings->find($tenantId)['client_id'] ?? null,   // the secret is never returned
                'can_save' => $this->settings->available(),
            ],
            'redirect_uri' => GoogleDriveClient::redirectUri(),
            'connection' => $row ? $this->view($row) : null,
        ];
    }

    /** Signed, expiring state binds the Google round-trip to this tenant and user. */
    public function begin(string $tenantId, string $actor): string
    {
        $this->requireReady();
        $state = app('encrypter')->encryptString(json_encode([
            't' => $tenantId, 'u' => $actor, 'n' => bin2hex(random_bytes(8)),
            'exp' => time() + (int) config('brain.google_drive.state_ttl_seconds', 600),
        ]) ?: '{}');

        return $this->drive($tenantId)->authUrl($state);
    }

    /** @return array{tenant: string, user: string} */
    public function verifyState(string $state): array
    {
        try {
            $d = json_decode(app('encrypter')->decryptString($state), true);
        } catch (DecryptException) {
            throw new DriveException('bad_state', 'The sign-in link is not valid. Start again from Enterprise Connect.', 400);
        }

        if (! is_array($d) || ! isset($d['t'], $d['u'], $d['exp']) || (int) $d['exp'] < time()) {
            throw new DriveException('bad_state', 'The sign-in link expired. Start again from Enterprise Connect.', 400);
        }

        return ['tenant' => (string) $d['t'], 'user' => (string) $d['u']];
    }

    /** @return array<string, mixed> */
    public function complete(string $code, string $state): array
    {
        $who = $this->verifyState($state);
        $client = $this->drive($who['tenant']);
        $tokens = $client->exchangeCode($code);
        $email = $client->accountEmail($tokens['access_token']);
        $sealed = app('encrypter')->encryptString($tokens['refresh_token']);
        $existing = $this->connections->forTenant($who['tenant']);

        if ($existing) {
            $row = $this->connections->update($who['tenant'], (string) $existing['id'], [
                'secret_encrypted' => $sealed, 'account_email' => $email, 'status' => 'connected', 'status_message' => null,
            ]);
        } else {
            $row = $this->connections->create($who['tenant'], ['secret_encrypted' => $sealed, 'account_email' => $email, 'created_by' => $who['user']]);
        }

        return $this->view((array) $row);
    }

    /** @return array<int, array{id: string, name: string}> */
    public function folders(string $tenantId, string $parent): array
    {
        $row = $this->requireConnection($tenantId);

        return $this->guarded($tenantId, $row, fn (string $token) => $this->drive($tenantId)->folders($token, $parent));
    }

    /** @return array<string, mixed> */
    public function chooseFolder(string $tenantId, string $folderId): array
    {
        $row = $this->requireConnection($tenantId);
        $folder = $this->guarded($tenantId, $row, fn (string $token) => $this->drive($tenantId)->folder($token, $folderId));
        $updated = $this->connections->update($tenantId, (string) $row['id'], [
            'folder_id' => $folder['id'], 'folder_name' => mb_substr($folder['name'], 0, 255),
            // A different folder is a different data set: start from scratch.
            'sync_state' => null, 'last_sync_status' => null, 'last_sync_message' => null,
        ]);

        return $this->view((array) $updated);
    }

    public function disconnect(string $tenantId): void
    {
        $row = $this->connections->forTenant($tenantId);

        if (! $row) {
            return;
        }

        try {
            $this->drive($tenantId)->revoke(app('encrypter')->decryptString((string) $row['secret_encrypted']));
        } catch (\Throwable) {
            // Unreadable secret: nothing to revoke. It is wiped below regardless.
        }

        $this->connections->update($tenantId, (string) $row['id'], ['is_active' => 0, 'secret_encrypted' => null, 'status' => 'disconnected']);
    }

    /** True when another sync for this tenant started in the last 30 minutes and has not finished. */
    public function isRunning(array $row): bool
    {
        return ($row['last_sync_status'] ?? null) === 'running'
            && isset($row['updated_date']) && strtotime((string) $row['updated_date'].' UTC') > time() - 1800;
    }

    /** Marks the run as started; throws if one is already active. @return array<string, mixed> */
    public function markQueued(string $tenantId): array
    {
        $row = $this->requireConnection($tenantId);

        if (empty($row['folder_id'])) {
            throw new DriveException('no_folder', 'Choose a folder first.');
        }

        if ($this->isRunning($row)) {
            throw new DriveException('sync_active', 'A sync is already running for Google Drive.', 409);
        }

        return $this->view((array) $this->connections->update($tenantId, (string) $row['id'], ['last_sync_status' => 'running', 'last_sync_message' => null]));
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int, retryable: bool} */
    public function run(string $tenantId, string $actor): array
    {
        $row = $this->requireConnection($tenantId);
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'retryable' => false];

        try {
            $result = $this->guarded($tenantId, $row, function (string $token) use ($tenantId, $row, $actor): array {
                $id = (string) $row['id'];
                $state = is_array($row['sync_state'] ?? null) ? $row['sync_state'] : [];
                $source = new GoogleDriveSource($tenantId, $id, $token, (string) $row['folder_id'], (string) $row['folder_name'], (string) ($row['account_email'] ?? ''), $this->drive($tenantId));
                $fieldMap = ['external_ref' => '_src_key', 'subject_ref' => 'name', 'evidence_timestamp' => 'modified_time', 'category' => 'mime_type'];
                $this->registerSource($tenantId, $row, $fieldMap, $actor);

                $batch = $source->fetch($state['checkpoint'] ?? null);
                $preview = $this->ingestion->preview($batch, $actor, $fieldMap);
                $res = $this->ingestion->commit((string) $preview['job']['id'], $batch, $fieldMap, $actor);

                return ['read' => $batch->count(), 'res' => $res, 'checkpoint' => $source->resultCheckpoint(), 'state' => $state];
            });

            $res = $result['res'];
            $out = ['read' => $result['read'], 'imported' => (int) $res['success'], 'updated' => (int) ($res['updated'] ?? 0), 'skipped' => (int) $res['skipped'], 'errors' => (int) $res['errors'], 'retryable' => false];
            $clean = $out['errors'] === 0;
            $total = DB::table('hpbrain_operational_records')->where('tenant_id', $tenantId)->where('dataset', GoogleDriveSource::datasetName((string) $row['id']))->count();

            $this->connections->update($tenantId, (string) $row['id'], [
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_status' => $clean ? 'success' : ($out['imported'] + $out['updated'] > 0 ? 'partial' : 'failed'),
                'last_sync_message' => $clean ? null : 'Some files could not be written. See the import log.',
                'record_count' => $total,
                // Only a clean write advances the checkpoint.
                'sync_state' => $clean ? ['checkpoint' => $result['checkpoint'] ?? ($result['state']['checkpoint'] ?? null)] : $result['state'],
            ]);
        } catch (DriveException $e) {
            $out['errors'] = 1;
            $out['retryable'] = in_array($e->errorCode, ['google_unavailable', 'rate_limited'], true);
            $this->connections->update($tenantId, (string) $row['id'], [
                'last_sync_status' => 'failed', 'last_sync_message' => $e->getMessage(), 'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'status' => $e->errorCode === 'reauthorize' ? 'reauthorize' : $row['status'],
            ]);
        } catch (\Throwable $e) {
            Log::error('google_drive.sync_error', ['exception' => $e::class]);
            $out['errors'] = 1;
            $this->connections->update($tenantId, (string) $row['id'], [
                'last_sync_status' => 'failed', 'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
            ]);
        }

        return $out;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public function view(array $row): array
    {
        return [
            'id' => $row['id'], 'account_email' => $row['account_email'] ?? null,
            'folder_id' => $row['folder_id'] ?? null, 'folder_name' => $row['folder_name'] ?? null,
            'status' => $row['status'] ?? 'connected', 'status_message' => $row['status_message'] ?? null,
            'last_sync_at' => $row['last_sync_at'] ?? null, 'last_sync_status' => $row['last_sync_status'] ?? null,
            'last_sync_message' => $row['last_sync_message'] ?? null, 'record_count' => (int) ($row['record_count'] ?? 0),
            'created_date' => $row['created_date'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function requireReady(): void
    {
        if (! $this->ready()) {
            throw new DriveException('migration_pending', 'Google Drive needs a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }
    }

    private function requireConnection(string $tenantId): array
    {
        $this->requireReady();

        return $this->connections->forTenant($tenantId)
            ?? throw new DriveException('not_connected', 'Google Drive is not connected.', 404);
    }

    /**
     * Opens the sealed refresh token, mints an access token and runs $fn with it.
     * A revoked token marks the connection so the UI can ask the user to reconnect.
     *
     * @template T
     * @param  array<string, mixed>  $row
     * @param  callable(string): T  $fn
     * @return T
     */
    private function guarded(string $tenantId, array $row, callable $fn): mixed
    {
        try {
            $refresh = app('encrypter')->decryptString((string) ($row['secret_encrypted'] ?? ''));
        } catch (\Throwable) {
            throw new DriveException('reauthorize', 'Stored Google access could not be read. Reconnect Google Drive.', 401);
        }

        try {
            return $fn($this->drive($tenantId)->accessToken($refresh));
        } catch (DriveException $e) {
            if ($e->errorCode === 'reauthorize') {
                $this->connections->update($tenantId, (string) $row['id'], ['status' => 'reauthorize', 'status_message' => 'Google access was revoked or expired.']);
            }

            throw $e;
        }
    }

    /** @param array<string, mixed> $row @param array<string, string> $fieldMap */
    private function registerSource(string $tenantId, array $row, array $fieldMap, string $actor): void
    {
        $sourceKey = GoogleDriveSource::sourceKey((string) $row['id']);
        $now = gmdate('Y-m-d H:i:s');
        $payload = [
            'display_name' => mb_substr('Google Drive · '.($row['folder_name'] ?? 'folder'), 0, 255),
            'source_type' => 'dataset',
            'config' => json_encode([
                'dataset' => GoogleDriveSource::datasetName((string) $row['id']), 'connection_id' => $row['id'],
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
