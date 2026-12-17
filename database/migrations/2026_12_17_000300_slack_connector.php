<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slack connector — two NEW Brain-owned tables. Nothing existing is altered.
 *
 * hpbrain_slack_settings: one Slack app (client id + secret) per tenant. The client secret is sealed
 *   with the application key (Laravel Encrypter) and is never returned by any API.
 * hpbrain_slack_connections: ONE workspace link per tenant. token_encrypted is the sealed bot token
 *   (JSON with the refresh token and expiry when token rotation is on); sync_state_encrypted holds the
 *   per-channel "latest message" cursors (sealed too). Messages land in hpbrain_operational_records
 *   through the existing IngestionService.
 *
 * ADDITIVE AND GUARDED: CREATE TABLE IF NOT EXISTS. down() drops only these tables; ingested records
 * stay (provenance outlives the configuration). NOT executed by the application's authors — run it
 * deliberately.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_slack_settings (
  tenant_id               VARCHAR(36) PRIMARY KEY,
  client_id               VARCHAR(255) NOT NULL,
  client_secret_encrypted TEXT NOT NULL,
  updated_by              VARCHAR(64) NOT NULL,
  created_date            TIMESTAMP NULL,
  updated_date            TIMESTAMP NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_slack_connections (
  id                   VARCHAR(36) PRIMARY KEY,
  tenant_id            VARCHAR(36) NOT NULL,
  team_id              VARCHAR(32) NULL,
  team_name            VARCHAR(255) NULL,
  account_name         VARCHAR(255) NULL,
  token_encrypted      TEXT NULL,
  scope_json           TEXT NULL,
  sync_state_encrypted LONGTEXT NULL,
  status               VARCHAR(24) NOT NULL DEFAULT \'connected\',
  status_message       VARCHAR(500) NULL,
  last_sync_at         DATETIME NULL,
  last_sync_status     VARCHAR(24) NULL,
  last_sync_message    VARCHAR(500) NULL,
  record_count         INT NOT NULL DEFAULT 0,
  created_by           VARCHAR(64) NOT NULL,
  created_date         TIMESTAMP NULL,
  updated_date         TIMESTAMP NULL,
  UNIQUE KEY uq_slack_tenant (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS hpbrain_slack_connections');
        DB::unprepared('DROP TABLE IF EXISTS hpbrain_slack_settings');
    }
};
