<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Group 6: Analytics Connectors (Snowflake, Google BigQuery, Power BI, Tableau).
 *
 * hpbrain_analytics_connections: many connections per tenant/service
 *   ('snowflake' | 'bigquery' | 'powerbi' | 'tableau').
 *   secret_encrypted holds sealed credentials (PAT/key-pair JSON, BigQuery service-account
 *   JSON key, Power BI OAuth client secret + tokens, Tableau PAT secret) encrypted with
 *   app('encrypter'). Write-only, never returned in any API response.
 *   Imported records/metadata land in hpbrain_operational_records through IngestionService.
 *
 * ADDITIVE AND GUARDED (Schema::hasTable + CREATE TABLE IF NOT EXISTS).
 * down() drops only hpbrain_analytics_connections.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hpbrain_analytics_connections')) {
            DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_analytics_connections (
  id                 VARCHAR(36) PRIMARY KEY,
  tenant_id          VARCHAR(36) NOT NULL,
  service            VARCHAR(20) NOT NULL,
  name               VARCHAR(150) NOT NULL,
  account_or_url     VARCHAR(500) NOT NULL,
  auth_type          VARCHAR(24) NOT NULL,
  secret_encrypted   LONGTEXT NULL,
  config_json        TEXT NULL,
  checkpoint_json    TEXT NULL,
  status             VARCHAR(24) NOT NULL DEFAULT \'untested\',
  status_message     VARCHAR(500) NULL,
  last_sync_at       DATETIME NULL,
  last_sync_status   VARCHAR(24) NULL,
  last_sync_message  VARCHAR(500) NULL,
  record_count       INT NOT NULL DEFAULT 0,
  created_by         VARCHAR(64) NOT NULL,
  created_date       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_date       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT analytics_connections_tenant_service_name_unique UNIQUE (tenant_id, service, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

            $this->index('hpbrain_analytics_connections', 'idx_analytics_conn_tenant_service', 'tenant_id, service');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_analytics_connections');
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
