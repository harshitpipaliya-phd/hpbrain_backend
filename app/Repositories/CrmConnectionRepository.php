<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/**
 * hpbrain_crm_connections: at most one connection per (tenant, service) for Salesforce, HubSpot, or Zoho CRM.
 * Every query is scoped by tenant_id via BaseRepository::scoped().
 */
final class CrmConnectionRepository extends BaseRepository
{
    protected function table(): string
    {
        return 'hpbrain_crm_connections';
    }

    protected function jsonColumns(): array
    {
        return ['scope_json'];
    }

    /** @return array<int, array<string, mixed>> */
    public function forTenant(string $tenantId): array
    {
        return $this->scoped($tenantId)->get()->map(fn ($r) => $this->hydrate((array) $r))->all();
    }

    /** @return array<string, mixed>|null */
    public function forService(string $tenantId, string $service): ?array
    {
        $row = $this->scoped($tenantId)->where('service', $service)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    /** @param array<string, mixed> $data */
    public function create(string $tenantId, string $service, array $data): array
    {
        $now = $this->now();

        DB::table($this->table())->insert([
            'id' => $this->newId(),
            'tenant_id' => $tenantId,
            'service' => $service,
            'instance_url' => $data['instance_url'] ?? null,
            'account_name' => $data['account_name'] ?? null,
            'account_email' => $data['account_email'] ?? null,
            'refresh_token_encrypted' => $data['refresh_token_encrypted'],
            'status' => 'connected',
            'created_by' => substr((string) $data['created_by'], 0, 64),
            'created_date' => $now,
            'updated_date' => $now,
        ]);

        return $this->forService($tenantId, $service) ?? [];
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

    /**
     * Atomically claims the right to run a sync: succeeds only if no sync is 'running'
     * (or the last one is older than 30 minutes, i.e. a crashed worker).
     */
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
