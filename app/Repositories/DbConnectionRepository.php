<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/**
 * hpbrain_db_connections. Every method takes the tenant id and puts it in the
 * WHERE clause (BaseRepository::scoped), so a connection id belonging to
 * another tenant is simply "not found" — the id alone never grants access.
 */
final class DbConnectionRepository extends BaseRepository
{
    protected function table(): string
    {
        return 'hpbrain_db_connections';
    }

    protected function jsonColumns(): array
    {
        return ['options', 'mapping', 'sync_state', 'schema_snapshot'];
    }

    /** @return array<int, array<string, mixed>> */
    public function list(string $tenantId): array
    {
        return $this->scoped($tenantId)->where('is_active', 1)->orderBy('name')->get()
            ->map(fn ($r) => $this->hydrate((array) $r))->all();
    }

    /** @return array<int, array<string, mixed>> across tenants, for the scheduler only */
    public function dueForSync(): array
    {
        return DB::table($this->table())->where('is_active', 1)->where('sync_enabled', 1)
            ->where('mapping_status', 'approved')->get()->map(fn ($r) => $this->hydrate((array) $r))->all();
    }

    public function find(string $tenantId, string $id): ?array
    {
        $row = $this->scoped($tenantId)->where('id', $id)->where('is_active', 1)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    public function nameTaken(string $tenantId, string $name, ?string $exceptId = null): bool
    {
        $q = $this->scoped($tenantId)->where('name', $name)->where('is_active', 1);

        if ($exceptId !== null) {
            $q->where('id', '!=', $exceptId);
        }

        return $q->exists();
    }

    /** @param array<string, mixed> $data */
    public function create(string $tenantId, array $data): array
    {
        $id = $this->newId();
        $now = $this->now();

        DB::table($this->table())->insert([
            'id'               => $id,
            'tenant_id'        => $tenantId,
            'name'             => $data['name'],
            'driver'           => $data['driver'],
            'host'             => $data['host'],
            'port'             => $data['port'],
            'database_name'    => $data['database_name'],
            'schema_name'      => $data['schema_name'],
            'username_hint'    => $data['username_hint'],
            'secret_encrypted' => $data['secret_encrypted'],
            'options'          => json_encode($data['options'] ?? []),
            'status'           => $data['status'] ?? 'untested',
            'status_message'   => $data['status_message'] ?? null,
            'created_by'       => substr((string) $data['created_by'], 0, 64),
            'created_date'     => $now,
            'updated_date'     => $now,
        ]);

        return $this->find($tenantId, $id);
    }

    /** @param array<string, mixed> $fields */
    public function update(string $tenantId, string $id, array $fields): ?array
    {
        foreach (['options', 'mapping', 'sync_state', 'schema_snapshot'] as $json) {
            if (array_key_exists($json, $fields) && ! is_string($fields[$json]) && $fields[$json] !== null) {
                $fields[$json] = json_encode($fields[$json], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        $fields['updated_date'] = $this->now();
        $this->scoped($tenantId)->where('id', $id)->update($fields);

        return $this->find($tenantId, $id);
    }
}
