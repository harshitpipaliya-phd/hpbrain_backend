<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService;
use App\Domain\Graph\Enrichment\QuarantineRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Self-Evolving KG Phase 3/4 — proves, via the REAL container bindings (not
 * a hand-built engine instance), that:
 *  (a) a duplicate is detected across two separate GraphEnrichmentEngine
 *      instances (simulating two separate HTTP requests) because the
 *      second instance seeds from the real persisted outbox, not an
 *      in-memory cache it never shared with the first — the actual fix
 *      for "resolve entities to existing graph IDs";
 *  (b) confidence is now persisted for BOTH ambiguous and low-confidence
 *      quarantine reasons, not absent as before;
 *  (c) a clean-resolved but thin/low-confidence entity is quarantined
 *      rather than written straight through, closing the "validation
 *      status for candidate knowledge" gap for the non-ambiguous majority.
 */
final class GraphEnrichmentPersistedResolutionTest extends TestCase
{
    use BuildsBrainSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();

        Schema::create('hpbrain_kg_enrichment_quarantine', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 36);
            $table->string('domain_context', 32);
            $table->char('dedup_hash', 64);
            $table->string('entity_label', 64);
            $table->string('external_id', 128);
            $table->text('entity_name');
            $table->json('entity_attributes');
            $table->decimal('confidence', 5, 4)->nullable();
            $table->json('candidates');
            $table->json('provenance');
            $table->string('status', 24)->default('pending');
            $table->string('quarantine_reason', 40)->nullable()->default('ambiguous_match');
            $table->string('reviewed_by', 36)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->unique(['tenant_id', 'dedup_hash']);
        });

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
            $table->unique(['tenant_id', 'source_type', 'dedup_hash']);
        });
    }

    public function test_a_fresh_engine_instance_detects_a_duplicate_against_the_persisted_graph(): void
    {
        $tenant = 'tenant-persisted-resolution';

        /** @var GraphEnrichmentPipelineService $first */
        $first = $this->app->make(GraphEnrichmentPipelineService::class);
        $firstResult = $first->process('connector', [
            'source_id' => 'conn-1',
            'records' => [
                ['type' => 'Person', 'id' => 'person-1', 'name' => 'Jordan Rivera', 'attributes' => ['email' => 'jordan@test.example']],
            ],
        ], $tenant, 'K-12', 'batch-1');

        $this->assertNotNull($firstResult);
        $this->assertSame(1, $firstResult['enrichment']->entitiesCreated);

        // Simulate a brand-new HTTP request: forget every scoped() instance,
        // including GraphEnrichmentEngine, so the second call starts with a
        // completely empty in-memory $graphNodes cache.
        $this->app->forgetScopedInstances();

        /** @var GraphEnrichmentPipelineService $second */
        $second = $this->app->make(GraphEnrichmentPipelineService::class);
        $secondResult = $second->process('connector', [
            'source_id' => 'conn-2',
            'records' => [
                // Same email, DIFFERENT external_id, a fresh engine instance.
                ['type' => 'Person', 'id' => 'person-2', 'name' => 'J. Rivera', 'attributes' => ['email' => 'jordan@test.example']],
            ],
        ], $tenant, 'K-12', 'batch-2');

        $this->assertNotNull($secondResult);
        $this->assertFalse($secondResult['deduped']);
        $this->assertSame(0, $secondResult['enrichment']->entitiesCreated, 'must not create a second Person node');
        $this->assertSame(1, $secondResult['enrichment']->duplicatesMerged, 'must detect the duplicate via the persisted outbox');

        // Exactly one Person node ever reaches the outbox for this tenant.
        $this->assertSame(
            1,
            DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', $tenant)->where('label', 'Person')->count(),
        );
    }

    public function test_tenant_scoping_is_preserved_in_the_persisted_lookup(): void
    {
        $this->app->make(GraphEnrichmentPipelineService::class)->process('connector', [
            'source_id' => 'conn-a',
            'records' => [
                ['type' => 'Person', 'id' => 'person-a1', 'name' => 'Alice', 'attributes' => ['email' => 'shared@test.example']],
            ],
        ], 'tenant-iso-a', 'K-12', 'a-batch-1');

        $this->app->forgetScopedInstances();

        $resultB = $this->app->make(GraphEnrichmentPipelineService::class)->process('connector', [
            'source_id' => 'conn-b',
            'records' => [
                // Same email, a DIFFERENT tenant — must create fresh, never
                // merge across the tenant boundary.
                ['type' => 'Person', 'id' => 'person-b1', 'name' => 'Alice', 'attributes' => ['email' => 'shared@test.example']],
            ],
        ], 'tenant-iso-b', 'K-12', 'b-batch-1');

        $this->assertNotNull($resultB);
        $this->assertSame(1, $resultB['enrichment']->entitiesCreated);
        $this->assertSame(0, $resultB['enrichment']->duplicatesMerged);
    }

    public function test_quarantined_entities_carry_a_real_confidence_score_for_both_reasons(): void
    {
        $tenant = 'tenant-confidence';

        // Seed two legacy duplicates sharing a unique attribute, so the next
        // matching entity resolves as ambiguous_match (requires two existing
        // candidates — GraphEnrichmentEngine's own resolver cannot produce
        // two same-label/domain/unique-attribute nodes from one pass by
        // itself, so these are seeded directly).
        foreach (['legacy-1', 'legacy-2'] as $id) {
            DB::table('hpbrain_kg_graph_outbox')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'tenant_id' => $tenant,
                'kind' => 'node',
                'label' => 'Person',
                'entity_id' => $id,
                'properties' => json_encode(['name' => 'Legacy '.$id, 'attributes' => ['code' => 'DUP-1', 'domain_context' => 'K-12']], JSON_THROW_ON_ERROR),
                'idempotency_key' => md5("node:{$tenant}:Person:{$id}"),
                'status' => 'SENT',
                'created_date' => now(),
                'updated_date' => now(),
            ]);
        }

        /** @var GraphEnrichmentPipelineService $pipeline */
        $pipeline = $this->app->make(GraphEnrichmentPipelineService::class);

        // Ambiguous case: connector source, real attributes — scores well
        // above the review threshold on its own, proving confidence is
        // persisted for the ambiguous reason specifically because it's
        // ambiguous, not because it also happens to be low-confidence.
        $pipeline->process('connector', [
            'source_id' => 'conn-ambiguous',
            'records' => [
                ['type' => 'Person', 'id' => 'person-new', 'name' => 'New Person', 'attributes' => ['code' => 'DUP-1']],
            ],
        ], $tenant, 'K-12', 'ambiguous-batch');

        // Low-confidence case: a thin document (no attributes, empty
        // content) — a single, unambiguous new_entity resolution, but
        // confidence falls below the auto-accept threshold.
        $pipeline->process('document', [
            'document_id' => 'doc-thin',
            'title' => 'Thin Doc',
            'content' => '',
            'document_type' => 'KnowledgeAsset',
        ], $tenant, 'K-12', 'low-confidence-batch');

        $repo = $this->app->make(QuarantineRepository::class);
        $pending = $repo->listPending($tenant);

        $this->assertCount(2, $pending);

        $byReason = [];
        foreach ($pending as $row) {
            $byReason[$row['quarantine_reason']] = $row;
        }

        $this->assertArrayHasKey('ambiguous_match', $byReason);
        $this->assertArrayHasKey('low_confidence', $byReason);

        $this->assertNotNull($byReason['ambiguous_match']['confidence'], 'ambiguous quarantine rows must carry a real confidence score');
        $this->assertGreaterThan(0.0, (float) $byReason['ambiguous_match']['confidence']);

        $this->assertNotNull($byReason['low_confidence']['confidence']);
        $this->assertLessThan(0.72, (float) $byReason['low_confidence']['confidence']);

        // Neither reached the outbox — both are pending review, not
        // auto-accepted.
        $this->assertSame(0, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', $tenant)->where('label', 'KnowledgeAsset')->count());
    }

    public function test_a_rich_document_with_real_attributes_is_not_gated_for_low_confidence(): void
    {
        $tenant = 'tenant-confidence-pass';

        $result = $this->app->make(GraphEnrichmentPipelineService::class)->process('document', [
            'document_id' => 'doc-rich',
            'title' => 'Rich Policy Doc',
            'content' => 'A substantial document with real content describing the policy in depth.',
            'document_type' => 'Policy',
            'author' => 'Someone',
            'summary' => 'A summary.',
            'tags' => ['policy'],
        ], $tenant, 'K-12', 'rich-doc-batch');

        $this->assertNotNull($result);
        $this->assertSame(1, $result['enrichment']->entitiesCreated);
        $this->assertSame(0, $result['enrichment']->quarantinedCount);
        $this->assertSame(1, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', $tenant)->where('label', 'Policy')->count());
    }
}
