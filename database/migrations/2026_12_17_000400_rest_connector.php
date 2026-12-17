<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Generic REST API connector + inbound webhook — two NEW Brain-owned tables.
 *
 * hpbrain_rest_connections  one row per configured REST source, per tenant (many allowed).
 *   auth_secret_encrypted / webhook_secret_encrypted are sealed with the
 *   application key and never returned by any API. Imported records land in
 *   hpbrain_operational_records through the existing IngestionService.
 * hpbrain_rest_sync_runs    one row per sync attempt.
 *
 * ADDITIVE AND GUARDED (CREATE TABLE IF NOT EXISTS). down() drops only these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_rest_connections (
  id                        VARCHAR(36) PRIMARY KEY,
  tenant_id                 VARCHAR(36) NOT NULL,
  name                      VARCHAR(150) NOT NULL,
  base_url                  VARCHAR(500) NOT NULL,
  auth_type                 VARCHAR(20) NOT NULL DEFAULT \'none\',
  auth_secret_encrypted     TEXT NULL,
  auth_header_name          VARCHAR(100) NULL,
  request_path              VARCHAR(500) NOT NULL DEFAULT \'/\',
  query_params_json         TEXT NULL,
  records_path              VARCHAR(200) NOT NULL DEFAULT \'\',
  id_field                  VARCHAR(100) NOT NULL,
  updated_field             VARCHAR(100) NULL,
  pagination_type           VARCHAR(12) NOT NULL DEFAULT \'none\',
  pagination_params_json    TEXT NULL,
  field_map_json            TEXT NULL,
  webhook_secret_encrypted  TEXT NULL,
  webhook_enabled           TINYINT(1) NOT NULL DEFAULT 0,
  status                    VARCHAR(24) NOT NULL DEFAULT \'untested\',
  status_message            VARCHAR(500) NULL,
  last_sync_at              DATETIME NULL,
  last_sync_status          VARCHAR(24) NULL,
  last_sync_message         VARCHAR(500) NULL,
  record_count              INT NOT NULL DEFAULT 0,
  checkpoint_json           TEXT NULL,
  created_by                VARCHAR(64) NOT NULL,
  created_date              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_date              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT rest_connections_tenant_name_unique UNIQUE (tenant_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

        DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_rest_sync_runs (
  id                VARCHAR(36) PRIMARY KEY,
  tenant_id         VARCHAR(36) NOT NULL,
  connection_id     VARCHAR(36) NOT NULL,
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

        $this->index('hpbrain_rest_connections', 'idx_rest_conn_tenant', 'tenant_id');
        $this->index('hpbrain_rest_sync_runs', 'idx_rest_sync_conn', 'tenant_id, connection_id, created_date');
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_rest_sync_runs');
        Schema::dropIfExists('hpbrain_rest_connections');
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
