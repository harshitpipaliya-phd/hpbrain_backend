<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/**
 * hpbrain_hr_connections repository.
 *
 * Every query goes through scoped($tenantId), enforcing tenant isolation
 * at the persistence boundary. One connection per (tenant_id, service).
 */
final class HrIdentityConnectionRepository extends BaseRepository
{
    private const JSON = ['scope_json', 'field_map_json'];

    protected function table(): string
    {
        return 'hpbrain_hr_connections';
    }

    protected function jsonColumns(): array
    {
        return self::JSON;
    }

    /** @return array<int, array<string, mixed>> */
    public function forTenant(string $tenantId): array
    {
        return $this->scoped($tenantId)
            ->orderBy('service')
            ->get()
            ->map(fn ($r) => $this->hydrate((array) $r))
            ->all();
    }

    public function forService(string $tenantId, string $service): ?array
    {
        $row = $this->scoped($tenantId)->where('service', $service)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    public function find(string $tenantId, string $id): ?array
    {
        $row = $this->scoped($tenantId)->where('id', $id)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    /** @param array<string, mixed> $data */
    public function create(string $tenantId, string $service, array $data): array
    {
        $id = $this->newId();
        $now = $this->now();

        DB::table($this->table())->insert($this->encode($data) + [
            'id' => $id,
            'tenant_id' => $tenantId,
            'service' => $service,
            'created_date' => $now,
            'updated_date' => $now,
        ]);

        return $this->find($tenantId, $id) ?? [];
    }

    /** @param array<string, mixed> $fields */
    public function update(string $tenantId, string $id, array $fields): ?array
    {
        $fields = $this->encode($fields);
        $fields['updated_date'] = $this->now();
        $this->scoped($tenantId)->where('id', $id)->update($fields);

        return $this->find($tenantId, $id);
    }

    public function deleteForService(string $tenantId, string $service): void
    {
        $this->scoped($tenantId)->where('service', $service)->delete();
    }

    /**
     * Atomically marks a sync as running; returns false if one is already active
     * (stale after 30 minutes).
     */
    public function claimSync(string $tenantId, string $id): bool
    {
        $stale = gmdate('Y-m-d H:i:s', time() - 1800);

        return $this->scoped($tenantId)->where('id', $id)
            ->where(fn ($q) => $q
                ->whereNull('last_sync_status')
                ->orWhere('last_sync_status', '!=', 'running')
                ->orWhere('updated_date', '<', $stale))
            ->update([
                'last_sync_status' => 'running',
                'last_sync_message' => null,
                'updated_date' => $this->now(),
            ]) === 1;
    }

    /** @param array<string, mixed> $fields @return array<string, mixed> */
    private function encode(array $fields): array
    {
        foreach (self::JSON as $col) {
            if (array_key_exists($col, $fields) && ! is_string($fields[$col]) && $fields[$col] !== null) {
                $fields[$col] = json_encode($fields[$col], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        return $fields;
    }
}
