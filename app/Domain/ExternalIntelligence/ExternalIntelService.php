<?php

declare(strict_types=1);

namespace App\Domain\ExternalIntelligence;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\ExternalIntelligenceSource;
use App\Repositories\ExternalIntelConnectionRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;

/**
 * Orchestration for Group 8 External Intelligence Connectors.
 *
 * Tenant ALWAYS comes from the verified JWT ($tenantId). API keys are sealed with
 * the application key, never returned, and never logged.
 */
final class ExternalIntelService
{
    public function __construct(
        private readonly ExternalIntelConnectionRepository $connections,
        private readonly IngestionService $ingestion,
        private readonly ExternalIntelHttpClient $http,
    ) {
    }

    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_ext_connections');
    }

    public function assertReady(): void
    {
        if (! $this->ready()) {
            throw new ConnectorException('migration_pending', 'External Intelligence connectors need a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }
    }

    /** @return array<string, mixed> */
    public function state(string $tenantId, string $service): array
    {
        $svc = ExternalIntelRules::assertService($service);
        $ready = $this->ready();
        $row = $ready ? $this->connections->forTenantService($tenantId, $svc) : null;

        return [
            'ready' => $ready,
            'service' => $svc,
            'source_type' => ExternalIntelRules::sourceType($svc),
            'label' => ExternalIntelRules::label($svc),
            'requires_api_key' => ExternalIntelRules::requiresApiKey($svc),
            'has_api_key' => $row !== null && ! empty($row['api_key_encrypted']),
            'configured' => $row !== null && $this->isConfigured($svc, $row),
            'daily_quota' => $svc === 'gsearch' ? $this->quotaView($row) : null,
            'feeds' => match ($svc) {
                'rbi' => array_values(ExternalIntelRules::rbiFeeds()),
                'sebi' => array_values(ExternalIntelRules::sebiFeeds()),
                default => null,
            },
            'connection' => $row !== null ? $this->view($svc, $row) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $input  validated config + optional write-only api_key
     * @return array<string, mixed>
     */
    public function save(string $tenantId, string $service, string $actor, array $input): array
    {
        $svc = ExternalIntelRules::assertService($service);
        $this->assertReady();

        $existing = $this->connections->forTenantService($tenantId, $svc);
        $config = is_array($input['config'] ?? null) ? $input['config'] : ($existing['config_json'] ?? []);
        $fields = [
            'config_json' => $config,
            'status' => 'configured',
            'status_message' => null,
        ];

        $apiKey = is_string($input['api_key'] ?? null) ? trim($input['api_key']) : '';

        if ($apiKey !== '') {
            $fields['api_key_encrypted'] = app('encrypter')->encryptString($apiKey);
        }

        // If config changed, clear stale ETag cache so next sync fetches fresh results.
        if ($existing !== null && json_encode($existing['config_json'] ?? null) !== json_encode($config)) {
            $fields['etag_cache_json'] = null;
        }

        $this->connections->upsert($tenantId, $svc, $fields, $actor);

        return $this->state($tenantId, $svc);
    }

    /** @return array<string, mixed> */
    public function clearCredentials(string $tenantId, string $service): array
    {
        $svc = ExternalIntelRules::assertService($service);
        $this->assertReady();

        $row = $this->connections->forTenantService($tenantId, $svc);

        if ($row !== null) {
            $this->connections->update($tenantId, (string) $row['id'], [
                'api_key_encrypted' => null,
                'status' => ExternalIntelRules::requiresApiKey($svc) ? 'unconfigured' : ($row['status'] ?? 'configured'),
                'status_message' => ExternalIntelRules::requiresApiKey($svc) ? 'API key removed. Enter a key to sync.' : null,
            ]);
        }

        return $this->state($tenantId, $svc);
    }

    public function delete(string $tenantId, string $service): void
    {
        $svc = ExternalIntelRules::assertService($service);
        $this->assertReady();
        $this->connections->deleteByService($tenantId, $svc);
    }

    /** @return array<string, mixed> */
    public function queueSync(string $tenantId, string $service): array
    {
        $svc = ExternalIntelRules::assertService($service);
        $this->assertReady();

        $row = $this->connections->forTenantService($tenantId, $svc);

        if ($row === null || ! $this->isConfigured($svc, $row)) {
            throw new ConnectorException('not_configured', 'Configure '.$svc.' settings and credentials before syncing.', 422);
        }

        if ($svc === 'gsearch') {
            $q = $this->quotaView($row);
            if ($q['remaining'] <= 0) {
                throw new ConnectorException('quota_exceeded', 'Daily Google Search query cap ('.$q['cap'].') has been reached for today (UTC).', 429);
            }
        }

        if (! $this->connections->claimSync($tenantId, (string) $row['id'])) {
            throw new ConnectorException('sync_active', 'A sync is already running for '.$svc.'.', 409);
        }

        return $this->state($tenantId, $svc);
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int} */
    public function runSync(string $tenantId, string $service, string $actor): array
    {
        $svc = ExternalIntelRules::assertService($service);
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        $row = $this->connections->forTenantService($tenantId, $svc);

        if ($row === null) {
            return $out;
        }

        $id = (string) $row['id'];
        $source = null;

        try {
            $apiKey = $this->openApiKey($svc, $row);
            $source = new ExternalIntelligenceSource($tenantId, $svc, $row, $this->http, $apiKey);
            $since = is_array($row['checkpoint_json'] ?? null) ? ($row['checkpoint_json']['last_sync_at'] ?? null) : null;
            $batch = $source->fetch($since !== null ? (string) $since : null);

            $read = $batch->count();
            $out = ['read' => $read] + $this->commit($row, $svc, $batch, $actor);
            $clean = $out['errors'] === 0;
            $notes = $source->notes;

            if ($notes === []) {
                $notes[] = $read.' item(s) synced.';
            }

            $fields = [
                'etag_cache_json' => $source->etagCache,
                'daily_quota_date' => $source->quotaDate,
                'daily_quota_used' => $source->quotaUsed,
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_status' => $clean ? 'success' : ($out['imported'] + $out['updated'] > 0 ? 'partial' : 'failed'),
                'last_sync_message' => mb_substr(implode(' ', $notes), 0, 500),
                'record_count' => $this->recordCount($tenantId, $svc, $id),
                'status' => $clean ? 'connected' : 'error',
                'status_message' => $clean ? null : 'Some items could not be written.',
            ];

            if ($clean) {
                $fields['checkpoint_json'] = ['last_sync_at' => gmdate('Y-m-d H:i:s')];
            }

            $this->connections->update($tenantId, $id, $fields);
        } catch (ConnectorException $e) {
            $out['errors'] = 1;
            $fields = [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => mb_substr($e->getMessage(), 0, 500),
                'status' => 'error',
                'status_message' => mb_substr($e->getMessage(), 0, 500),
            ];

            if ($source !== null) {
                $fields['daily_quota_date'] = $source->quotaDate;
                $fields['daily_quota_used'] = $source->quotaUsed;
                $fields['etag_cache_json'] = $source->etagCache;
            }

            $this->connections->update($tenantId, $id, $fields);
        } catch (\Throwable $e) {
            Log::error('external_intel.sync_error', ['service' => $svc, 'exception' => $e::class]);
            $out['errors'] = 1;
            $msg = 'The sync stopped unexpectedly and was logged for the administrator.';
            $this->connections->update($tenantId, $id, [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => $msg,
                'status' => 'error',
                'status_message' => $msg,
            ]);
        }

        return $out;
    }

    /** @return array<int, array{code: string, name: string, topic: string, unit: string, description: string}> */
    public function worldBankIndicators(?string $search = null): array
    {
        return WorldBankIndicators::search($search);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{imported: int, updated: int, skipped: int, errors: int}
     */
    private function commit(array $row, string $service, \App\Domain\Ingestion\IngestionBatch $batch, string $actor): array
    {
        if ($batch->count() === 0) {
            return ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        }

        $tenantId = (string) $row['tenant_id'];
        $fieldMap = [
            'external_ref' => '_src_key',
            'subject_ref' => 'title',
            'category' => 'topic',
            'sub_category' => 'source_name',
            'owner' => 'source_name',
            'evidence_timestamp' => 'published_at',
            'state' => '_state',
            'measure' => '_metric_value',
            'measure_unit' => '_metric_unit',
        ];

        $this->registerSource($tenantId, $service, (string) $row['id'], $fieldMap, $actor);
        $preview = $this->ingestion->preview($batch, $actor, $fieldMap);
        $res = $this->ingestion->commit((string) $preview['job']['id'], $batch, $fieldMap, $actor);

        return [
            'imported' => (int) $res['success'],
            'updated' => (int) ($res['updated'] ?? 0),
            'skipped' => (int) $res['skipped'],
            'errors' => (int) $res['errors'],
        ];
    }

    /** @param array<string, string> $fieldMap */
    private function registerSource(string $tenantId, string $service, string $id, array $fieldMap, string $actor): void
    {
        $sourceKey = ExternalIntelligenceSource::sourceKey($service, $id);
        $now = gmdate('Y-m-d H:i:s');
        $payload = [
            'display_name' => mb_substr(ExternalIntelRules::label($service), 0, 255),
            'source_type' => 'dataset',
            'config' => json_encode([
                'dataset' => ExternalIntelligenceSource::datasetName($service, $id),
                'connection_id' => $id,
                'service' => $service,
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
                'id' => Uuid::uuid4()->toString(),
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
                ->where('dataset', ExternalIntelligenceSource::datasetName($service, $id))
                ->count()
            : 0;
    }

    /** @param array<string, mixed> $row */
    private function isConfigured(string $service, array $row): bool
    {
        $cfg = (array) ($row['config_json'] ?? []);

        if (ExternalIntelRules::requiresApiKey($service) && empty($row['api_key_encrypted'])) {
            return false;
        }

        return match ($service) {
            'gsearch' => ExternalIntelRules::validateCxId((string) ($cfg['cx'] ?? '')) && count((array) ($cfg['topics'] ?? [])) > 0,
            'gnews' => count((array) ($cfg['topics'] ?? [])) > 0,
            'worldbank' => count((array) ($cfg['indicators'] ?? [])) > 0,
            'datagovin', 'mca' => ExternalIntelRules::validateResourceId((string) ($cfg['resource_id'] ?? '')),
            'rbi', 'sebi' => count((array) ($cfg['feeds'] ?? [])) > 0 || $cfg !== [],
            default => false,
        };
    }

    /** @param array<string, mixed> $row */
    private function openApiKey(string $service, array $row): ?string
    {
        if (! ExternalIntelRules::requiresApiKey($service)) {
            return null;
        }

        $sealed = (string) ($row['api_key_encrypted'] ?? '');

        if ($sealed === '') {
            throw new ConnectorException('credentials_missing', 'No API key is stored for this connector.', 422);
        }

        try {
            return app('encrypter')->decryptString($sealed);
        } catch (\Throwable) {
            throw new ConnectorException('credentials_unreadable', 'The stored API key could not be decrypted. Re-enter it.', 422);
        }
    }

    /**
     * @param  array<string, mixed>|null  $row
     * @return array{date: string, used: int, cap: int, remaining: int}
     */
    private function quotaView(?array $row): array
    {
        $today = gmdate('Y-m-d');
        $cap = max(1, (int) config('brain.external_intel.gsearch_daily_cap', 100));
        $used = ($row !== null && ($row['daily_quota_date'] ?? null) === $today)
            ? max(0, (int) ($row['daily_quota_used'] ?? 0))
            : 0;

        return [
            'date' => $today,
            'used' => $used,
            'cap' => $cap,
            'remaining' => max(0, $cap - $used),
        ];
    }

    /**
     * Safe API representation. NEVER exposes api_key_encrypted.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function view(string $service, array $row): array
    {
        return [
            'id' => $row['id'],
            'service' => $service,
            'source_type' => ExternalIntelRules::sourceType($service),
            'has_api_key' => ! empty($row['api_key_encrypted']),
            'config' => (object) (array) ($row['config_json'] ?? []),
            'daily_quota' => $service === 'gsearch' ? $this->quotaView($row) : null,
            'status' => $row['status'] ?? 'configured',
            'status_message' => $row['status_message'] ?? null,
            'last_sync_at' => $row['last_sync_at'] ?? null,
            'last_sync_status' => $row['last_sync_status'] ?? null,
            'last_sync_message' => $row['last_sync_message'] ?? null,
            'record_count' => (int) ($row['record_count'] ?? 0),
            'created_date' => $row['created_date'] ?? null,
        ];
    }
}
