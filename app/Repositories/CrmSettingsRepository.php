<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * hpbrain_crm_settings: one OAuth app registration per (tenant, service), secret sealed.
 */
final class CrmSettingsRepository extends BaseRepository
{
    protected function table(): string
    {
        return 'hpbrain_crm_settings';
    }

    protected function jsonColumns(): array
    {
        return ['options_json'];
    }

    public function available(): bool
    {
        return Schema::hasTable($this->table());
    }

    /** @return array{client_id: string, client_secret_encrypted: string, options: array<string, mixed>}|null */
    public function find(string $tenantId, string $service): ?array
    {
        if (! $this->available()) {
            return null;
        }

        $row = $this->scoped($tenantId)->where('service', $service)->first();

        if (! $row) {
            return null;
        }

        $hydrated = $this->hydrate((array) $row);

        return [
            'client_id' => (string) $hydrated['client_id'],
            'client_secret_encrypted' => (string) $hydrated['client_secret_encrypted'],
            'options' => is_array($hydrated['options_json'] ?? null) ? $hydrated['options_json'] : [],
        ];
    }

    /** @return array<string, array{client_id: string, client_secret_encrypted: string, options: array<string, mixed>}> */
    public function allForTenant(string $tenantId): array
    {
        if (! $this->available()) {
            return [];
        }

        $out = [];

        foreach ($this->scoped($tenantId)->get() as $row) {
            $hydrated = $this->hydrate((array) $row);
            $out[(string) $hydrated['service']] = [
                'client_id' => (string) $hydrated['client_id'],
                'client_secret_encrypted' => (string) $hydrated['client_secret_encrypted'],
                'options' => is_array($hydrated['options_json'] ?? null) ? $hydrated['options_json'] : [],
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $options */
    public function save(string $tenantId, string $service, string $clientId, string $sealedSecret, array $options, string $actor): void
    {
        $now = $this->now();
        $encodedOptions = json_encode($options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        if ($this->scoped($tenantId)->where('service', $service)->exists()) {
            $this->scoped($tenantId)->where('service', $service)->update([
                'client_id' => $clientId,
                'client_secret_encrypted' => $sealedSecret,
                'options_json' => $encodedOptions,
                'updated_by' => substr($actor, 0, 64),
                'updated_date' => $now,
            ]);

            return;
        }

        DB::table($this->table())->insert([
            'tenant_id' => $tenantId,
            'service' => $service,
            'client_id' => $clientId,
            'client_secret_encrypted' => $sealedSecret,
            'options_json' => $encodedOptions,
            'updated_by' => substr($actor, 0, 64),
            'created_date' => $now,
            'updated_date' => $now,
        ]);
    }

    public function clear(string $tenantId, string $service): void
    {
        if ($this->available()) {
            $this->scoped($tenantId)->where('service', $service)->delete();
        }
    }
}
