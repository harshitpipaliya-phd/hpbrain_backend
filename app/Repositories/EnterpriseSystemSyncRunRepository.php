<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/** hpbrain_esys_sync_runs. Tenant-scoped sync run history. */
final class EnterpriseSystemSyncRunRepository extends BaseRepository
{
    protected function table(): string
    {
        return 'hpbrain_esys_sync_runs';
    }

    /** @return array<string, mixed> */
    public function create(string $tenantId, string $connectionId, string $service, string $trigger, string $actor): array
    {
        $id = $this->newId();

        DB::table($this->table())->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'connection_id' => $connectionId,
            'service' => $service,
            'trigger_type' => $trigger,
            'status' => 'queued',
            'started_by' => substr($actor, 0, 64),
            'created_date' => $this->now(),
        ]);

        return (array) $this->scoped($tenantId)->where('id', $id)->first();
    }

    /** @param array<string, mixed> $fields */
    public function update(string $tenantId, string $id, array $fields): void
    {
        $this->scoped($tenantId)->where('id', $id)->update($fields);
    }

    /** @return array<int, array<string, mixed>> */
    public function history(string $tenantId, string $connectionId, int $limit = 20): array
    {
        return $this->scoped($tenantId)
            ->where('connection_id', $connectionId)
            ->orderByDesc('created_date')
            ->limit(min($limit, 100))
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();
    }
}
