<?php

declare(strict_types=1);

namespace Tests\Feature;

use Firebase\JWT\JWT;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Self-Evolving KG relationship-ingest — the receiving endpoint K-12's
 * EbEnrichmentIngestClient::ingestRelationship() (and G2G's own sibling
 * client) POST to. Full real-HTTP, real service-JWT-through-middleware
 * style, mirroring GraphIngestControllerTest exactly. Runs on the suite's
 * pinned in-memory SQLite — relationship_recommendations/_events and the
 * ingestion log are hand-built here, same reason
 * BuildsBrainSchema's own docblock gives (the real migrations are not all
 * SQLite-compatible and the suite does not run them).
 *
 * This file never touches Neo4j — approve()/reject()/rollback() aren't
 * exercised here at all (they're covered, with a mocked Neo4jWriter, in
 * RelationshipRecommendationGovernanceServiceTest). This file proves only
 * the ingest half: validation, the caller/tenant checks already proven for
 * document/connector/activity, dedup, and that a new row lands
 * PENDING_APPROVAL — never auto-approved regardless of what the payload's
 * own `review_status` claims.
 */
final class GraphIngestControllerRelationshipTest extends TestCase
{
    use BuildsBrainSchema;

    private const SECRET = 'test-cross-product-secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();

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

        config([
            'cross_product.service_jwt_secrets' => [self::SECRET],
            'cross_product.allowed_callers' => ['K-12', 'G2G'],
        ]);
    }

    private function serviceToken(string $issuer, string $tenantId): string
    {
        return JWT::encode([
            'is_service' => true,
            'iss' => $issuer,
            'tenant_id' => $tenantId,
            'on_behalf_of' => 'system:test',
            'exp' => time() + 60,
        ], self::SECRET, 'HS256');
    }

    /** @return array<string, mixed> */
    private function validRelationship(array $overrides = []): array
    {
        return array_merge([
            'relationship_id' => 'pal_concept_relations:4821',
            'source_label' => 'Concept',
            'source_id' => '1360',
            'source_name' => 'Relative Clauses',
            'target_label' => 'Concept',
            'target_id' => '1402',
            'target_name' => 'Complex Sentence Construction',
            'type' => 'requires',
            'confidence' => 0.62,
            'discovery_method' => 'common_neighbor',
            'evidence' => ['shared_neighbor_count' => 2],
            // Deliberately claims approved — must NOT be trusted; see the test below.
            'review_status' => 'approved',
            'tagged_by' => 'ai',
            'scope' => ['standard_id' => 6, 'subject_id' => 42, 'tenant_id' => '195'],
        ], $overrides);
    }

    public function test_a_valid_relationship_is_stored_pending_approval_never_auto_approved(): void
    {
        $token = $this->serviceToken('K-12', 'tenant-k12-rel');

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-k12-rel/ingest/relationship', [
                'source_product' => 'K-12',
                'dedup_key' => 'pal_concept_relations:4821:2026-12-22 10:15:00',
                'relationship' => $this->validRelationship(),
            ]);

        $response->assertOk()->assertJsonPath('status', 'processed');
        $recommendationId = $response->json('result.recommendationId');
        $this->assertNotNull($recommendationId);

        $row = \Illuminate\Support\Facades\DB::table('relationship_recommendations')->where('id', $recommendationId)->first();
        $this->assertNotNull($row);
        $this->assertSame('PENDING_APPROVAL', $row->status, 'the incoming review_status=approved must never be trusted for EB\'s own graph-write decision');
        $this->assertSame('K-12', $row->source_product);
        $this->assertSame('common_neighbor', $row->discovery_method);
        $this->assertSame('Concept', $row->source_label);
        $this->assertSame('requires', $row->relationship_type);
    }

    public function test_a_cross_curricular_relationship_is_accepted_as_a_peer_of_requires(): void
    {
        // Found missing from GraphVocabulary by a real live push of a real
        // K-12 candidate (2026-12-22) — pal_concept_relations.relation_type
        // carries 'cross_curricular' as a peer of 'requires', not a rarer
        // variant of it, so this must be accepted the same way.
        $token = $this->serviceToken('K-12', 'tenant-k12-crosscurricular');

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-k12-crosscurricular/ingest/relationship', [
                'source_product' => 'K-12',
                'dedup_key' => 'pal_concept_relations:4735:2026-12-22 16:18:58',
                'relationship' => $this->validRelationship(['type' => 'cross_curricular']),
            ]);

        $response->assertOk()->assertJsonPath('status', 'processed');
        $row = \Illuminate\Support\Facades\DB::table('relationship_recommendations')
            ->where('id', $response->json('result.recommendationId'))->first();
        $this->assertNotNull($row);
        $this->assertSame('cross_curricular', $row->relationship_type);
        $this->assertSame('PENDING_APPROVAL', $row->status);
    }

    public function test_an_unknown_relationship_type_is_rejected(): void
    {
        $token = $this->serviceToken('K-12', 'tenant-k12-badtype');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-k12-badtype/ingest/relationship', [
                'source_product' => 'K-12',
                'dedup_key' => 'k1',
                'relationship' => $this->validRelationship(['type' => 'bogus_type']),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'unknown_relationship_type');
    }

    public function test_a_missing_required_field_is_rejected(): void
    {
        $token = $this->serviceToken('K-12', 'tenant-k12-missing');
        $relationship = $this->validRelationship();
        unset($relationship['target_id']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-k12-missing/ingest/relationship', [
                'source_product' => 'K-12',
                'dedup_key' => 'k1',
                'relationship' => $relationship,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'missing:target_id');
    }

    public function test_a_retried_call_with_the_same_dedup_key_reports_deduped(): void
    {
        $token = $this->serviceToken('G2G', 'tenant-g2g-rel');
        $payload = [
            'source_product' => 'G2G',
            'dedup_key' => 'g2g_competency_relationship_candidates:9:2026-12-22',
            'relationship' => $this->validRelationship(['source_id' => '9001', 'target_id' => '9002']),
        ];

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-g2g-rel/ingest/relationship', $payload)
            ->assertOk()->assertJsonPath('status', 'processed');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-g2g-rel/ingest/relationship', $payload)
            ->assertOk()->assertJsonPath('status', 'deduped');

        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('relationship_recommendations')->where('tenant_id', 'tenant-g2g-rel')->count());
    }

    public function test_source_product_mismatch_is_rejected_same_as_document_ingest(): void
    {
        $token = $this->serviceToken('K-12', 'tenant-k12-mismatch');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-k12-mismatch/ingest/relationship', [
                'source_product' => 'G2G',
                'dedup_key' => 'k1',
                'relationship' => $this->validRelationship(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'source_product_mismatch');
    }

    public function test_an_empty_relationship_payload_is_rejected(): void
    {
        $token = $this->serviceToken('K-12', 'tenant-k12-empty-rel');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-k12-empty-rel/ingest/relationship', [
                'source_product' => 'K-12',
                'dedup_key' => 'k1',
                'relationship' => [],
            ])
            ->assertStatus(422);
    }
}
