<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** hpbrain_ms_settings: one Entra ID app registration per tenant, secret sealed. Tenant id is the primary key. */
final class MicrosoftSettingsRepository extends BaseRepository
{
    protected function table(): string
    {
        return 'hpbrain_ms_settings';
    }

    public function available(): bool
    {
        return Schema::hasTable($this->table());
    }

    /** @return array{client_id: string, client_secret_encrypted: string, directory: string}|null */
    public function find(string $tenantId): ?array
    {
        if (! $this->available()) {
            return null;
        }

        $row = $this->scoped($tenantId)->first();

        return $row ? [
            'client_id' => (string) $row->client_id,
            'client_secret_encrypted' => (string) $row->client_secret_encrypted,
            'directory' => (string) ($row->directory ?: 'organizations'),
        ] : null;
    }

    public function save(string $tenantId, string $clientId, string $sealedSecret, string $directory, string $actor): void
    {
        $now = $this->now();

        if ($this->scoped($tenantId)->exists()) {
            $this->scoped($tenantId)->update([
                'client_id' => $clientId, 'client_secret_encrypted' => $sealedSecret, 'directory' => $directory,
                'updated_by' => substr($actor, 0, 64), 'updated_date' => $now,
            ]);

            return;
        }

        DB::table($this->table())->insert([
            'tenant_id' => $tenantId, 'client_id' => $clientId, 'client_secret_encrypted' => $sealedSecret, 'directory' => $directory,
            'updated_by' => substr($actor, 0, 64), 'created_date' => $now, 'updated_date' => $now,
        ]);
    }

    public function clear(string $tenantId): void
    {
        if ($this->available()) {
            $this->scoped($tenantId)->delete();
        }
    }
}
