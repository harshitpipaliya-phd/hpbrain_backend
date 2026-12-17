<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Enterprise System Connectors (SAP OData, Odoo JSON-RPC, ServiceNow Table API).
 *
 * hpbrain_esys_connections  one row per configured external system connection, per tenant (many allowed).
 *   secret_encrypted is sealed with the application key and never returned by any API.
 *   Imported records land in hpbrain_operational_records through IngestionService.
 * hpbrain_esys_sync_runs    one row per sync attempt.
 *
 * ADDITIVE AND GUARDED (Schema::hasTable + CREATE TABLE IF NOT EXISTS). down() drops only these 2 tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hpbrain_esys_connections')) {
            DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_esys_connections (
  id                  VARCHAR(36) PRIMARY KEY,
  tenant_id           VARCHAR(36) NOT NULL,
  service             VARCHAR(24) NOT NULL,
  name                VARCHAR(150) NOT NULL,
  base_url            VARCHAR(500) NOT NULL,
  auth_type           VARCHAR(24) NOT NULL DEFAULT \'basic\',
  auth_header_name    VARCHAR(100) NULL,
  username            VARCHAR(150) NULL,
  secret_encrypted    TEXT NULL,
  config_json         TEXT NULL,
  checkpoint_json     TEXT NULL,
  status              VARCHAR(24) NOT NULL DEFAULT \'untested\',
  status_message      VARCHAR(500) NULL,
  last_sync_at        DATETIME NULL,
  last_sync_status    VARCHAR(24) NULL,
  last_sync_message   VARCHAR(500) NULL,
  record_count        INT NOT NULL DEFAULT 0,
  created_by          VARCHAR(64) NOT NULL,
  created_date        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_date        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT esys_connections_tenant_service_name_unique UNIQUE (tenant_id, service, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

            $this->index('hpbrain_esys_connections', 'idx_esys_conn_tenant_service', 'tenant_id, service');
        }

        if (! Schema::hasTable('hpbrain_esys_sync_runs')) {
            DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_esys_sync_runs (
  id                VARCHAR(36) PRIMARY KEY,
  tenant_id         VARCHAR(36) NOT NULL,
  connection_id     VARCHAR(36) NOT NULL,
  service           VARCHAR(24) NOT NULL,
  trigger_type      VARCHAR(16) NOT NULL DEFAULT \'manual\',
  status            VARCHAR(24) NOT NULL DEFAULT \'queued\',
  records_read      INT NOT NULL DEFAULT 0,
  records_imported  INT NOT NULL DEFAULT 0,
  records_updated   INT NOT NULL DEFAULT 0,
  records_skipped   INT NOT NULL DEFAULT 0,
  error_count       INT NOT NULL DEFAULT 0,
  error_message     VARCHAR(1000) NULL,
  started_at        DATETIME NULL,
  finished_at       DATETIME NULL,
  duration_ms       INT NULL,
  started_by        VARCHAR(64) NOT NULL,
  created_date      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

            $this->index('hpbrain_esys_sync_runs', 'idx_esys_sync_conn', 'tenant_id, connection_id, created_date');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_esys_sync_runs');
        Schema::dropIfExists('hpbrain_esys_connections');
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
