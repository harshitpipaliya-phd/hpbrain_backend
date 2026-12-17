<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notion, Confluence Cloud, and Jira Cloud connectors — three NEW Brain-owned tables.
 * Nothing existing is altered.
 *
 * hpbrain_atlassian_settings: one Atlassian OAuth 2.0 (3LO) app (client id + sealed client secret)
 *   per tenant, shared by Confluence Cloud and Jira Cloud.
 * hpbrain_atlassian_connections: one row per (tenant_id, service) where service is 'confluence' or
 *   'jira'. token_encrypted holds the sealed OAuth access/refresh token JSON; sync_state_encrypted
 *   holds the sealed incremental sync cursor.
 * hpbrain_notion_connections: one row per tenant. token_encrypted holds the sealed internal
 *   integration token (write-only); scope_json holds up to 20 selected pages/databases;
 *   sync_state_encrypted holds the sealed incremental sync cursor.
 *
 * GUARDED WITH Schema::hasTable. down() drops only these three tables; ingested records stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hpbrain_atlassian_settings')) {
            Schema::create('hpbrain_atlassian_settings', function (Blueprint $table): void {
                $table->string('tenant_id', 36)->primary();
                $table->string('client_id', 255);
                $table->text('client_secret_encrypted');
                $table->string('updated_by', 64);
                $table->timestamp('created_date')->nullable();
                $table->timestamp('updated_date')->nullable();
            });
        }

        if (! Schema::hasTable('hpbrain_atlassian_connections')) {
            Schema::create('hpbrain_atlassian_connections', function (Blueprint $table): void {
                $table->string('id', 36)->primary();
                $table->string('tenant_id', 36);
                $table->string('service', 16);
                $table->string('cloud_id', 64)->nullable();
                $table->string('site_url', 255)->nullable();
                $table->string('account_email', 255)->nullable();
                $table->string('account_name', 255)->nullable();
                $table->text('token_encrypted')->nullable();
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
                $table->unique(['tenant_id', 'service'], 'uq_atlassian_tenant_service');
            });
        }

        if (! Schema::hasTable('hpbrain_notion_connections')) {
            Schema::create('hpbrain_notion_connections', function (Blueprint $table): void {
                $table->string('id', 36)->primary();
                $table->string('tenant_id', 36);
                $table->string('workspace_id', 64)->nullable();
                $table->string('workspace_name', 255)->nullable();
                $table->string('account_name', 255)->nullable();
                $table->text('token_encrypted')->nullable();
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
                $table->unique('tenant_id', 'uq_notion_tenant');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_notion_connections');
        Schema::dropIfExists('hpbrain_atlassian_connections');
        Schema::dropIfExists('hpbrain_atlassian_settings');
    }
};
