<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catalog, Lineage & Code Connectors (Atlan, OpenMetadata, dbt Cloud, OpenLineage, GitHub).
 *
 * hpbrain_clg_connections  many connections per tenant across the 5 services.
 *   secret_encrypted / webhook_secret_encrypted are sealed with the application key and
 *   never returned by any API. Metadata and excerpts flow into hpbrain_operational_records
 *   through the existing IngestionService.
 *
 * ADDITIVE AND GUARDED (Schema::hasTable). down() drops only this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hpbrain_clg_connections')) {
            DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_clg_connections (
  id                        VARCHAR(36) PRIMARY KEY,
  tenant_id                 VARCHAR(36) NOT NULL,
  service                   VARCHAR(24) NOT NULL,
  name                      VARCHAR(150) NOT NULL,
  base_url                  VARCHAR(500) NULL,
  secret_encrypted          TEXT NULL,
  webhook_secret_encrypted  TEXT NULL,
  webhook_enabled           TINYINT(1) NOT NULL DEFAULT 0,
  config_json               TEXT NULL,
  checkpoint_json           TEXT NULL,
  status                    VARCHAR(24) NOT NULL DEFAULT \'untested\',
  status_message            VARCHAR(500) NULL,
  last_sync_at              DATETIME NULL,
  last_sync_status          VARCHAR(24) NULL,
  last_sync_message         VARCHAR(500) NULL,
  record_count              INT NOT NULL DEFAULT 0,
  created_by                VARCHAR(64) NOT NULL,
  created_date              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_date              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT clg_connections_tenant_service_name_unique UNIQUE (tenant_id, service, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

            $this->index('hpbrain_clg_connections', 'idx_clg_conn_tenant_service', 'tenant_id, service');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_clg_connections');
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
