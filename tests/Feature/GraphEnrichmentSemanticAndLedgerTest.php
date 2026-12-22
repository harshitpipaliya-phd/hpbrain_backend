<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService;
use App\Domain\Graph\Enrichment\QuarantineRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Self-Evolving KG Round 3 — proves, through the REAL container-wired
 * GraphEnrichmentEngine (not a hand-built instance), that:
 *  (a) a lexically unrelated duplicate is caught by SemanticEntityMatcher
 *      when fuzzy-string matching structurally cannot (deterministic via
 *      Http::fake(), not dependent on real Gemini output);
 *  (b) the embedding is cached on the first node's write and read back by
 *      EnrichmentGraphLookup for the second, cross-request resolution;
 *  (c) every clean resolution — not just the quarantined minority — now
 *      gets an explicit, persisted validation-status row via the universal
 *      candidate ledger.
 */
final class GraphEnrichmentSemanticAndLedgerTest extends TestCase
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

        config(['brain.ai.gemini.api_key' => 'test-key']);
    }

    public function test_a_semantically_similar_but_lexically_unrelated_entity_is_merged_not_duplicated(): void
    {
        $tenant = 'tenant-semantic';

        // Both calls embed to a near-identical vector — deterministic, not
        // dependent on what a real Gemini call would actually return for
        // these specific strings.
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['embedding' => ['values' => [1.0, 0.0, 0.0]]], 200)
                ->push(['embedding' => ['values' => [0.99, 0.01, 0.0]]], 200),
        ]);

        /** @var GraphEnrichmentPipelineService $first */
        $first = $this->app->make(GraphEnrichmentPipelineService::class);
        $firstResult = $first->process('connector', [
            'source_id' => 'conn-1',
            'records' => [
                // Rich enough attributes to clear auto-accept and get a
                // cached embedding written. Person is a real GraphVocabulary
                // label (JobRole is not — EnrichmentValidator rejects
                // unknown labels outright).
                ['type' => 'Person', 'id' => 'role-1', 'name' => 'Chief Executive Officer', 'attributes' => ['department' => 'Executive', 'level' => 'C-suite']],
            ],
        ], $tenant, 'K-12', 'batch-1');

        $this->assertNotNull($firstResult);
        $this->assertSame(1, $firstResult['enrichment']->entitiesCreated);

        // Fresh engine instance — the only way a match can happen now is via
        // the PERSISTED, cached embedding, never an in-memory carryover.
        $this->app->forgetScopedInstances();

        /** @var GraphEnrichmentPipelineService $second */
        $second = $this->app->make(GraphEnrichmentPipelineService::class);
        $secondResult = $second->process('connector', [
            'source_id' => 'conn-2',
            'records' => [
                // Lexically unrelated to "Chief Executive Officer" —
                // similar_text() would score this far below the 85% fuzzy
                // threshold. Only embedding-based matching can catch it.
                ['type' => 'Person', 'id' => 'role-2', 'name' => 'CEO', 'attributes' => ['department' => 'Executive', 'level' => 'C-suite']],
            ],
        ], $tenant, 'K-12', 'batch-2');

        $this->assertNotNull($secondResult);
        $this->assertSame(0, $secondResult['enrichment']->entitiesCreated, 'must not create a second Person node');
        $this->assertSame(1, $secondResult['enrichment']->duplicatesMerged, 'must detect the duplicate via cached semantic embedding');

        $this->assertSame(
            1,
            DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', $tenant)->where('label', 'Person')->count(),
        );

        // The cached embedding really did round-trip through the outbox's
        // properties JSON, not just stay in PHP memory.
        $stored = DB::table('hpbrain_kg_graph_outbox')
            ->where('tenant_id', $tenant)->where('label', 'Person')->first();
        $properties = json_decode((string) $stored->properties, true);
        $this->assertIsArray($properties['embedding'] ?? null);
        $this->assertNotSame([], $properties['embedding']);
    }

    public function test_fuzzy_unrelated_entities_are_not_falsely_merged_when_embeddings_differ(): void
    {
        $tenant = 'tenant-semantic-negative';

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['embedding' => ['values' => [1.0, 0.0, 0.0]]], 200)
                ->push(['embedding' => ['values' => [0.0, 1.0, 0.0]]], 200),
        ]);

        $this->app->make(GraphEnrichmentPipelineService::class)->process('connector', [
            'source_id' => 'conn-1',
            'records' => [
                ['type' => 'Person', 'id' => 'role-a', 'name' => 'Marketing Specialist', 'attributes' => ['department' => 'Marketing']],
            ],
        ], $tenant, 'K-12', 'batch-a');

        $this->app->forgetScopedInstances();

        $result = $this->app->make(GraphEnrichmentPipelineService::class)->process('connector', [
            'source_id' => 'conn-2',
            'records' => [
                ['type' => 'Person', 'id' => 'role-b', 'name' => 'Backend Engineer', 'attributes' => ['department' => 'Engineering']],
            ],
        ], $tenant, 'K-12', 'batch-b');

        $this->assertSame(1, $result['enrichment']->entitiesCreated, 'genuinely different roles must both be created');
        $this->assertSame(0, $result['enrichment']->duplicatesMerged);
    }

    public function test_every_clean_resolution_gets_a_ledger_row_with_explicit_status(): void
    {
        $tenant = 'tenant-ledger';
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['embedding' => ['values' => [1.0, 0.0]]], 200)]);

        $pipeline = $this->app->make(GraphEnrichmentPipelineService::class);

        // new_entity
        $pipeline->process('connector', [
            'source_id' => 'conn-1',
            'records' => [
                ['type' => 'Organization', 'id' => 'org-1', 'name' => 'Eval Academy', 'attributes' => ['email' => 'contact@eval.test']],
            ],
        ], $tenant, 'K-12', 'batch-1');

        // merged_duplicate (unique-attribute match, same email)
        $pipeline->process('connector', [
            'source_id' => 'conn-2',
            'records' => [
                ['type' => 'Organization', 'id' => 'org-2', 'name' => 'Eval Academy Inc', 'attributes' => ['email' => 'contact@eval.test']],
            ],
        ], $tenant, 'K-12', 'batch-2');

        $repo = $this->app->make(QuarantineRepository::class);
        // listPending only ever returns status='pending' rows — confirms
        // the ledger rows below don't leak into the human review queue.
        $this->assertSame([], $repo->listPending($tenant));

        $autoAccepted = DB::table('hpbrain_kg_enrichment_quarantine')
            ->where('tenant_id', $tenant)->where('status', 'auto_accepted')->get();

        $this->assertCount(2, $autoAccepted, 'both the new_entity and the merged_duplicate must have an explicit ledger row');

        $reasons = $autoAccepted->pluck('quarantine_reason')->sort()->values()->all();
        $this->assertSame(['merged_duplicate', 'new_entity'], $reasons);

        foreach ($autoAccepted as $row) {
            $this->assertNotNull($row->confidence);
            $this->assertGreaterThan(0.0, (float) $row->confidence);
            $this->assertNotNull($row->reviewed_at, 'auto-accepted rows are self-resolved at write time, not left pending');
        }
    }
}
