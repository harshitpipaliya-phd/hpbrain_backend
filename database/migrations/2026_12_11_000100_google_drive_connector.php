<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Google Drive connector — one NEW Brain-owned table. Nothing existing is altered.
 *
 * hpbrain_drive_connections: one row per tenant's linked Google account.
 *   secret_encrypted holds the OAuth refresh token sealed with the application
 *   key (Laravel Encrypter). It is never returned by any API. Access tokens are
 *   never stored: they are minted per request from the refresh token.
 *   folder_id / folder_name is the ONE folder (and its sub-folders) that is read.
 *   Files land in hpbrain_operational_records through the existing
 *   IngestionService, so there is no second intelligence pipeline.
 *
 * ADDITIVE AND GUARDED: CREATE TABLE IF NOT EXISTS. down() drops only this
 * table; ingested records stay (provenance outlives the configuration).
 * NOT executed by the application's authors — run it deliberately.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_drive_connections (
  id               VARCHAR(36) PRIMARY KEY,
  tenant_id        VARCHAR(36) NOT NULL,
  account_email    VARCHAR(255) NULL,
  secret_encrypted TEXT NULL,
  folder_id        VARCHAR(128) NULL,
  folder_name      VARCHAR(255) NULL,
  status           VARCHAR(24) NOT NULL DEFAULT \'connected\',
  status_message   VARCHAR(500) NULL,
  sync_state       LONGTEXT NULL,
  last_sync_at     DATETIME NULL,
  last_sync_status VARCHAR(24) NULL,
  last_sync_message VARCHAR(500) NULL,
  record_count     INT NOT NULL DEFAULT 0,
  is_active        TINYINT(1) NOT NULL DEFAULT 1,
  created_by       VARCHAR(64) NOT NULL,
  created_date     TIMESTAMP NULL,
  updated_date     TIMESTAMP NULL,
  INDEX idx_drive_tenant (tenant_id, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS hpbrain_drive_connections');
    }
};
