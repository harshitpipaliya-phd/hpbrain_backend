<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Group 5: HR & Identity Connectors (Workday, Darwinbox, Okta, Microsoft Entra ID).
 *
 * hpbrain_hr_connections: one row per (tenant_id, service).
 *   - secret_encrypted holds sealed credentials / tokens (encrypted with Laravel Encrypter).
 *   - sync_state_encrypted holds sealed incremental cursors / watermarks.
 *   - Strictly minimal organizational directory fields only; PII (emails, phones,
 *     compensation, SSN/national IDs, passwords) is never ingested or stored.
 *
 * ADDITIVE AND GUARDED (Schema::hasTable + CREATE TABLE IF NOT EXISTS).
 * down() drops ONLY hpbrain_hr_connections; ingested records remain.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hpbrain_hr_connections')) {
            DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_hr_connections (
  id                   VARCHAR(36) PRIMARY KEY,
  tenant_id            VARCHAR(36) NOT NULL,
  service              VARCHAR(24) NOT NULL,
  base_url             VARCHAR(500) NULL,
  auth_type            VARCHAR(24) NOT NULL DEFAULT \'bearer\',
  username_or_key      VARCHAR(255) NULL,
  secret_encrypted     LONGTEXT NULL,
  account_name         VARCHAR(255) NULL,
  scope_json           TEXT NULL,
  field_map_json       TEXT NULL,
  sync_state_encrypted LONGTEXT NULL,
  status               VARCHAR(24) NOT NULL DEFAULT \'untested\',
  status_message       VARCHAR(500) NULL,
  last_sync_at         DATETIME NULL,
  last_sync_status     VARCHAR(24) NULL,
  last_sync_message    VARCHAR(500) NULL,
  record_count         INT NOT NULL DEFAULT 0,
  created_by           VARCHAR(64) NOT NULL,
  created_date         TIMESTAMP NULL,
  updated_date         TIMESTAMP NULL,
  UNIQUE KEY uq_hr_tenant_service (tenant_id, service)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

            $this->index('hpbrain_hr_connections', 'idx_hr_conn_tenant', 'tenant_id');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_hr_connections');
    }

    private function index(string $table, string $name, string $columns): void
    {
        $exists = DB::selectOne(
            'SELECT 1 AS present FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
            [$table, $name],
        );

        if ($exists === null) {
            DB::unprepared("CREATE INDEX {$name} ON {$table} ({$columns})");
        }
    }
};
