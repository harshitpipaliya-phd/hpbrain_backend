<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Self-Evolving KG — relationship-ingest endpoint. `relationship_recommendations`
 * already had everything needed for EB's OWN discovery flow (confidence,
 * evidence_valid, evidence_ids, contradictions), but nothing to record WHICH
 * external product proposed a candidate pushed in from K-12/G2G, or how that
 * product discovered it. Purely additive, all four nullable — every existing
 * row (EB's own pre-existing candidates, if any) is unaffected.
 *
 * `external_relationship_id` is the sender's own id (e.g.
 * "pal_concept_relations:4821") for traceability only — real dedup happens at
 * the ingestion-log layer (`hpbrain_kg_enrichment_ingestion_log`,
 * tenant_id+source_type+dedup_hash), not on this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('relationship_recommendations', function (Blueprint $table): void {
            if (! Schema::hasColumn('relationship_recommendations', 'source_product')) {
                $table->string('source_product', 16)->nullable()->after('relationship_type');
            }
            if (! Schema::hasColumn('relationship_recommendations', 'discovery_method')) {
                $table->string('discovery_method', 64)->nullable()->after('source_product');
            }
            if (! Schema::hasColumn('relationship_recommendations', 'evidence')) {
                $table->json('evidence')->nullable()->after('discovery_method');
            }
            if (! Schema::hasColumn('relationship_recommendations', 'external_relationship_id')) {
                $table->string('external_relationship_id', 191)->nullable()->after('evidence');
            }
        });
    }

    public function down(): void
    {
        Schema::table('relationship_recommendations', function (Blueprint $table): void {
            foreach (['external_relationship_id', 'evidence', 'discovery_method', 'source_product'] as $column) {
                if (Schema::hasColumn('relationship_recommendations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
