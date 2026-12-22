<?php

declare(strict_types=1);

namespace App\Domain\Storage;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\LocalFsSource;
use App\Domain\Ingestion\Sources\S3Source;
use App\Repositories\StorageConnectionRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Orchestration for Storage Connectors: Amazon S3 ('s3') and Local File System ('localfs').
 *
 * Tenant always comes from the verified token. S3 secret_access_key is sealed with the
 * application key and never returned or logged. Incremental checkpoints are sealed in
 * sync_state_encrypted and only advanced after a clean, non-truncated sync.
 */
final class StorageConnectorService
{
    public function __construct(
        private readonly StorageConnectionRepository $connections,
        private readonly LocalFsGuard $fsGuard,
        private readonly IngestionService $ingestion,
        private readonly GraphEnrichmentPipelineService $enrichment,
    ) {
    }

    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_storage_connections');
    }

    public function assertReady(): void
    {
        if (! $this->ready()) {
            throw new ConnectorException('migration_pending', 'Storage connectors need a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }
    }

    /** @return array<int, array{name: string, exists: bool, readable: bool, available: bool}> */
    public function roots(): array
    {
        return $this->fsGuard->listRoots();
    }

    /** @return array<int, array<string, mixed>> */
    public function list(string $tenantId, ?string $service = null): array
    {
        $this->assertReady();

        return array_map(fn ($r) => $this->view($r), $this->connections->list($tenantId, $service));
    }

    /** @return array<string, mixed> */
    public function require(string $tenantId, string $id): array
    {
        $this->assertReady();

        return $this->connections->find($tenantId, $id)
            ?? throw new ConnectorException('not_found', 'Storage connection not found.', 404);
    }

    public function nameTaken(string $tenantId, string $service, string $name, ?string $exceptId = null): bool
    {
        $this->assertReady();

        return $this->connections->nameTaken($tenantId, $service, $name, $exceptId);
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    public function create(string $tenantId, string $actor, array $in): array
    {
        $this->assertReady();
        $service = (string) $in['service'];

        if ($service === 's3') {
            $this->assertS3Destination($in['endpoint'] ?? null);
        } else {
            $this->fsGuard->resolveDirectory((string) $in['root'], (string) ($in['subpath'] ?? ''));
        }

        $row = $this->connections->create($tenantId, [
            'service' => $service,
            'name' => $in['name'],
            'config_json' => $this->buildConfig($service, $in),
            'secret_encrypted' => $service === 's3' && ($in['secret_access_key'] ?? '') !== ''
                ? app('encrypter')->encryptString((string) $in['secret_access_key'])
                : null,
            'status' => 'untested',
            'created_by' => substr($actor, 0, 64),
        ]);

        return $this->view($row);
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    public function update(string $tenantId, string $id, array $in): array
    {
        $existing = $this->require($tenantId, $id);
        $service = (string) $existing['service'];

        if ($service === 's3') {
            $this->assertS3Destination($in['endpoint'] ?? null);
        } else {
            $this->fsGuard->resolveDirectory((string) $in['root'], (string) ($in['subpath'] ?? ''));
        }

        $newConfig = $this->buildConfig($service, $in);
        $fields = [
            'name' => $in['name'],
            'config_json' => $newConfig,
        ];

        $secretChanged = false;
        if ($service === 's3' && ($in['secret_access_key'] ?? '') !== '') {
            $fields['secret_encrypted'] = app('encrypter')->encryptString((string) $in['secret_access_key']);
            $secretChanged = true;
        }

        $configChanged = json_encode($existing['config_json'] ?? null) !== json_encode($newConfig);

        if ($secretChanged || $configChanged) {
            $fields['sync_state_encrypted'] = null;
            $fields['status'] = 'untested';
            $fields['status_message'] = null;
        }

        return $this->view($this->connections->update($tenantId, $id, $fields) ?? $existing);
    }

    public function delete(string $tenantId, string $id): void
    {
        $this->require($tenantId, $id);
        $this->connections->delete($tenantId, $id);
    }

    /** @return array<string, mixed> */
    public function test(string $tenantId, string $id): array
    {
        $row = $this->require($tenantId, $id);
        $service = (string) $row['service'];
        $cfg = (array) ($row['config_json'] ?? []);

        if ($service === 's3') {
            return $this->testS3($tenantId, $id, $row, $cfg);
        }

        return $this->testLocalFs($tenantId, $id, $cfg);
    }

    /** @return array<string, mixed> */
    public function queueSync(string $tenantId, string $id): array
    {
        $this->require($tenantId, $id);

        if (! $this->connections->claimSync($tenantId, $id)) {
            throw new ConnectorException('sync_active', 'A sync is already running for this connection.', 409);
        }

        return $this->view($this->require($tenantId, $id));
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int} */
    public function run(string $tenantId, string $id, string $actor): array
    {
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        $row = $this->connections->find($tenantId, $id);

        if ($row === null) {
            return $out;
        }

        $service = (string) $row['service'];
        $cfg = (array) ($row['config_json'] ?? []);

        try {
            $source = $service === 's3'
                ? new S3Source($tenantId, $id, app(S3Client::class), $cfg, (string) ($cfg['access_key_id'] ?? ''), $this->openSecret($row))
                : new LocalFsSource($tenantId, $id, $this->fsGuard, $cfg);

            $since = $this->openState($row);
            $batch = $source->fetch($since);
            $read = $batch->count();
            // Primary sync commits first; enrichment is a best-effort side
            // effect, never the other way round. Note: for a stream-backed
            // batch (S3/LocalFs, per IngestionBatch's own docblock, "every
            // call to rows() opens a new stream"), this is a SECOND full
            // read of the source — e.g. a second real S3 GetObject per
            // text-eligible file. IngestionBatch's docblock already frames
            // multiple reads as a legitimate, accepted pattern in this
            // codebase ("the committer reads every row, and a retry reads
            // them all again"), not a correctness bug — but it is a real,
            // doubled cost worth knowing about, not a free side effect.
            $out = ['read' => $read] + $this->commit($row, $batch, $actor);
            $this->enrichBatch($tenantId, $service, $batch);
            $clean = $out['errors'] === 0;
            $notes = $source->notes();

            if (! $clean) {
                $notes[] = 'Some files could not be written. See the import log.';
            }

            $defaultMsg = $read === 0
                ? 'No new or modified files to index.'
                : $read.' file(s) read.';

            $fields = [
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_status' => $clean ? 'success' : ($out['imported'] + $out['updated'] > 0 ? 'partial' : 'failed'),
                'last_sync_message' => mb_substr(implode(' ', $notes ?: [$defaultMsg]), 0, 500),
                'record_count' => $this->recordCount($tenantId, $service, $id),
                'status' => 'connected',
                'status_message' => null,
            ];

            if ($clean && ! $source->truncated) {
                $next = $source->resultCheckpoint();
                if ($next !== null) {
                    $fields['sync_state_encrypted'] = app('encrypter')->encryptString($next);
                } elseif ($source->stateWasReset()) {
                    $fields['sync_state_encrypted'] = null;
                }
            }

            $this->connections->update($tenantId, $id, $fields);
        } catch (ConnectorException $e) {
            $out['errors'] = 1;
            $this->connections->update($tenantId, $id, [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => mb_substr($e->getMessage(), 0, 500),
                'status' => 'error',
                'status_message' => mb_substr($e->getMessage(), 0, 500),
            ]);
        } catch (\Throwable $e) {
            Log::error('storage_connector.sync_error', ['exception' => $e::class]);
            $out['errors'] = 1;
            $this->connections->update($tenantId, $id, [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
            ]);
        }

        return $out;
    }

    /**
     * Self-Evolving KG — S3 and LocalFs share one row shape (object_key/
     * file_path, name, extension, mime_type, size, last_modified), so one
     * mapper covers both. `text` is only populated for text-like files
     * under 2MB (S3Source/LocalFsSource's own eligibility rule) — a binary
     * file (the bulk of real storage traffic) arrives with empty content,
     * which GraphEnrichmentEngine's confidence gate correctly routes to
     * `low_confidence` review rather than silently auto-accepting a file
     * nobody has actually read. Same try/catch-swallow resilience already
     * used at IngestionService::commit()/EventPublisher::handle() — a
     * KG-side failure must never break the real storage sync.
     */
    private function enrichBatch(string $tenantId, string $service, IngestionBatch $batch): void
    {
        foreach ($batch->rows() as $row) {
            try {
                $sourceRef = (string) ($row['object_key'] ?? $row['file_path'] ?? '');
                if ($sourceRef === '') {
                    continue;
                }

                $this->enrichment->process(
                    sourceType: 'document',
                    payload: [
                        'document_id' => $sourceRef,
                        'title' => (string) ($row['name'] ?? $sourceRef),
                        'content' => (string) ($row['text'] ?? ''),
                        'document_type' => (string) ($row['mime_type'] ?? 'KnowledgeAsset'),
                        'extracted_at' => isset($row['last_modified']) ? (string) $row['last_modified'] : gmdate('c'),
                    ],
                    tenant: $tenantId,
                    domainContext: 'EB',
                    dedupKey: "storage:{$service}:{$sourceRef}",
                );
            } catch (\Throwable $e) {
                Log::warning('storage_connector.enrichment_failed', [
                    'tenant' => $tenantId,
                    'service' => $service,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public function view(array $row): array
    {
        $service = (string) $row['service'];
        $cfg = (array) ($row['config_json'] ?? []);

        $safeConfig = $service === 's3'
            ? [
                'bucket' => $cfg['bucket'] ?? '',
                'region' => $cfg['region'] ?? '',
                'prefix' => $cfg['prefix'] ?? '',
                'endpoint' => $cfg['endpoint'] ?? null,
                'access_key_id' => $cfg['access_key_id'] ?? '',
                'has_secret' => ! empty($row['secret_encrypted']),
            ]
            : [
                'root' => $cfg['root'] ?? '',
                'subpath' => $cfg['subpath'] ?? '',
            ];

        $status = (string) ($row['status'] ?? 'untested');
        if ($this->isRunning($row)) {
            $status = 'syncing';
        }

        return [
            'id' => $row['id'],
            'service' => $service,
            'name' => $row['name'],
            'config' => $safeConfig,
            'status' => $status,
            'status_message' => $row['status_message'] ?? null,
            'last_sync_at' => $row['last_sync_at'] ?? null,
            'last_sync_status' => $row['last_sync_status'] ?? null,
            'last_sync_message' => $row['last_sync_message'] ?? null,
            'record_count' => (int) ($row['record_count'] ?? 0),
            'created_date' => $row['created_date'] ?? null,
        ];
    }

    /** @param array<string, mixed> $row */
    private function isRunning(array $row): bool
    {
        return ($row['last_sync_status'] ?? null) === 'running'
            && isset($row['updated_date'])
            && strtotime((string) $row['updated_date'].' UTC') > time() - 1800;
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $cfg @return array<string, mixed> */
    private function testS3(string $tenantId, string $id, array $row, array $cfg): array
    {
        $client = app(S3Client::class);
        $fail = static fn (string $code, string $msg): array => [
            'ok' => false,
            'error' => $code,
            'message' => $msg,
            'status' => $client->lastStatus,
            'sample' => [],
        ];

        try {
            $prefix = ltrim((string) ($cfg['prefix'] ?? ''), '/');
            $res = $client->listObjectsV2(
                $cfg,
                (string) ($cfg['access_key_id'] ?? ''),
                $this->openSecret($row),
                $prefix !== '' ? $prefix : null,
                null,
                10,
            );
        } catch (ConnectorException $e) {
            $this->connections->update($tenantId, $id, ['status' => 'error', 'status_message' => mb_substr($e->getMessage(), 0, 500)]);

            return $fail($e->errorCode, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('storage_connector.s3_test_error', ['exception' => $e::class]);

            return $fail('connector_error', 'The S3 test could not be completed. It was logged for the administrator.');
        }

        $maxBytes = (int) config('brain.storage.max_file_bytes', 2 * 1024 * 1024);
        $sample = [];

        foreach ($res['objects'] as $obj) {
            if (str_ends_with($obj['key'], '/')) {
                continue;
            }

            $name = basename($obj['key']) ?: $obj['key'];
            $sample[] = [
                'key' => $obj['key'],
                'name' => $name,
                'size' => $obj['size'],
                'last_modified' => $obj['last_modified'],
                'text_eligible' => TextFilePolicy::isTextLike($name) && $obj['size'] > 0 && $obj['size'] <= $maxBytes,
            ];

            if (count($sample) >= 5) {
                break;
            }
        }

        $this->connections->update($tenantId, $id, ['status' => 'connected', 'status_message' => null]);

        return [
            'ok' => true,
            'status' => $client->lastStatus ?? 200,
            'object_count_in_page' => count($res['objects']),
            'sample' => $sample,
        ];
    }

    /** @param array<string, mixed> $cfg @return array<string, mixed> */
    private function testLocalFs(string $tenantId, string $id, array $cfg): array
    {
        try {
            $resolved = $this->fsGuard->resolveDirectory((string) ($cfg['root'] ?? ''), (string) ($cfg['subpath'] ?? ''));
            $scan = $this->fsGuard->scanDirectory($resolved['real_root'], $resolved['real_dir'], 25);
        } catch (ConnectorException $e) {
            $this->connections->update($tenantId, $id, ['status' => 'error', 'status_message' => mb_substr($e->getMessage(), 0, 500)]);

            return [
                'ok' => false,
                'error' => $e->errorCode,
                'message' => $e->getMessage(),
                'sample' => [],
            ];
        }

        $maxBytes = (int) config('brain.storage.max_file_bytes', 2 * 1024 * 1024);
        $sample = [];

        foreach (array_slice($scan['files'], 0, 5) as $f) {
            $sample[] = [
                'path' => $f['rel_path'],
                'name' => $f['name'],
                'size' => $f['size'],
                'last_modified' => gmdate('Y-m-d\TH:i:s\Z', $f['mtime']),
                'text_eligible' => TextFilePolicy::isTextLike($f['name']) && $f['size'] > 0 && $f['size'] <= $maxBytes,
            ];
        }

        $this->connections->update($tenantId, $id, ['status' => 'connected', 'status_message' => null]);

        return [
            'ok' => true,
            'file_count_in_sample' => count($scan['files']),
            'skipped_symlinks' => $scan['skipped_symlinks'],
            'sample' => $sample,
        ];
    }

    /** @param array<string, mixed> $row @return array{imported: int, updated: int, skipped: int, errors: int} */
    private function commit(array $row, IngestionBatch $batch, string $actor): array
    {
        if ($batch->count() === 0) {
            return ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        }

        $tenantId = (string) $row['tenant_id'];
        $fieldMap = [
            'external_ref' => '_src_key',
            'subject_ref' => 'name',
            'evidence_timestamp' => 'last_modified',
            'category' => 'extension',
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

    /** @param array<string, mixed> $row @param array<string, string> $fieldMap */
    private function registerSource(string $tenantId, array $row, array $fieldMap, string $actor): void
    {
        $id = (string) $row['id'];
        $service = (string) $row['service'];
        $sourceKey = $service === 's3' ? S3Source::sourceKey($id) : LocalFsSource::sourceKey($id);
        $dataset = $service === 's3' ? S3Source::datasetName($id) : LocalFsSource::datasetName($id);
        $prefixLabel = $service === 's3' ? 'Amazon S3' : 'Local Files';
        $now = gmdate('Y-m-d H:i:s');

        $payload = [
            'display_name' => mb_substr($prefixLabel.' · '.$row['name'], 0, 255),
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
        if (! Schema::hasTable('hpbrain_operational_records')) {
            return 0;
        }

        $dataset = $service === 's3' ? S3Source::datasetName($id) : LocalFsSource::datasetName($id);

        return DB::table('hpbrain_operational_records')
            ->where('tenant_id', $tenantId)
            ->where('dataset', $dataset)
            ->count();
    }

    /** A literal IP in a custom endpoint is checked at save time; hostnames are resolved and checked on every request. */
    private function assertS3Destination(?string $endpoint): void
    {
        if ($endpoint === null || trim($endpoint) === '') {
            return;
        }

        $parts = StorageRules::parseCustomEndpoint($endpoint);

        if (is_array($parts) && filter_var(trim($parts['host'], '[]'), FILTER_VALIDATE_IP)) {
            app(NetworkGuard::class)->assertAllowed($parts['host'], $parts['port']);
        }
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private function buildConfig(string $service, array $in): array
    {
        if ($service === 's3') {
            $endpoint = trim((string) ($in['endpoint'] ?? ''));

            return [
                'bucket' => trim((string) $in['bucket']),
                'region' => trim((string) $in['region']),
                'prefix' => trim((string) ($in['prefix'] ?? '')),
                'endpoint' => $endpoint !== '' ? $endpoint : null,
                'access_key_id' => trim((string) $in['access_key_id']),
            ];
        }

        return [
            'root' => trim((string) $in['root']),
            'subpath' => trim((string) ($in['subpath'] ?? ''), '/'),
        ];
    }

    /** @param array<string, mixed> $row */
    private function openSecret(array $row): string
    {
        $sealed = (string) ($row['secret_encrypted'] ?? '');

        if ($sealed === '') {
            throw new ConnectorException('credentials_missing', 'No Secret Access Key is stored for this connection.');
        }

        try {
            return app('encrypter')->decryptString($sealed);
        } catch (\Throwable) {
            throw new ConnectorException('credentials_unreadable', 'The stored Secret Access Key could not be decrypted. Re-enter it.');
        }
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
}
