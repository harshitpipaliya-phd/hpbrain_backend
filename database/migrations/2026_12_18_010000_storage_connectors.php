<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Storage connectors (Amazon S3 and Local File System) — one NEW Brain-owned table.
 *
 * hpbrain_storage_connections: many connections per tenant across services ('s3' | 'localfs').
 *   secret_encrypted holds the sealed S3 secret_access_key (write-only, never returned);
 *   sync_state_encrypted holds sealed incremental checkpoints (LastModified+ETag for S3,
 *   mtime+size for LocalFS). Imported records land in hpbrain_operational_records through
 *   the existing IngestionService.
 *
 * ADDITIVE AND GUARDED (Schema::hasTable + CREATE TABLE IF NOT EXISTS).
 * down() drops only hpbrain_storage_connections.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hpbrain_storage_connections')) {
            DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_storage_connections (
  id                    VARCHAR(36) PRIMARY KEY,
  tenant_id             VARCHAR(36) NOT NULL,
  service               VARCHAR(20) NOT NULL,
  name                  VARCHAR(150) NOT NULL,
  config_json           TEXT NULL,
  secret_encrypted      TEXT NULL,
  sync_state_encrypted  LONGTEXT NULL,
  status                VARCHAR(24) NOT NULL DEFAULT \'untested\',
  status_message        VARCHAR(500) NULL,
  last_sync_at          DATETIME NULL,
  last_sync_status      VARCHAR(24) NULL,
  last_sync_message     VARCHAR(500) NULL,
  record_count          INT NOT NULL DEFAULT 0,
  created_by            VARCHAR(64) NOT NULL,
  created_date          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_date          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT storage_connections_tenant_service_name_unique UNIQUE (tenant_id, service, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        }

        $this->index('hpbrain_storage_connections', 'idx_storage_conn_tenant_service', 'tenant_id, service');
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_storage_connections');
    }

    private function index(string $table, string $name, string $columns): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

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
