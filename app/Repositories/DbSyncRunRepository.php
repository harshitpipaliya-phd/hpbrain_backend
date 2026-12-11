<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

final class DbSyncRunRepository extends BaseRepository
{
    protected function table(): string
    {
        return 'hpbrain_db_sync_runs';
    }

    protected function jsonColumns(): array
    {
        return ['tables_detail'];
    }

    /** @param array<string, mixed> $data */
    public function create(string $tenantId, string $connectionId, array $data): array
    {
        $id = $this->newId();

        DB::table($this->table())->insert([
            'id'               => $id,
            'tenant_id'        => $tenantId,
            'connection_id'    => $connectionId,
            'trigger_type'     => $data['trigger_type'] ?? 'manual',
            'status'           => $data['status'] ?? 'queued',
            'source_org_label' => $data['source_org_label'] ?? null,
            'source_org_value' => $data['source_org_value'] ?? null,
            'started_by'       => substr((string) ($data['started_by'] ?? 'system'), 0, 64),
            'created_date'     => $this->now(),
        ]);

        return $this->find($tenantId, $id);
    }

    public function find(string $tenantId, string $id): ?array
    {
        $row = $this->scoped($tenantId)->where('id', $id)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    /** @return array<int, array<string, mixed>> */
    public function history(string $tenantId, string $connectionId, int $limit = 50): array
    {
        return $this->scoped($tenantId)->where('connection_id', $connectionId)
            ->orderByDesc('created_date')->orderByDesc('id')->limit(min($limit, 200))->get()
            ->map(fn ($r) => $this->hydrate((array) $r))->all();
    }

    /** @param array<string, mixed> $fields */
    public function update(string $tenantId, string $id, array $fields): void
    {
        if (isset($fields['tables_detail']) && ! is_string($fields['tables_detail'])) {
            $fields['tables_detail'] = json_encode($fields['tables_detail'], JSON_UNESCAPED_UNICODE);
        }

        $this->scoped($tenantId)->where('id', $id)->update($fields);
    }

    /** True when a run for this connection is already in flight (stops overlapping syncs). */
    public function hasActive(string $tenantId, string $connectionId): bool
    {
        return $this->scoped($tenantId)->where('connection_id', $connectionId)
            ->whereIn('status', ['queued', 'running'])
            ->where('created_date', '>', gmdate('Y-m-d H:i:s', time() - 7200))->exists();
    }
}
