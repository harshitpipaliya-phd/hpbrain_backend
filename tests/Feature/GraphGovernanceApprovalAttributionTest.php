<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\Enrichment\QuarantineRepository;
use App\Domain\Graph\GraphQueryPort;
use App\Domain\Graph\Sync\Neo4jWriter;
use Firebase\JWT\JWT;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Databags\SummarizedResult;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Regression test for the attribution fix on
 * GraphQuarantineController::approve() and
 * RelationshipRecommendationController::approve() —
 * Controller::attributableReviewerId().
 *
 * Before this fix, a bare service-to-service JWT (no on_behalf_of claim)
 * could reach APPROVED on either record with reviewer id
 * 'service:<issuer>' — a string nobody actually chose, not an attributable
 * human. approve() now requires either a real human token or a service
 * token carrying on_behalf_of; reject()/rollback() deliberately keep the
 * old, looser fallback, since declining or reverting something does not
 * assert a validated fact.
 *
 * Neo4jWriter is mocked for the relationship-recommendation happy path so
 * this test never touches live Neo4j — GraphQuarantineController's
 * approve()/reject() never reach Neo4j at all (they write to the MySQL
 * outbox only), confirmed by reading QuarantineReviewService directly.
 */
final class GraphGovernanceApprovalAttributionTest extends TestCase
{
    use BuildsBrainSchema;

    private const SECRET = 'test-cross-product-secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();

        config([
            'cross_product.service_jwt_secrets' => [self::SECRET],
            'cross_product.allowed_callers' => ['K-12', 'G2G'],
        ]);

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
            $table->unique(['tenant_id', 'source_label', 'source_id', 'target_label', 'target_id', 'relationship_type'], 'rel_rec_tenant_edge_unique');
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

    private function serviceToken(string $issuer, string $tenantId, ?string $onBehalfOf): string
    {
        $claims = [
            'is_service' => true,
            'iss' => $issuer,
            'tenant_id' => $tenantId,
            'exp' => time() + 60,
        ];

        if ($onBehalfOf !== null) {
            $claims['on_behalf_of'] = $onBehalfOf;
        }

        return JWT::encode($claims, self::SECRET, 'HS256');
    }

    private function quarantineRow(string $tenantId): string
    {
        $mockGraph = $this->createMock(GraphQueryPort::class);
        $mockGraph->method('detail')->willReturn(['id' => 'stu-attr-1', 'domain_context' => 'K-12']);
        app()->instance(GraphQueryPort::class, $mockGraph);

        $repo = new QuarantineRepository();

        return $repo->recordAmbiguous([
            'tenant_id' => $tenantId,
            'domain_context' => 'K-12',
            'entity' => [
                'label' => 'Student',
                'external_id' => 'stu-attr-999',
                'name' => 'Attribution Test Student',
                'attributes' => [],
            ],
            'candidates' => [
                ['key' => 'Student:stu-attr-1', 'score' => 0.91, 'reason' => 'fuzzy_name'],
            ],
            'provenance' => ['source_type' => 'connector', 'source_id' => 'sis-1'],
        ]);
    }

    private function relationshipRecommendationRow(string $tenantId): string
    {
        $id = (string) \Illuminate\Support\Str::uuid();

        DB::table('relationship_recommendations')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'source_label' => 'Concept',
            'source_id' => 'attr-src-1',
            'target_label' => 'Concept',
            'target_id' => 'attr-tgt-1',
            'relationship_type' => 'requires',
            'status' => 'PENDING_APPROVAL',
            'confidence' => 0.6,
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

    // ---- GraphQuarantineController::approve() ------------------------------

    public function test_quarantine_approve_rejects_a_bare_service_token(): void
    {
        $tenantId = 'tenant-attr-quarantine-bare';
        $id = $this->quarantineRow($tenantId);
        $token = $this->serviceToken('K-12', $tenantId, null);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/graph/{$tenantId}/quarantine/{$id}/approve", [
                'target_entity_id' => 'stu-attr-1',
            ])
            ->assertStatus(403);

        $this->assertDatabaseHas('hpbrain_kg_enrichment_quarantine', [
            'id' => $id,
            'status' => 'pending',
        ]);
    }

    public function test_quarantine_approve_accepts_a_service_token_with_on_behalf_of(): void
    {
        $tenantId = 'tenant-attr-quarantine-obo';
        $id = $this->quarantineRow($tenantId);
        $token = $this->serviceToken('K-12', $tenantId, 'priya@school.example');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/graph/{$tenantId}/quarantine/{$id}/approve", [
                'target_entity_id' => 'stu-attr-1',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.reviewed_by', 'priya@school.example');
    }

    public function test_quarantine_reject_is_unaffected_by_a_bare_service_token(): void
    {
        $tenantId = 'tenant-attr-quarantine-reject';
        $id = $this->quarantineRow($tenantId);
        $token = $this->serviceToken('K-12', $tenantId, null);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/graph/{$tenantId}/quarantine/{$id}/reject", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.reviewed_by', 'service:k-12');
    }

    // ---- RelationshipRecommendationController::approve() -------------------

    public function test_relationship_recommendation_approve_rejects_a_bare_service_token(): void
    {
        $tenantId = 'tenant-attr-relrec-bare';
        $id = $this->relationshipRecommendationRow($tenantId);
        $token = $this->serviceToken('G2G', $tenantId, null);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/graph/{$tenantId}/relationship-recommendations/{$id}/approve", [])
            ->assertStatus(403);

        $this->assertDatabaseHas('relationship_recommendations', [
            'id' => $id,
            'status' => 'PENDING_APPROVAL',
        ]);
    }

    public function test_relationship_recommendation_approve_accepts_a_service_token_with_on_behalf_of(): void
    {
        $tenantId = 'tenant-attr-relrec-obo';
        $id = $this->relationshipRecommendationRow($tenantId);
        $token = $this->serviceToken('G2G', $tenantId, 'admin@g2g.example');

        // Never touches live Neo4j: Neo4jWriter is final (cannot be doubled
        // directly), but its constructor accepts an injected client, so a
        // real SummarizedResult built from an empty in-memory iterable — no
        // network, no Bolt connection — stands in for "a noop merge" (one or
        // both endpoints don't exist in Neo4j yet), an already-handled,
        // completely valid outcome.
        $emptySummary = null;
        $emptyResult = new SummarizedResult($emptySummary, []);
        $mockClient = $this->createMock(ClientInterface::class);
        $mockClient->method('run')->willReturn($emptyResult);
        app()->instance(Neo4jWriter::class, new Neo4jWriter($mockClient));

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/graph/{$tenantId}/relationship-recommendations/{$id}/approve", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('relationship_recommendations', [
            'id' => $id,
            'status' => 'APPROVED',
            'reviewed_by' => 'admin@g2g.example',
        ]);
    }

    public function test_relationship_recommendation_reject_is_unaffected_by_a_bare_service_token(): void
    {
        $tenantId = 'tenant-attr-relrec-reject';
        $id = $this->relationshipRecommendationRow($tenantId);
        $token = $this->serviceToken('G2G', $tenantId, null);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/graph/{$tenantId}/relationship-recommendations/{$id}/reject", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $this->assertDatabaseHas('relationship_recommendations', [
            'id' => $id,
            'status' => 'REJECTED',
            'reviewed_by' => 'service:g2g',
        ]);
    }
}
