<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Self-Evolving KG — provenance/validation completeness.
 *
 * `confidence`: ConfidenceScorer::scoreEntity() was only ever called on the
 * non-ambiguous path (GraphEnrichmentEngine's ambiguous-match branch
 * `continue`d before it ran) — quarantined entities carried no score at
 * all. Now computed for every quarantine candidate, ambiguous or
 * low-confidence alike, and persisted here. decimal(5,4), matching
 * relationship_recommendations.confidence's existing convention.
 *
 * `quarantine_reason`: distinguishes WHY a row is pending review —
 * 'ambiguous_match' (multiple candidate matches, the original/only reason
 * before this migration) vs the new 'low_confidence' (a single, unambiguous
 * resolution whose extraction confidence fell below the auto-accept
 * threshold). Nullable with a default so every pre-existing row reads as
 * 'ambiguous_match' without a backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hpbrain_kg_enrichment_quarantine', function (Blueprint $table): void {
            $table->decimal('confidence', 5, 4)->nullable()->after('entity_attributes');
            $table->string('quarantine_reason', 40)->nullable()->default('ambiguous_match')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('hpbrain_kg_enrichment_quarantine', function (Blueprint $table): void {
            $table->dropColumn(['confidence', 'quarantine_reason']);
        });
    }
};
