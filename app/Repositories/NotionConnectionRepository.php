<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/**
 * hpbrain_notion_connections. Tenant id is in every WHERE clause and is unique:
 * at most one Notion integration connection per tenant.
 */
final class NotionConnectionRepository extends BaseRepository
{
    protected function table(): string
    {
        return 'hpbrain_notion_connections';
    }

    protected function jsonColumns(): array
    {
        return ['scope_json'];
    }

    /** @return array<string, mixed>|null */
    public function forTenant(string $tenantId): ?array
    {
        $row = $this->scoped($tenantId)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    /** @param array<string, mixed> $data */
    public function create(string $tenantId, array $data): array
    {
        $now = $this->now();

        DB::table($this->table())->insert([
            'id' => $this->newId(),
            'tenant_id' => $tenantId,
            'workspace_id' => $data['workspace_id'] ?? null,
            'workspace_name' => $data['workspace_name'] ?? null,
            'account_name' => $data['account_name'] ?? null,
            'token_encrypted' => $data['token_encrypted'],
            'status' => 'connected',
            'created_by' => substr((string) $data['created_by'], 0, 64),
            'created_date' => $now,
            'updated_date' => $now,
        ]);

        return $this->forTenant($tenantId) ?? [];
    }

    /** @param array<string, mixed> $fields */
    public function update(string $tenantId, string $id, array $fields): ?array
    {
        if (array_key_exists('scope_json', $fields) && ! is_string($fields['scope_json']) && $fields['scope_json'] !== null) {
            $fields['scope_json'] = json_encode($fields['scope_json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $fields['updated_date'] = $this->now();
        $this->scoped($tenantId)->where('id', $id)->update($fields);
        $row = $this->scoped($tenantId)->where('id', $id)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    /** Atomically claims a sync run (stale after 30 minutes). */
    public function claimSync(string $tenantId, string $id): bool
    {
        $stale = gmdate('Y-m-d H:i:s', time() - 1800);

        return $this->scoped($tenantId)->where('id', $id)
            ->where(fn ($q) => $q->whereNull('last_sync_status')->orWhere('last_sync_status', '!=', 'running')->orWhere('updated_date', '<', $stale))
            ->update(['last_sync_status' => 'running', 'last_sync_message' => null, 'updated_date' => $this->now()]) === 1;
    }

    public function delete(string $tenantId, string $id): void
    {
        $this->scoped($tenantId)->where('id', $id)->delete();
    }
}
