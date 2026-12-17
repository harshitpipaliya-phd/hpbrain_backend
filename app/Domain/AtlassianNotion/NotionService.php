<?php

declare(strict_types=1);

namespace App\Domain\AtlassianNotion;

use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\NotionSource;
use App\Repositories\NotionConnectionRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Notion connector orchestration (internal integration token -> shared pages & databases).
 * Tenant ids always come from the verified token — never from a request parameter.
 * ONE Notion connection per tenant. Tokens and sync cursors are sealed with app('encrypter').
 */
final class NotionService
{
    public const MAX_SCOPE_ITEMS = 20;

    public function __construct(
        private readonly NotionClient $notion,
        private readonly NotionConnectionRepository $connections,
        private readonly IngestionService $ingestion,
    ) {
    }

    public function ready(): bool
    {
        return Schema::hasTable('hpbrain_notion_connections');
    }

    /** @return array<string, mixed> */
    public function status(string $tenantId): array
    {
        $ready = $this->ready();
        $row = $ready ? $this->connections->forTenant($tenantId) : null;
        $hasToken = $row !== null && (string) ($row['token_encrypted'] ?? '') !== '';

        return [
            'ready' => $ready,
            'configured' => $hasToken,
            'credentials' => [
                'source' => $hasToken ? 'app' : null,
                'can_save' => $ready,
            ],
            'connection' => $row ? $this->view($row) : null,
        ];
    }

    /**
     * Tests the Notion internal integration token via GET /v1/users/me, seals it, and saves the connection.
     *
     * @return array<string, mixed>
     */
    public function saveCredentials(string $tenantId, string $token, string $actor): array
    {
        $this->requireReady();
        $me = $this->notion->withToken($token)->me(true);
        $sealed = app('encrypter')->encryptString($token);
        $existing = $this->connections->forTenant($tenantId);

        if ($existing) {
            $fields = [
                'token_encrypted' => $sealed,
                'workspace_id' => $me['bot_id'] !== '' ? substr($me['bot_id'], 0, 64) : $existing['workspace_id'],
                'workspace_name' => $me['workspace_name'],
                'account_name' => $me['account_name'],
                'status' => 'connected',
                'status_message' => null,
            ];

            if ($me['bot_id'] !== '' && (string) ($existing['workspace_id'] ?? '') !== '' && (string) $existing['workspace_id'] !== $me['bot_id']) {
                $fields += [
                    'scope_json' => null,
                    'sync_state_encrypted' => null,
                    'last_sync_status' => null,
                    'last_sync_message' => null,
                ];
            }

            $this->connections->update($tenantId, (string) $existing['id'], $fields);
        } else {
            $this->connections->create($tenantId, [
                'workspace_id' => $me['bot_id'] !== '' ? substr($me['bot_id'], 0, 64) : null,
                'workspace_name' => $me['workspace_name'],
                'account_name' => $me['account_name'],
                'token_encrypted' => $sealed,
                'created_by' => $actor,
            ]);
        }

        return $this->status($tenantId);
    }

    /** Clears the sealed integration token while preserving the connection metadata until disconnected. @return array<string, mixed> */
    public function clearCredentials(string $tenantId): array
    {
        if ($this->ready()) {
            $row = $this->connections->forTenant($tenantId);

            if ($row) {
                $this->connections->update($tenantId, (string) $row['id'], [
                    'token_encrypted' => null,
                    'status' => 'reauthorize',
                    'status_message' => 'Notion integration token was removed. Enter a token to reconnect.',
                ]);
            }
        }

        return $this->status($tenantId);
    }

    /** @return array<int, array{id: string, object: string, title: string, url: string, last_edited_time: string, parent_type: string}> */
    public function pages(string $tenantId, string $query = ''): array
    {
        $row = $this->requireConnection($tenantId);

        return $this->guarded($tenantId, $row, fn (NotionClient $c) => $c->listSharedItems($query));
    }

    /**
     * Verifies each selected page or database with Notion and stores up to 20 items in scope_json.
     *
     * @param  array<int, array{id: string, type: string}>  $items
     * @return array<string, mixed>
     */
    public function chooseScope(string $tenantId, array $items): array
    {
        $row = $this->requireConnection($tenantId);
        $dedup = [];

        foreach ($items as $item) {
            $id = NotionClient::safeId((string) ($item['id'] ?? ''));
            $type = (string) ($item['type'] ?? 'page');

            if (! in_array($type, ['page', 'database'], true)) {
                throw new AtlassianNotionException('bad_scope', 'Each Notion item must be a page or database.');
            }

            $dedup[$id] = ['id' => $id, 'type' => $type];
        }

        if ($dedup === [] || count($dedup) > self::MAX_SCOPE_ITEMS) {
            throw new AtlassianNotionException('bad_scope', 'Choose between 1 and '.self::MAX_SCOPE_ITEMS.' pages or databases.');
        }

        $verified = $this->guarded($tenantId, $row, function (NotionClient $c) use ($dedup): array {
            $out = [];

            foreach ($dedup as $entry) {
                $obj = $entry['type'] === 'database'
                    ? $c->database($entry['id'])
                    : $c->page($entry['id']);

                $out[] = [
                    'id' => $entry['id'],
                    'type' => $entry['type'],
                    'title' => AtlassianText::notionTitle($obj),
                ];
            }

            return $out;
        });

        $updated = $this->connections->update($tenantId, (string) $row['id'], [
            'scope_json' => ['items' => $verified],
            'sync_state_encrypted' => null,
            'last_sync_status' => null,
            'last_sync_message' => null,
        ]);

        return $this->view((array) $updated);
    }

    public function disconnect(string $tenantId): void
    {
        if (! $this->ready()) {
            return;
        }

        $row = $this->connections->forTenant($tenantId);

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
    public function markQueued(string $tenantId): array
    {
        $row = $this->requireConnection($tenantId);

        if ((string) ($row['token_encrypted'] ?? '') === '' || ($row['status'] ?? '') === 'reauthorize') {
            throw new AtlassianNotionException('reauthorize', 'Notion token is missing or expired. Enter a token to reconnect.', 401);
        }

        $items = (array) ($row['scope_json']['items'] ?? []);

        if ($items === []) {
            throw new AtlassianNotionException('no_scope', 'Choose at least one Notion page or database first.');
        }

        if (! $this->connections->claimSync($tenantId, (string) $row['id'])) {
            throw new AtlassianNotionException('sync_active', 'A sync is already running for Notion.', 409);
        }

        return $this->view((array) $this->connections->forTenant($tenantId));
    }

    /** @return array{read: int, imported: int, updated: int, skipped: int, errors: int, retryable: bool} */
    public function run(string $tenantId, string $actor): array
    {
        $row = $this->requireConnection($tenantId);
        $out = ['read' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'retryable' => false];
        $dataset = NotionSource::datasetName((string) $row['id']);

        try {
            $result = $this->guarded($tenantId, $row, function (NotionClient $c) use ($tenantId, $row, $actor): array {
                $id = (string) $row['id'];
                $scope = is_array($row['scope_json'] ?? null) ? $row['scope_json'] : [];
                $account = (string) ($row['workspace_name'] ?? ($row['account_name'] ?? 'Notion'));
                $source = new NotionSource($tenantId, $id, $c, $scope, $account);
                $fieldMap = [
                    'external_ref' => '_src_key',
                    'subject_ref' => 'title',
                    'evidence_timestamp' => 'last_edited_time',
                    'category' => 'parent_type',
                ];
                $this->registerSource($tenantId, $row, $fieldMap, $actor);

                $batch = $source->fetch($this->openState($row));
                $preview = $this->ingestion->preview($batch, $actor, $fieldMap);
                $res = $this->ingestion->commit((string) $preview['job']['id'], $batch, $fieldMap, $actor);

                return ['read' => $batch->count(), 'res' => $res, 'source' => $source];
            });

            /** @var NotionSource $source */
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
                $notes[] = 'Some pages could not be written. See the import log.';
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
            $out['retryable'] = in_array($e->errorCode, ['notion_unavailable', 'rate_limited'], true);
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
            Log::error('notion.sync_error', ['exception' => $e::class]);
            $out['errors'] = 1;
            $this->connections->update($tenantId, (string) $row['id'], [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
            ]);
        }

        return $out;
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
            'service' => 'notion',
            'workspace_id' => $row['workspace_id'] ?? null,
            'workspace_name' => $row['workspace_name'] ?? null,
            'account_name' => $row['account_name'] ?? ($row['workspace_name'] ?? null),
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
            throw new AtlassianNotionException('migration_pending', 'Notion needs a one-time database update. Ask an administrator to run the pending migrations.', 409);
        }
    }

    /** @return array<string, mixed> */
    private function requireConnection(string $tenantId): array
    {
        $this->requireReady();

        return $this->connections->forTenant($tenantId)
            ?? throw new AtlassianNotionException('not_connected', 'Notion is not connected.', 404);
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

    /**
     * @template T
     * @param  array<string, mixed>  $row
     * @param  callable(NotionClient): T  $fn
     * @return T
     */
    private function guarded(string $tenantId, array $row, callable $fn): mixed
    {
        $sealed = (string) ($row['token_encrypted'] ?? '');

        if ($sealed === '') {
            throw new AtlassianNotionException('reauthorize', 'Notion token is missing. Enter a token to reconnect.', 401);
        }

        try {
            $token = app('encrypter')->decryptString($sealed);
        } catch (\Throwable) {
            $this->connections->update($tenantId, (string) $row['id'], [
                'status' => 'reauthorize',
                'status_message' => 'Stored Notion token could not be read. Re-enter it.',
            ]);

            throw new AtlassianNotionException('reauthorize', 'Stored Notion token could not be read. Re-enter it.', 401);
        }

        try {
            return $fn($this->notion->withToken($token));
        } catch (AtlassianNotionException $e) {
            if ($e->errorCode === 'reauthorize') {
                $this->connections->update($tenantId, (string) $row['id'], [
                    'status' => 'reauthorize',
                    'status_message' => 'Notion access was revoked or the token is no longer valid.',
                ]);
            }

            throw $e;
        }
    }

    /** @param array<string, mixed> $row @param array<string, string> $fieldMap */
    private function registerSource(string $tenantId, array $row, array $fieldMap, string $actor): void
    {
        $id = (string) $row['id'];
        $sourceKey = NotionSource::sourceKey($id);
        $now = gmdate('Y-m-d H:i:s');
        $payload = [
            'display_name' => mb_substr('Notion · '.($row['workspace_name'] ?? 'workspace'), 0, 255),
            'source_type' => 'dataset',
            'config' => json_encode([
                'dataset' => NotionSource::datasetName($id),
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
