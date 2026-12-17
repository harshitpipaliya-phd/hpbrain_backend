<?php

declare(strict_types=1);

namespace App\Domain\CatalogLineageGithub;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\CatalogLineageGithubSource;
use App\Repositories\ClgConnectionRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Orchestrates Group 7 connectors: Atlan, OpenMetadata, dbt Cloud, OpenLineage, and GitHub.
 *
 * Tenant always comes from the verified JWT (or the connection row for the HMAC-signed OpenLineage
 * webhook). Secrets are encrypted at rest with the application key and never returned.
 */
final class CatalogLineageGithubService
{
    public function __construct(
        private readonly ClgConnectionRepository $connections,
        private readonly IngestionService $ingestion,
    ) {
    }

    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_clg_connections');
    }

    public function assertReady(): void
    {
        if (! $this->ready()) {
            throw new ConnectorException('migration_pending', 'Catalog, Lineage & GitHub connectors need a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }
    }

    /**
     * @param  array<int, string>|null  $services
     * @return array<int, array<string, mixed>>
     */
    public function list(string $tenantId, ?string $service = null, ?array $services = null): array
    {
        $this->assertReady();

        return array_map(fn ($r) => $this->view($r), $this->connections->list($tenantId, $service, $services));
    }

    /** @return array<string, mixed> */
    public function require(string $tenantId, string $id): array
    {
        $this->assertReady();

        return $this->connections->find($tenantId, $id)
            ?? throw new ConnectorException('not_found', 'Connection not found.', 404);
    }

    public function nameTaken(string $tenantId, string $service, string $name, ?string $exceptId = null): bool
    {
        $this->assertReady();

        return $this->connections->nameTaken($tenantId, $service, $name, $exceptId);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{row: array<string, mixed>, webhook_secret: ?string}
     */
    public function create(string $tenantId, string $actor, array $in): array
    {
        $this->assertReady();
        $service = (string) $in['service'];
        $baseUrl = ClgRules::normalizedBaseUrl($service, $in['base_url'] ?? null);
        $this->assertDestination($baseUrl);

        $webhookSecret = null;
        $webhookEnabled = false;

        if ($service === ClgRules::SERVICE_OPENLINEAGE) {
            $webhookEnabled = array_key_exists('webhook_enabled', $in) ? ! empty($in['webhook_enabled']) : true;
            if ($webhookEnabled) {
                $webhookSecret = $this->newWebhookSecret();
            }
        }

        $row = $this->connections->create($tenantId, [
            'service' => $service,
            'name' => (string) $in['name'],
            'base_url' => $baseUrl,
            'secret_encrypted' => ! empty($in['secret']) ? app('encrypter')->encryptString((string) $in['secret']) : null,
            'webhook_secret_encrypted' => $webhookSecret !== null ? app('encrypter')->encryptString($webhookSecret) : null,
            'webhook_enabled' => $webhookEnabled ? 1 : 0,
            'config_json' => (array) ($in['config'] ?? []),
            'status' => $service === ClgRules::SERVICE_OPENLINEAGE ? 'connected' : 'untested',
            'created_by' => substr($actor, 0, 64),
        ]);

        return ['row' => $row, 'webhook_secret' => $webhookSecret];
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{row: array<string, mixed>, webhook_secret: ?string}
     */
    public function update(string $tenantId, string $id, array $in): array
    {
        $existing = $this->require($tenantId, $id);
        $service = (string) $existing['service'];
        $baseUrl = ClgRules::normalizedBaseUrl($service, $in['base_url'] ?? $existing['base_url']);
        $this->assertDestination($baseUrl);

        $fields = [
            'name' => (string) $in['name'],
            'base_url' => $baseUrl,
            'config_json' => (array) ($in['config'] ?? ($existing['config_json'] ?? [])),
        ];

        if (! empty($in['secret'])) {
            $fields['secret_encrypted'] = app('encrypter')->encryptString((string) $in['secret']);
        }

        $changedSource = array_key_exists('secret_encrypted', $fields)
            || ($existing['base_url'] ?? null) !== $baseUrl
            || json_encode($existing['config_json'] ?? []) !== json_encode($fields['config_json']);

        if ($changedSource && $service !== ClgRules::SERVICE_OPENLINEAGE) {
            $fields['checkpoint_json'] = null;
            $fields['status'] = 'untested';
            $fields['status_message'] = null;
        }

        $webhookSecret = null;

        if ($service === ClgRules::SERVICE_OPENLINEAGE && array_key_exists('webhook_enabled', $in)) {
            $wantHook = ! empty($in['webhook_enabled']);
            if ($wantHook && empty($existing['webhook_secret_encrypted'])) {
                $webhookSecret = $this->newWebhookSecret();
                $fields['webhook_secret_encrypted'] = app('encrypter')->encryptString($webhookSecret);
            }
            $fields['webhook_enabled'] = $wantHook ? 1 : 0;
        }

        $updated = $this->connections->update($tenantId, $id, $fields) ?? $existing;

        return ['row' => $updated, 'webhook_secret' => $webhookSecret];
    }

    public function delete(string $tenantId, string $id): void
    {
        $this->require($tenantId, $id);
        $this->connections->delete($tenantId, $id);
    }

    /** @return array{row: array<string, mixed>, webhook_secret: string} */
    public function rotateWebhook(string $tenantId, string $id): array
    {
        $existing = $this->require($tenantId, $id);

        if ($existing['service'] !== ClgRules::SERVICE_OPENLINEAGE) {
            throw new ConnectorException('webhook_unsupported', 'Only OpenLineage connections support inbound webhooks.', 422);
        }

        $secret = $this->newWebhookSecret();
        $row = $this->connections->update($tenantId, $id, [
            'webhook_secret_encrypted' => app('encrypter')->encryptString($secret),
            'webhook_enabled' => 1,
        ]) ?? $existing;

        return ['row' => $row, 'webhook_secret' => $secret];
    }

    /** @return array<string, mixed> */
    public function test(string $tenantId, string $id): array
    {
        $row = $this->require($tenantId, $id);
        $service = (string) $row['service'];

        if ($service === ClgRules::SERVICE_OPENLINEAGE) {
            $enabled = ! empty($row['webhook_enabled']) && ! empty($row['webhook_secret_encrypted']);

            return [
                'ok' => $enabled,
                'status' => $enabled ? 200 : null,
                'message' => $enabled ? 'OpenLineage webhook receiver is enabled and ready for signed RunEvents.' : 'Enable the webhook to receive OpenLineage RunEvents.',
                'sample' => [],
            ];
        }

        $http = app(ClgHttpClient::class);

        try {
            $token = $this->openSecret($row);
            $result = match ($service) {
                ClgRules::SERVICE_ATLAN => (new AtlanAdapter($http))->test($row, $token),
                ClgRules::SERVICE_OPENMETADATA => (new OpenMetadataAdapter($http))->test($row, $token),
                ClgRules::SERVICE_DBT => (new DbtCloudAdapter($http))->test($row, $token),
                ClgRules::SERVICE_GITHUB => (new GitHubAdapter($http))->test($row, $token),
                default => throw new ConnectorException('unsupported_service', 'Unsupported connector service.'),
            };
        } catch (ConnectorException $e) {
            $this->connections->update($tenantId, $id, [
                'status' => 'error',
                'status_message' => mb_substr($e->getMessage(), 0, 500),
            ]);

            return [
                'ok' => false,
                'error' => $e->errorCode,
                'message' => $e->getMessage(),
                'status' => $http->lastStatus,
                'sample' => [],
            ];
        } catch (\Throwable $e) {
            Log::error('clg.test_error', ['exception' => $e::class]);

            return [
                'ok' => false,
                'error' => 'connector_error',
                'message' => 'The test could not be completed. It was logged for the administrator.',
                'status' => $http->lastStatus,
                'sample' => [],
            ];
        }

        $this->connections->update($tenantId, $id, [
            'status' => 'connected',
            'status_message' => null,
        ]);

        return $result;
    }

    /** @return array<string, mixed> */
    public function discover(string $tenantId, string $id): array
    {
        $row = $this->require($tenantId, $id);
        $service = (string) $row['service'];
        $http = app(ClgHttpClient::class);
        $token = $this->openSecret($row);

        return match ($service) {
            ClgRules::SERVICE_GITHUB => ['repos' => (new GitHubAdapter($http))->discoverRepos($row, $token)],
            ClgRules::SERVICE_DBT => (new DbtCloudAdapter($http))->discover($row, $token),
            ClgRules::SERVICE_OPENMETADATA => ['entity_types' => ClgRules::OPENMETADATA_ENTITIES],
            ClgRules::SERVICE_ATLAN => ['asset_types' => ['Table', 'View', 'MaterialisedView', 'Column', 'AtlasGlossaryTerm']],
            default => [],
        };
    }

    /** @return array<string, mixed> */
    public function queueSync(string $tenantId, string $id): array
    {
        $row = $this->require($tenantId, $id);
        $service = (string) $row['service'];

        if ($service === ClgRules::SERVICE_OPENLINEAGE) {
            throw new ConnectorException('webhook_only', 'OpenLineage receives events via its signed webhook rather than pull sync.', 422);
        }

        if ($service === ClgRules::SERVICE_GITHUB) {
            $repos = (array) ($row['config_json']['repos'] ?? []);
            if ($repos === []) {
                throw new ConnectorException('no_scope', 'Select at least one GitHub repository before syncing.', 422);
            }
        }

        if (! $this->connections->claimSync($tenantId, $id)) {
            throw new ConnectorException('sync_active', 'A sync is already running for this connection.', 409);
        }

        return $this->require($tenantId, $id);
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int} */
    public function runSync(string $tenantId, string $id, string $actor): array
    {
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        $row = $this->connections->find($tenantId, $id);

        if ($row === null) {
            return $out;
        }

        $service = (string) $row['service'];
        $http = app(ClgHttpClient::class);

        try {
            $token = $this->openSecret($row);
            $checkpoint = is_array($row['checkpoint_json'] ?? null) ? $row['checkpoint_json'] : null;

            $result = match ($service) {
                ClgRules::SERVICE_ATLAN => (new AtlanAdapter($http))->fetch($row, $token, $checkpoint),
                ClgRules::SERVICE_OPENMETADATA => (new OpenMetadataAdapter($http))->fetch($row, $token, $checkpoint),
                ClgRules::SERVICE_DBT => (new DbtCloudAdapter($http))->fetch($row, $token, $checkpoint),
                ClgRules::SERVICE_GITHUB => (new GitHubAdapter($http))->fetch($row, $token, $checkpoint),
                default => throw new ConnectorException('unsupported_service', 'Unsupported sync service.'),
            };

            $syncType = $checkpoint === null ? 'one_time_historical_import' : 'incremental_sync';
            $batch = (new CatalogLineageGithubSource($tenantId, $id, $service, $result['rows'], $syncType))->fetch();
            $read = $batch->count();
            $out = ['read' => $read] + $this->commit($row, $batch, $actor);
            $clean = $out['errors'] === 0;
            $notes = $result['notes'];

            if (! $clean) {
                $notes[] = 'Some records could not be written.';
            }

            $fields = [
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_status' => $clean ? 'success' : ($out['imported'] + $out['updated'] > 0 ? 'partial' : 'failed'),
                'last_sync_message' => mb_substr(implode(' ', $notes ?: [$read.' record(s) synced.']), 0, 500),
                'record_count' => $this->recordCount($tenantId, $service, $id),
                'status' => 'connected',
                'status_message' => null,
            ];

            if ($clean && ! $result['truncated'] && $result['checkpoint'] !== null) {
                $fields['checkpoint_json'] = $result['checkpoint'];
            }

            $this->connections->update($tenantId, $id, $fields);
        } catch (ConnectorException $e) {
            $out['errors'] = 1;
            $this->connections->update($tenantId, $id, [
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_status' => 'failed',
                'last_sync_message' => mb_substr($e->getMessage(), 0, 500),
                'status' => 'error',
                'status_message' => mb_substr($e->getMessage(), 0, 500),
            ]);
        } catch (\Throwable $e) {
            Log::error('clg.sync_error', ['exception' => $e::class, 'service' => $service]);
            $out['errors'] = 1;
            $msg = 'The sync stopped unexpectedly and was logged for the administrator.';
            $this->connections->update($tenantId, $id, [
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_status' => 'failed',
                'last_sync_message' => $msg,
            ]);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, string>>  $mappedEvents
     */
    public function ingestOpenLineage(array $row, array $mappedEvents): int
    {
        $tenantId = (string) $row['tenant_id'];
        $id = (string) $row['id'];
        $batch = CatalogLineageGithubSource::batch($tenantId, $id, ClgRules::SERVICE_OPENLINEAGE, $mappedEvents, 'incremental_sync');
        $res = $this->commit($row, $batch, 'openlineage_webhook');

        $fields = [
            'record_count' => $this->recordCount($tenantId, ClgRules::SERVICE_OPENLINEAGE, $id),
            'status' => 'connected',
            'status_message' => null,
            'last_sync_at' => gmdate('Y-m-d H:i:s'),
            'last_sync_status' => $res['errors'] === 0 ? 'success' : 'partial',
            'last_sync_message' => 'Received '.count($mappedEvents).' OpenLineage RunEvent(s).',
        ];

        $this->connections->update($tenantId, $id, $fields);

        return count($mappedEvents);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{imported: int, updated: int, skipped: int, errors: int}
     */
    private function commit(array $row, IngestionBatch $batch, string $actor): array
    {
        if ($batch->count() === 0) {
            return ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        }

        $tenantId = (string) $row['tenant_id'];
        $fieldMap = [
            'external_ref' => '_src_key',
            'subject_ref' => 'subject_ref',
            'owner' => 'owner',
            'state' => 'state',
            'category' => 'category',
            'evidence_timestamp' => 'occurred_at',
        ];

        $this->registerSource($tenantId, $row, $fieldMap, $actor);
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
    private function registerSource(string $tenantId, array $row, array $fieldMap, string $actor): void
    {
        $id = (string) $row['id'];
        $service = (string) $row['service'];
        $sourceKey = CatalogLineageGithubSource::sourceKey($id);
        $now = gmdate('Y-m-d H:i:s');
        $payload = [
            'display_name' => mb_substr(strtoupper($service).' · '.$row['name'], 0, 255),
            'source_type' => 'dataset',
            'config' => json_encode([
                'dataset' => CatalogLineageGithubSource::datasetName($service, $id),
                'connection_id' => $id,
                'measure_optional' => true,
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
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(),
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
                ->where('dataset', CatalogLineageGithubSource::datasetName($service, $id))
                ->count()
            : 0;
    }

    private function assertDestination(?string $baseUrl): void
    {
        if ($baseUrl === null || $baseUrl === '') {
            return;
        }

        $parts = ClgRules::parseHttpsUrl($baseUrl);

        if (is_array($parts) && filter_var(trim($parts['host'], '[]'), FILTER_VALIDATE_IP)) {
            app(NetworkGuard::class)->assertAllowed($parts['host'], $parts['port']);
        }
    }

    /** @param array<string, mixed> $row */
    private function openSecret(array $row): string
    {
        $sealed = (string) ($row['secret_encrypted'] ?? '');

        if ($sealed === '') {
            throw new ConnectorException('credentials_missing', 'No API token is stored for this connection. Edit the connection and enter it.', 422);
        }

        try {
            return app('encrypter')->decryptString($sealed);
        } catch (\Throwable) {
            throw new ConnectorException('credentials_unreadable', 'The stored token could not be decrypted. Re-enter it.', 422);
        }
    }

    private function newWebhookSecret(): string
    {
        return 'olsec_'.bin2hex(random_bytes(32));
    }

    public static function webhookUrl(string $id): string
    {
        return url('/api/v1/webhooks/openlineage/'.$id);
    }

    /**
     * Public API view of a connection. NEVER returns encrypted or plain secrets.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function view(array $row): array
    {
        $service = (string) $row['service'];
        $enabled = (bool) ($row['webhook_enabled'] ?? false);
        $cfg = is_array($row['config_json'] ?? null) ? $row['config_json'] : [];

        return [
            'id' => $row['id'],
            'service' => $service,
            'name' => $row['name'],
            'base_url' => $row['base_url'],
            'has_secret' => ! empty($row['secret_encrypted']),
            'config' => (object) $cfg,
            'webhook_enabled' => $enabled,
            'webhook_url' => $service === ClgRules::SERVICE_OPENLINEAGE && $enabled ? self::webhookUrl((string) $row['id']) : null,
            'status' => $row['status'],
            'status_message' => $row['status_message'],
            'last_sync_at' => $row['last_sync_at'],
            'last_sync_status' => $row['last_sync_status'],
            'last_sync_message' => $row['last_sync_message'],
            'record_count' => (int) ($row['record_count'] ?? 0),
            'created_date' => $row['created_date'],
        ];
    }
}
