<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/**
 * hpbrain_drive_connections. Tenant id is in every WHERE clause, so a
 * connection id from another tenant is simply "not found".
 */
final class DriveConnectionRepository extends BaseRepository
{
    protected function table(): string
    {
        return 'hpbrain_drive_connections';
    }

    protected function jsonColumns(): array
    {
        return ['sync_state'];
    }

    /** @return array<string, mixed>|null a tenant has at most one active Drive link */
    public function forTenant(string $tenantId): ?array
    {
        $row = $this->scoped($tenantId)->where('is_active', 1)->orderByDesc('created_date')->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    /** @param array<string, mixed> $data */
    public function create(string $tenantId, array $data): array
    {
        $id = $this->newId();
        $now = $this->now();

        DB::table($this->table())->insert([
            'id' => $id, 'tenant_id' => $tenantId,
            'account_email' => $data['account_email'] ?? null,
            'secret_encrypted' => $data['secret_encrypted'],
            'status' => 'connected',
            'created_by' => substr((string) $data['created_by'], 0, 64),
            'created_date' => $now, 'updated_date' => $now,
        ]);

        return $this->forTenant($tenantId);
    }

    /** @param array<string, mixed> $fields */
    public function update(string $tenantId, string $id, array $fields): ?array
    {
        if (array_key_exists('sync_state', $fields) && ! is_string($fields['sync_state']) && $fields['sync_state'] !== null) {
            $fields['sync_state'] = json_encode($fields['sync_state'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $fields['updated_date'] = $this->now();
        $this->scoped($tenantId)->where('id', $id)->update($fields);
        $row = $this->scoped($tenantId)->where('id', $id)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }
}
