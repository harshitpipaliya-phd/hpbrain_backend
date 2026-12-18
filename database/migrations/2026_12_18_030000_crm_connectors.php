<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Group 3: CRM Connectors (Salesforce, HubSpot, Zoho CRM) — two NEW Brain-owned tables.
 * Nothing existing is altered.
 *
 * hpbrain_crm_settings: one OAuth app configuration per (tenant, service). client_secret_encrypted
 *   is sealed with the application key (Laravel Encrypter) and never returned by any API.
 *   options_json stores Salesforce env ('login'|'test') and Zoho DC ('com'|'in'|'eu'|'com.au'|'jp'|'ca'|'sa').
 * hpbrain_crm_connections: one connection per (tenant, service). refresh_token_encrypted stores the
 *   sealed OAuth token bundle; sync_state_encrypted stores sealed per-object incremental checkpoints.
 *   Imported CRM entities land in hpbrain_operational_records through the existing IngestionService.
 *
 * ADDITIVE AND GUARDED: guarded with Schema::hasTable. down() drops only these 2 tables;
 * ingested records stay (provenance outlives the configuration).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hpbrain_crm_settings')) {
            Schema::create('hpbrain_crm_settings', function (Blueprint $table) {
                $table->string('tenant_id', 36);
                $table->string('service', 16);
                $table->string('client_id', 255);
                $table->text('client_secret_encrypted');
                $table->text('options_json')->nullable();
                $table->string('updated_by', 64);
                $table->timestamp('created_date')->nullable();
                $table->timestamp('updated_date')->nullable();

                $table->primary(['tenant_id', 'service'], 'pk_crm_settings');
            });
        }

        if (! Schema::hasTable('hpbrain_crm_connections')) {
            Schema::create('hpbrain_crm_connections', function (Blueprint $table) {
                $table->string('id', 36)->primary();
                $table->string('tenant_id', 36);
                $table->string('service', 16);
                $table->string('instance_url', 500)->nullable();
                $table->string('account_name', 255)->nullable();
                $table->string('account_email', 255)->nullable();
                $table->text('refresh_token_encrypted')->nullable();
                $table->text('scope_json')->nullable();
                $table->longText('sync_state_encrypted')->nullable();
                $table->string('status', 24)->default('connected');
                $table->string('status_message', 500)->nullable();
                $table->dateTime('last_sync_at')->nullable();
                $table->string('last_sync_status', 24)->nullable();
                $table->string('last_sync_message', 500)->nullable();
                $table->integer('record_count')->default(0);
                $table->string('created_by', 64);
                $table->timestamp('created_date')->nullable();
                $table->timestamp('updated_date')->nullable();

                $table->unique(['tenant_id', 'service'], 'uq_crm_tenant_service');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_crm_connections');
        Schema::dropIfExists('hpbrain_crm_settings');
    }
};
