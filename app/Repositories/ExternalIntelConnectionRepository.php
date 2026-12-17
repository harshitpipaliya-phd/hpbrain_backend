<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/**
 * hpbrain_ext_connections repository.
 *
 * Every query is scoped to $tenantId via BaseRepository::scoped().
 * At most one row exists per (tenant_id, service).
 */
final class ExternalIntelConnectionRepository extends BaseRepository
{
    private const JSON = ['config_json', 'etag_cache_json', 'checkpoint_json'];

    protected function table(): string
    {
        return 'hpbrain_ext_connections';
    }

    protected function jsonColumns(): array
    {
        return self::JSON;
    }

    /** @return array<int, array<string, mixed>> */
    public function listForTenant(string $tenantId): array
    {
        return $this->scoped($tenantId)
            ->orderBy('service')
            ->get()
            ->map(fn ($r) => $this->hydrate((array) $r))
            ->all();
    }

    /** @return array<string, mixed>|null */
    public function forTenantService(string $tenantId, string $service): ?array
    {
        $row = $this->scoped($tenantId)->where('service', $service)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    /** @return array<string, mixed>|null */
    public function find(string $tenantId, string $id): ?array
    {
        $row = $this->scoped($tenantId)->where('id', $id)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    /**
     * Inserts or updates the tenant's row for $service.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function upsert(string $tenantId, string $service, array $fields, string $actor): array
    {
        $existing = $this->forTenantService($tenantId, $service);
        $now = $this->now();
        $encoded = $this->encode($fields);

        if ($existing !== null) {
            $encoded['updated_date'] = $now;
            $this->scoped($tenantId)->where('id', (string) $existing['id'])->update($encoded);

            return $this->find($tenantId, (string) $existing['id']) ?? $existing;
        }

        $id = $this->newId();
        DB::table($this->table())->insert($encoded + [
            'id' => $id,
            'tenant_id' => $tenantId,
            'service' => $service,
            'created_by' => substr($actor, 0, 64),
            'created_date' => $now,
            'updated_date' => $now,
        ]);

        return $this->find($tenantId, $id) ?? [];
    }

    /** @param array<string, mixed> $fields @return array<string, mixed>|null */
    public function update(string $tenantId, string $id, array $fields): ?array
    {
        $encoded = $this->encode($fields);
        $encoded['updated_date'] = $this->now();
        $this->scoped($tenantId)->where('id', $id)->update($encoded);

        return $this->find($tenantId, $id);
    }

    public function deleteByService(string $tenantId, string $service): void
    {
        $this->scoped($tenantId)->where('service', $service)->delete();
    }

    /**
     * Atomically claims a sync slot for one connection; returns false if already running
     * (stale lock expires after 30 minutes).
     */
    public function claimSync(string $tenantId, string $id): bool
    {
        $stale = gmdate('Y-m-d H:i:s', time() - 1800);

        return $this->scoped($tenantId)
            ->where('id', $id)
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
