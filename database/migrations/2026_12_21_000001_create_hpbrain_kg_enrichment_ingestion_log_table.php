<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Self-Evolving KG — cross-product ingestion. Persisted idempotency for
 * GraphEnrichmentPipelineService::process(), replacing its previous
 * in-memory-only dedup (a `scoped()` property, discarded every request —
 * zero retry protection for a real HTTP caller). One row per
 * tenant+source_type+dedup_key actually processed; a retried ingest call
 * with the same dedup_key short-circuits here before the pipeline (and
 * GraphEnrichmentEngine's resolution/outbox write) runs a second time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hpbrain_kg_enrichment_ingestion_log', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 36);
            $table->string('source_type', 40);
            $table->char('dedup_hash', 64);
            $table->char('payload_hash', 64);
            $table->timestamp('processed_at')->useCurrent();
            $table->json('result_summary')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();

            $table->unique(['tenant_id', 'source_type', 'dedup_hash'], 'kg_ingestion_tenant_dedup_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_kg_enrichment_ingestion_log');
    }
};
