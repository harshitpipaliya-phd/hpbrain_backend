<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gmail and Google Calendar connectors — ONE new Brain-owned table. Nothing existing is altered.
 *
 * The Google OAuth client (id + sealed secret) is NOT stored here: these connectors reuse the
 * organization's existing Google app keys from hpbrain_drive_settings (Google Drive connector).
 *
 * hpbrain_gws_connections: one row per (tenant, service) — at most one Gmail and one Calendar
 *   link. refresh_token_encrypted is the OAuth refresh token, sealed with the application key;
 *   access tokens are never stored. sync_state_encrypted holds the sealed incremental cursor
 *   (Gmail historyId / Calendar syncTokens: bearer-style markers into the user's data).
 *   Messages and events land in hpbrain_operational_records through the existing IngestionService.
 *
 * ADDITIVE AND GUARDED: CREATE TABLE IF NOT EXISTS. down() drops only this table; ingested
 * records stay. NOT executed by the application's authors — run it deliberately.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_gws_connections (
  id                      VARCHAR(36) PRIMARY KEY,
  tenant_id               VARCHAR(36) NOT NULL,
  service                 VARCHAR(16) NOT NULL,
  account_email           VARCHAR(255) NULL,
  account_name            VARCHAR(255) NULL,
  refresh_token_encrypted TEXT NULL,
  scope_json              TEXT NULL,
  sync_state_encrypted    LONGTEXT NULL,
  status                  VARCHAR(24) NOT NULL DEFAULT \'connected\',
  status_message          VARCHAR(500) NULL,
  last_sync_at            DATETIME NULL,
  last_sync_status        VARCHAR(24) NULL,
  last_sync_message       VARCHAR(500) NULL,
  record_count            INT NOT NULL DEFAULT 0,
  created_by              VARCHAR(64) NOT NULL,
  created_date            TIMESTAMP NULL,
  updated_date            TIMESTAMP NULL,
  UNIQUE KEY uq_gws_tenant_service (tenant_id, service)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS hpbrain_gws_connections');
    }
};
