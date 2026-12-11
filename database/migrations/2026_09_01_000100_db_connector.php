<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Universal SQL Database Connector — two NEW Brain-owned tables. Nothing that
 * already exists is altered, and no ERP table is touched.
 *
 * hpbrain_db_connections  one row per configured external database, per tenant.
 *   secret_encrypted holds the username+password sealed with the application
 *   key (Laravel Encrypter, AES-256-CBC + HMAC). It is never returned by any
 *   API. `mapping` is the Organization Data Mapping (which source organization,
 *   which tables, which scope column per table); `mapping_hash` + `approved_*`
 *   record that a human approved exactly that mapping.
 *
 * hpbrain_db_sync_runs    one row per sync attempt: counts, errors, duration.
 *   Ingested rows themselves land in hpbrain_operational_records through the
 *   existing IngestionService, so there is no second intelligence pipeline.
 *
 * ADDITIVE AND GUARDED: CREATE TABLE IF NOT EXISTS, so a re-run is a no-op.
 * down() drops only these two tables; ingested records stay (provenance must
 * outlive the configuration that produced it).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_db_connections (
  id                 VARCHAR(36) PRIMARY KEY,
  tenant_id          VARCHAR(36) NOT NULL,
  name               VARCHAR(150) NOT NULL,
  driver             VARCHAR(20) NOT NULL,
  host               VARCHAR(255) NULL,
  port               INT NULL,
  database_name      VARCHAR(255) NOT NULL,
  schema_name        VARCHAR(128) NULL,
  username_hint      VARCHAR(32) NULL,
  secret_encrypted   TEXT NULL,
  options            JSON NULL,
  status             VARCHAR(24) NOT NULL DEFAULT \'untested\',
  status_message     VARCHAR(500) NULL,
  last_tested_at     DATETIME NULL,
  schema_snapshot    LONGTEXT NULL,
  schema_fingerprint CHAR(64) NULL,
  schema_discovered_at DATETIME NULL,
  mapping            LONGTEXT NULL,
  mapping_status     VARCHAR(24) NOT NULL DEFAULT \'none\',
  mapping_hash       CHAR(64) NULL,
  approved_by        VARCHAR(64) NULL,
  approved_at        DATETIME NULL,
  sync_state         LONGTEXT NULL,
  sync_enabled       TINYINT(1) NOT NULL DEFAULT 0,
  last_sync_at       DATETIME NULL,
  last_sync_status   VARCHAR(24) NULL,
  is_active          TINYINT(1) NOT NULL DEFAULT 1,
  created_by         VARCHAR(64) NOT NULL,
  created_date       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_date       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT db_connections_tenant_name_unique UNIQUE (tenant_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

        DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_db_sync_runs (
  id                VARCHAR(36) PRIMARY KEY,
  tenant_id         VARCHAR(36) NOT NULL,
  connection_id     VARCHAR(36) NOT NULL,
  trigger_type      VARCHAR(16) NOT NULL DEFAULT \'manual\',
  status            VARCHAR(24) NOT NULL DEFAULT \'queued\',
  source_org_label  VARCHAR(255) NULL,
  source_org_value  VARCHAR(191) NULL,
  tables_detail     LONGTEXT NULL,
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

        $this->index('hpbrain_db_connections', 'idx_db_conn_tenant', 'tenant_id, is_active');
        $this->index('hpbrain_db_sync_runs', 'idx_db_sync_conn', 'tenant_id, connection_id, created_date');
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_db_sync_runs');
        Schema::dropIfExists('hpbrain_db_connections');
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
