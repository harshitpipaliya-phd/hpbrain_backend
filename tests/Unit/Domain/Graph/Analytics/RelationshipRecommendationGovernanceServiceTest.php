<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Graph\Analytics;

use App\Domain\Graph\Analytics\EloquentRelationshipRecommendationRepository;
use App\Domain\Graph\Analytics\RelationshipRecommendationGovernanceService;
use App\Domain\Graph\Analytics\RelationshipRecommendationService;
use App\Domain\Graph\Sync\Neo4jWriter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Types\CypherMap;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * Self-Evolving KG relationship-ingest — the approval/rollback half.
 *
 * MOCKED NEO4J ONLY. `Neo4jWriter` is `final` (cannot be Mockery-mocked
 * directly, same reason Neo4jGraphAdapterTest in this same suite mocks the
 * underlying `ClientInterface` instead) — every test here binds a REAL
 * `Neo4jWriter` constructed with a Mockery-mocked `ClientInterface` via
 * `$this->app->instance(Neo4jWriter::class, ...)`, so
 * RelationshipRecommendationGovernanceService's lazy `app(Neo4jWriter::class)`
 * resolution returns it — no network call, no real graph touched. This
 * matters more here than in most of this session's other test files:
 * this environment's `graph.driver=neo4j` and `graph.sync.writes_enabled`
 * are confirmed ALREADY live (2026-12-22), so a test that accidentally
 * resolved the real container-bound client would perform a genuine write
 * against the shared dev Neo4j instance.
 */
final class RelationshipRecommendationGovernanceServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('relationship_recommendations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 64)->index();
            $table->string('source_label', 64);
            $table->string('source_id', 128);
            $table->string('target_label', 64);
            $table->string('target_id', 128);
            $table->string('relationship_type', 64);
            $table->string('status', 32)->default('DISCOVERED')->index();
            $table->decimal('confidence', 5, 4)->default(0);
            $table->boolean('evidence_valid')->default(false);
            $table->json('evidence_ids');
            $table->json('contradictions');
            $table->string('source_product', 16)->nullable();
            $table->string('discovery_method', 64)->nullable();
            $table->json('evidence')->nullable();
            $table->string('external_relationship_id', 191)->nullable();
            $table->string('reviewed_by', 128)->nullable();
            $table->text('review_reason')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('promoted_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('relationship_recommendation_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('recommendation_id');
            $table->string('tenant_id', 64);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32)->nullable();
            $table->string('actor_id', 128);
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    private function seedPendingRow(string $tenant = 'tenant-a'): string
    {
        $id = (string) Str::uuid();
        DB::table('relationship_recommendations')->insert([
            'id' => $id,
            'tenant_id' => $tenant,
            'source_label' => 'Concept',
            'source_id' => '1360',
            'target_label' => 'Concept',
            'target_id' => '1402',
            'relationship_type' => 'requires',
            'status' => RelationshipRecommendationService::STATUS_PENDING_APPROVAL,
            'confidence' => 0.62,
            'evidence_valid' => true,
            'evidence_ids' => json_encode([]),
            'contradictions' => json_encode([]),
            'source_product' => 'K-12',
            'discovery_method' => 'common_neighbor',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    /** @return SummarizedResult */
    private function summarizedResult(array $records): SummarizedResult
    {
        $summary = null;
        $maps = array_map(static fn (array $record): CypherMap => new CypherMap($record), $records);

        return new SummarizedResult($summary, $maps);
    }

    /** @return ClientInterface&MockInterface */
    private function bindFakeClient(): ClientInterface
    {
        /** @var ClientInterface&MockInterface $client */
        $client = Mockery::mock(ClientInterface::class);
        $this->app->instance(Neo4jWriter::class, new Neo4jWriter($client));

        return $client;
    }

    private function governance(): RelationshipRecommendationGovernanceService
    {
        return new RelationshipRecommendationGovernanceService(new EloquentRelationshipRecommendationRepository());
    }

    public function test_approving_a_pending_candidate_merges_it_into_neo4j_and_marks_it_promoted(): void
    {
        $id = $this->seedPendingRow();
        $client = $this->bindFakeClient();
        $client->shouldReceive('run')
            ->once()
            ->with(
                Mockery::on(fn (string $cypher): bool => str_contains($cypher, 'MATCH (a:Concept')
                    && str_contains($cypher, 'MERGE (a)-[r:requires]->(b)')),
                Mockery::any()
            )
            ->andReturn($this->summarizedResult([['r' => 'merged']]));

        $result = $this->governance()->approve('tenant-a', $id, 'reviewer-1', 'looks right');

        $this->assertSame('approved', $result['status']);
        $this->assertTrue($result['projection']['projected']);
        $this->assertSame('neo4j', $result['projection']['mode']);

        $row = DB::table('relationship_recommendations')->where('id', $id)->first();
        $this->assertSame('APPROVED', $row->status);
        $this->assertSame('reviewer-1', $row->reviewed_by);
        $this->assertNotNull($row->promoted_at);
    }

    public function test_approving_when_an_endpoint_is_missing_in_neo4j_reports_a_noop_not_a_failure(): void
    {
        $id = $this->seedPendingRow();
        $client = $this->bindFakeClient();
        $client->shouldReceive('run')->once()->andReturn($this->summarizedResult([]));

        $result = $this->governance()->approve('tenant-a', $id, 'reviewer-1');

        $this->assertFalse($result['projection']['projected']);
        $this->assertSame('noop', $result['projection']['mode']);
        // Status still moves to APPROVED even though the write hasn't landed yet —
        // GraphDrain-style endpoints appearing later is expected; promoted_at stays null.
        $this->assertSame('APPROVED', DB::table('relationship_recommendations')->where('id', $id)->value('status'));
        $this->assertNull(DB::table('relationship_recommendations')->where('id', $id)->value('promoted_at'));
    }

    public function test_approving_a_candidate_that_is_not_pending_approval_is_refused(): void
    {
        $id = $this->seedPendingRow();
        DB::table('relationship_recommendations')->where('id', $id)->update(['status' => 'REJECTED']);
        $this->bindFakeClient()->shouldNotReceive('run');

        $this->expectException(InvalidArgumentException::class);
        $this->governance()->approve('tenant-a', $id, 'reviewer-1');
    }

    public function test_rejecting_a_pending_candidate_never_touches_neo4j(): void
    {
        $id = $this->seedPendingRow();
        $this->bindFakeClient()->shouldNotReceive('run');

        $result = $this->governance()->reject('tenant-a', $id, 'reviewer-1', 'not a real prerequisite');

        $this->assertSame('rejected', $result['status']);
        $this->assertSame('REJECTED', DB::table('relationship_recommendations')->where('id', $id)->value('status'));
    }

    public function test_rolling_back_an_approved_candidate_retracts_its_live_edge(): void
    {
        $id = $this->seedPendingRow();
        $mergeClient = $this->bindFakeClient();
        $mergeClient->shouldReceive('run')->once()->andReturn($this->summarizedResult([['r' => 'merged']]));
        $this->governance()->approve('tenant-a', $id, 'reviewer-1');

        $deleteClient = $this->bindFakeClient();
        $deleteClient->shouldReceive('run')
            ->once()
            ->with(Mockery::on(fn (string $cypher): bool => str_contains($cypher, 'DELETE r')), Mockery::any())
            ->andReturn($this->summarizedResult([['deleted' => 1]]));

        $result = $this->governance()->rollback('tenant-a', $id, 'reviewer-2', 'reconsidered');

        $this->assertSame('rolled_back', $result['status']);
        $this->assertTrue($result['retraction']['retracted']);
        $this->assertSame('REJECTED', DB::table('relationship_recommendations')->where('id', $id)->value('status'));
    }

    public function test_rolling_back_a_candidate_that_was_never_approved_is_refused(): void
    {
        $id = $this->seedPendingRow();
        $this->bindFakeClient()->shouldNotReceive('run');

        $this->expectException(InvalidArgumentException::class);
        $this->governance()->rollback('tenant-a', $id, 'reviewer-1');
    }

    public function test_every_transition_is_recorded_in_the_audit_event_log(): void
    {
        $id = $this->seedPendingRow();
        $client = $this->bindFakeClient();
        $client->shouldReceive('run')->andReturn($this->summarizedResult([['r' => 'merged']]), $this->summarizedResult([['deleted' => 1]]));

        $this->governance()->approve('tenant-a', $id, 'reviewer-1', 'ok');
        $this->governance()->rollback('tenant-a', $id, 'reviewer-2', 'changed mind');

        $events = DB::table('relationship_recommendation_events')->where('recommendation_id', $id)->orderBy('created_at')->get();
        $this->assertSame(['PENDING_APPROVAL', 'APPROVED'], [$events[0]->from_status, $events[0]->to_status]);
        $this->assertSame(['APPROVED', 'REJECTED'], [$events[1]->from_status, $events[1]->to_status]);
        $this->assertSame('reviewer-1', $events[0]->actor_id);
        $this->assertSame('reviewer-2', $events[1]->actor_id);
    }

    public function test_an_unknown_recommendation_id_is_reported_as_not_found(): void
    {
        $this->bindFakeClient()->shouldNotReceive('run');

        $this->expectException(RuntimeException::class);
        $this->governance()->approve('tenant-a', (string) Str::uuid(), 'reviewer-1');
    }

    public function test_approving_a_candidate_belonging_to_another_tenant_is_refused(): void
    {
        $id = $this->seedPendingRow('tenant-a');
        $this->bindFakeClient()->shouldNotReceive('run');

        $this->expectException(RuntimeException::class);
        $this->governance()->approve('tenant-b', $id, 'reviewer-1');
    }

    // -----------------------------------------------------------------
    // REAL NEO4J — written, NOT executed. See the class docblock above.
    // -----------------------------------------------------------------

    /**
     * The genuine end-to-end proof: approve() against the REAL configured
     * Neo4j (this.Neo4jWriter is NOT rebound in this one test) -> assert a
     * real (:Concept)-[:requires]->(:Concept) edge exists -> rollback() ->
     * assert it's gone. Uses fictitious conceptIds that cannot collide with
     * real curriculum/competency data, and cleans up in a finally block
     * regardless of pass/fail.
     *
     * NOT RUN BY DEFAULT. This environment's graph.driver=neo4j and
     * graph.sync.writes_enabled are confirmed ALREADY live — this test
     * performs a genuine write against the shared dev Neo4j instance the
     * moment it runs. Per this session's explicit instruction, it is
     * skipped unless RUN_REAL_NEO4J_LIFECYCLE_TEST=1 is set — ask for
     * explicit approval before ever setting that.
     */
    public function test_REAL_neo4j_full_lifecycle_merges_and_retracts_a_real_edge(): void
    {
        if (! env('RUN_REAL_NEO4J_LIFECYCLE_TEST')) {
            $this->markTestSkipped(
                'Writes a real edge to the shared dev Neo4j instance (graph.sync.writes_enabled is '
                .'already true in this environment). Not run without explicit approval and '
                .'RUN_REAL_NEO4J_LIFECYCLE_TEST=1 — see this test\'s own docblock.'
            );
        }

        $tenant = 'eb-self-evolving-kg-test-tenant';
        $id = (string) Str::uuid();
        DB::table('relationship_recommendations')->insert([
            'id' => $id,
            'tenant_id' => $tenant,
            'source_label' => 'Concept',
            'source_id' => 'test-concept-996101',
            'target_label' => 'Concept',
            'target_id' => 'test-concept-996102',
            'relationship_type' => 'requires',
            'status' => RelationshipRecommendationService::STATUS_PENDING_APPROVAL,
            'confidence' => 0.62,
            'evidence_valid' => true,
            'evidence_ids' => json_encode([]),
            'contradictions' => json_encode([]),
            'source_product' => 'K-12',
            'discovery_method' => 'common_neighbor',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /** @var ClientInterface $neo4j */
        $neo4j = $this->app->make(ClientInterface::class);

        try {
            $neo4j->run(
                'MERGE (a:Concept {tenantId: $tenant, id: $a}) MERGE (b:Concept {tenantId: $tenant, id: $b})',
                ['tenant' => $tenant, 'a' => 'test-concept-996101', 'b' => 'test-concept-996102']
            );

            $this->governance()->approve($tenant, $id, 'reviewer-1');

            $live = $neo4j->run(
                'MATCH (:Concept {tenantId: $tenant, id: $a})-[r:requires]->(:Concept {tenantId: $tenant, id: $b}) RETURN count(r) AS c',
                ['tenant' => $tenant, 'a' => 'test-concept-996101', 'b' => 'test-concept-996102']
            )->first()->get('c');
            $this->assertSame(1, $live, 'approved must now be live in Neo4j');

            $this->governance()->rollback($tenant, $id, 'reviewer-2');

            $liveAfterRollback = $neo4j->run(
                'MATCH (:Concept {tenantId: $tenant, id: $a})-[r:requires]->(:Concept {tenantId: $tenant, id: $b}) RETURN count(r) AS c',
                ['tenant' => $tenant, 'a' => 'test-concept-996101', 'b' => 'test-concept-996102']
            )->first()->get('c');
            $this->assertSame(0, $liveAfterRollback, 'rolled-back must be retracted');
        } finally {
            $neo4j->run(
                'MATCH (a:Concept {tenantId: $tenant, id: $a}) OPTIONAL MATCH (b:Concept {tenantId: $tenant, id: $b}) DETACH DELETE a, b',
                ['tenant' => $tenant, 'a' => 'test-concept-996101', 'b' => 'test-concept-996102']
            );
        }
    }
}
