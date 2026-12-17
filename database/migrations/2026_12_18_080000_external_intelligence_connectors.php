<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * External Intelligence Connectors (Google Search, Google News, World Bank,
 * data.gov.in, MCA via data.gov.in, RBI RSS, SEBI RSS).
 *
 * hpbrain_ext_connections: at most one connection row per (tenant_id, service).
 *   api_key_encrypted is sealed with the application key and never returned by any API.
 *   daily_quota_date / daily_quota_used enforce per-tenant daily query caps (gsearch).
 *   etag_cache_json caches ETag / Last-Modified headers per feed or query key.
 *   Imported records land in hpbrain_operational_records through IngestionService.
 *
 * ADDITIVE AND GUARDED (Schema::hasTable + CREATE TABLE IF NOT EXISTS).
 * down() drops only hpbrain_ext_connections.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hpbrain_ext_connections')) {
            DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_ext_connections (
  id                  VARCHAR(36) PRIMARY KEY,
  tenant_id           VARCHAR(36) NOT NULL,
  service             VARCHAR(24) NOT NULL,
  api_key_encrypted   TEXT NULL,
  config_json         TEXT NULL,
  daily_quota_date    VARCHAR(10) NULL,
  daily_quota_used    INT NOT NULL DEFAULT 0,
  etag_cache_json     TEXT NULL,
  checkpoint_json     TEXT NULL,
  status              VARCHAR(24) NOT NULL DEFAULT \'configured\',
  status_message      VARCHAR(500) NULL,
  last_sync_at        DATETIME NULL,
  last_sync_status    VARCHAR(24) NULL,
  last_sync_message   VARCHAR(500) NULL,
  record_count        INT NOT NULL DEFAULT 0,
  created_by          VARCHAR(64) NOT NULL,
  created_date        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_date        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT ext_connections_tenant_service_unique UNIQUE (tenant_id, service)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

            $this->index('hpbrain_ext_connections', 'idx_ext_conn_tenant_service', 'tenant_id, service');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_ext_connections');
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
