<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Google Drive connector — per-organization Google OAuth client, entered by an
 * admin in the app instead of server configuration. ONE new Brain-owned table;
 * nothing existing is altered. client_secret_encrypted is sealed with the
 * application key (Laravel Encrypter) and is never returned by any API.
 * Additive and guarded (CREATE TABLE IF NOT EXISTS). NOT executed by the
 * application's authors — run it deliberately.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE TABLE IF NOT EXISTS hpbrain_drive_settings (
  tenant_id               VARCHAR(36) PRIMARY KEY,
  client_id               VARCHAR(255) NOT NULL,
  client_secret_encrypted TEXT NOT NULL,
  updated_by              VARCHAR(64) NOT NULL,
  created_date            TIMESTAMP NULL,
  updated_date            TIMESTAMP NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS hpbrain_drive_settings');
    }
};
