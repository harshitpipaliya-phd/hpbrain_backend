<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hpbrain_kg_enrichment_quarantine', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 36);
            $table->string('domain_context', 32);
            $table->char('dedup_hash', 64);
            $table->string('entity_label', 64);
            $table->string('external_id', 128);
            $table->text('entity_name');
            $table->json('entity_attributes');
            $table->json('candidates');
            $table->json('provenance');
            $table->string('status', 24)->default('pending');
            $table->string('reviewed_by', 36)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();

            $table->unique(['tenant_id', 'dedup_hash'], 'kg_quarantine_tenant_dedup_unique');
            $table->index(['tenant_id', 'status', 'created_at'], 'kg_quarantine_tenant_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_kg_enrichment_quarantine');
    }
};
