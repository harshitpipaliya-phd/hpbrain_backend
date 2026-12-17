<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/**
 * hpbrain_clg_connections. Every method scopes queries to $tenantId except findAnyTenant(),
 * which is strictly for the unauthenticated HMAC-signed OpenLineage webhook receiver.
 */
final class ClgConnectionRepository extends BaseRepository
{
    private const JSON = ['config_json', 'checkpoint_json'];

    protected function table(): string
    {
        return 'hpbrain_clg_connections';
    }

    protected function jsonColumns(): array
    {
        return self::JSON;
    }

    /**
     * @param  array<int, string>|null  $services
     * @return array<int, array<string, mixed>>
     */
    public function list(string $tenantId, ?string $service = null, ?array $services = null): array
    {
        $q = $this->scoped($tenantId);

        if ($service !== null) {
            $q->where('service', $service);
        } elseif ($services !== null && $services !== []) {
            $q->whereIn('service', $services);
        }

        return $q->orderBy('service')->orderBy('name')->get()->map(fn ($r) => $this->hydrate((array) $r))->all();
    }

    /** @return array<string, mixed>|null */
    public function find(string $tenantId, string $id): ?array
    {
        $row = $this->scoped($tenantId)->where('id', $id)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    /**
     * Public OpenLineage webhook receiver has no JWT: it looks up the row by id alone
     * and derives the tenant strictly from the stored connection row.
     *
     * @return array<string, mixed>|null
     */
    public function findAnyTenant(string $id): ?array
    {
        $row = DB::table($this->table())->where('id', $id)->first();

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

        return $this->find($tenantId, $id) ?? [];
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

        return $this->find($tenantId, $id);
    }

    public function delete(string $tenantId, string $id): void
    {
        $this->scoped($tenantId)->where('id', $id)->delete();
    }

    /** Atomically marks a sync as running; returns false if one is already active (stale after 30 minutes). */
    public function claimSync(string $tenantId, string $id): bool
    {
        $stale = gmdate('Y-m-d H:i:s', time() - 1800);

        return $this->scoped($tenantId)->where('id', $id)
            ->where(fn ($q) => $q->whereNull('last_sync_status')->orWhere('last_sync_status', '!=', 'running')->orWhere('updated_date', '<', $stale))
            ->update(['last_sync_status' => 'running', 'last_sync_message' => null, 'updated_date' => $this->now()]) === 1;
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
