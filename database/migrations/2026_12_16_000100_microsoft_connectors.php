<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Microsoft 365 connectors (SharePoint, Outlook) — two NEW Brain-owned tables.
 * Nothing existing is altered.
 *
 * hpbrain_ms_settings: one Entra ID app registration per tenant. The client
 *   secret is sealed with the application key (Laravel Encrypter) and is never
 *   returned by any API.
 * hpbrain_ms_connections: one row per (tenant, service) — at most one
 *   SharePoint and one Outlook link. refresh_token_encrypted is the OAuth
 *   refresh token, sealed; access tokens are never stored. delta_state_encrypted
 *   holds the Graph delta links (sealed too: a delta link is a bearer-style
 *   cursor into the user's mailbox / drive). Files and messages land in
 *   hpbrain_operational_records through the existing IngestionService.
 *
 * ADDITIVE AND GUARDED: CREATE TABLE IF NOT EXISTS. down() drops only these
 * tables; ingested records stay (provenance outlives the configuration).
 * NOT executed by the application's authors — run it deliberately.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_ms_settings (
  tenant_id               VARCHAR(36) PRIMARY KEY,
  client_id               VARCHAR(255) NOT NULL,
  client_secret_encrypted TEXT NOT NULL,
  directory               VARCHAR(255) NOT NULL DEFAULT \'organizations\',
  updated_by              VARCHAR(64) NOT NULL,
  created_date            TIMESTAMP NULL,
  updated_date            TIMESTAMP NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_ms_connections (
  id                      VARCHAR(36) PRIMARY KEY,
  tenant_id               VARCHAR(36) NOT NULL,
  service                 VARCHAR(16) NOT NULL,
  account_email           VARCHAR(255) NULL,
  account_name            VARCHAR(255) NULL,
  refresh_token_encrypted TEXT NULL,
  scope_json              TEXT NULL,
  delta_state_encrypted   LONGTEXT NULL,
  status                  VARCHAR(24) NOT NULL DEFAULT \'connected\',
  status_message          VARCHAR(500) NULL,
  last_sync_at            DATETIME NULL,
  last_sync_status        VARCHAR(24) NULL,
  last_sync_message       VARCHAR(500) NULL,
  record_count            INT NOT NULL DEFAULT 0,
  created_by              VARCHAR(64) NOT NULL,
  created_date            TIMESTAMP NULL,
  updated_date            TIMESTAMP NULL,
  UNIQUE KEY uq_ms_tenant_service (tenant_id, service)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS hpbrain_ms_connections');
        DB::unprepared('DROP TABLE IF EXISTS hpbrain_ms_settings');
    }
};
