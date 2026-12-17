<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/**
 * hpbrain_analytics_connections repository.
 *
 * Every query is scoped to $tenantId via BaseRepository::scoped() so cross-tenant
 * reads and mutations are structurally impossible (foreign ids return null / 404).
 */
final class AnalyticsConnectionRepository extends BaseRepository
{
    private const JSON = ['config_json', 'checkpoint_json'];

    protected function table(): string
    {
        return 'hpbrain_analytics_connections';
    }

    protected function jsonColumns(): array
    {
        return self::JSON;
    }

    /** @return array<int, array<string, mixed>> */
    public function listForService(string $tenantId, string $service): array
    {
        return $this->scoped($tenantId)
            ->where('service', $service)
            ->orderBy('name')
            ->get()
            ->map(fn ($r) => $this->hydrate((array) $r))
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    public function listAll(string $tenantId): array
    {
        return $this->scoped($tenantId)
            ->orderBy('service')
            ->orderBy('name')
            ->get()
            ->map(fn ($r) => $this->hydrate((array) $r))
            ->all();
    }

    /** @return array<string, mixed>|null */
    public function find(string $tenantId, string $service, string $id): ?array
    {
        $row = $this->scoped($tenantId)
            ->where('service', $service)
            ->where('id', $id)
            ->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    /** @return array<string, mixed>|null */
    public function findById(string $tenantId, string $id): ?array
    {
        $row = $this->scoped($tenantId)->where('id', $id)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    public function nameTaken(string $tenantId, string $service, string $name, ?string $exceptId = null): bool
    {
        $q = $this->scoped($tenantId)->where('service', $service)->where('name', $name);

        if ($exceptId !== null) {
            $q->where('id', '!=', $exceptId);
        }

        return $q->exists();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function create(string $tenantId, array $data): array
    {
        $id = $this->newId();
        $now = $this->now();

        DB::table($this->table())->insert($this->encode($data) + [
            'id' => $id,
            'tenant_id' => $tenantId,
            'created_date' => $now,
            'updated_date' => $now,
        ]);

        return $this->findById($tenantId, $id) ?? [];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>|null
     */
    public function update(string $tenantId, string $id, array $fields): ?array
    {
        $fields = $this->encode($fields);
        $fields['updated_date'] = $this->now();
        $this->scoped($tenantId)->where('id', $id)->update($fields);

        return $this->findById($tenantId, $id);
    }

    public function delete(string $tenantId, string $service, string $id): void
    {
        $this->scoped($tenantId)->where('service', $service)->where('id', $id)->delete();
    }

    /**
     * Atomically claim a sync slot for one connection; returns false if a sync is
     * currently active (stale after 30 minutes).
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
                'status' => 'syncing',
                'last_sync_message' => null,
                'updated_date' => $this->now(),
            ]) === 1;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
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
