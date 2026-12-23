<?php

declare(strict_types=1);

namespace Tests\Feature;

use Firebase\JWT\JWT;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Self-Evolving KG — G2G vocabulary compatibility fix (2026-12-22).
 *
 * Submits ACTUAL G2G-shaped payloads (JobRole/Competency,
 * REQUIRES_COMPETENCY/SUGGESTED_SUCCESSION_LINK — the exact labels/types
 * `CompetencyRelationshipDiscoveryEngine`/`PushCompetencyRelationshipsToEbCommand`
 * produce in `hp_erp`) through the REAL HTTP route, REAL service-JWT
 * verification, and REAL `RelationshipIngestService`/`GraphVocabulary`
 * validation path — no shortcuts, no bypassed middleware. Mirrors
 * `GraphIngestControllerRelationshipTest`'s (K-12-shaped) house style
 * exactly, on the same pinned in-memory SQLite.
 *
 * Proves code-level/contract compatibility only. No real Neo4j, no real
 * network call between two running processes — see this session's own
 * audit for that distinction.
 */
final class GraphIngestControllerG2GCompatibilityTest extends TestCase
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

    /** Exact shape PushCompetencyRelationshipsToEbCommand::mapRow() produces for a REQUIRES_COMPETENCY candidate. */
    private function jobRoleRequiresCompetency(array $overrides = []): array
    {
        return array_merge([
            'relationship_id' => 'g2g_competency_relationship_candidates:501',
            'source_label' => 'JobRole',
            'source_id' => 'g2g:JobRole:41:10',
            'target_label' => 'Competency',
            'target_id' => 'g2g:Competency:41:20',
            'type' => 'REQUIRES_COMPETENCY',
            'confidence' => 0.7,
            'discovery_method' => 'jobrole_task_bridge',
            'evidence' => ['bridge' => 'jobrole_task', 'exercising_task_count' => 2],
            'review_status' => 'draft',
            'tagged_by' => 'ai',
            'scope' => ['tenant_id' => '41'],
        ], $overrides);
    }

    /** Exact shape for a SUGGESTED_SUCCESSION_LINK candidate. */
    private function jobRoleSuccessionLink(array $overrides = []): array
    {
        return array_merge([
            'relationship_id' => 'g2g_competency_relationship_candidates:502',
            'source_label' => 'JobRole',
            'source_id' => 'g2g:JobRole:41:10',
            'target_label' => 'JobRole',
            'target_id' => 'g2g:JobRole:41:11',
            'type' => 'SUGGESTED_SUCCESSION_LINK',
            'confidence' => 0.6,
            'discovery_method' => 'competency_overlap_no_pool',
            'evidence' => ['shared_competency_count' => 4],
            'review_status' => 'draft',
            'tagged_by' => 'ai',
            'scope' => ['tenant_id' => '41'],
        ], $overrides);
    }

    // ---------------------------------------------------------------
    // 1. Valid JobRole -> Competency
    // ---------------------------------------------------------------

    public function test_a_valid_jobrole_requires_competency_candidate_is_accepted_and_stored_pending_approval(): void
    {
        $token = $this->serviceToken('G2G', 'tenant-g2g-41');

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-g2g-41/ingest/relationship', [
                'source_product' => 'G2G',
                'dedup_key' => 'g2g_competency_relationship_candidates:501:2026-12-22 10:00:00',
                'relationship' => $this->jobRoleRequiresCompetency(),
            ]);

        $response->assertOk()->assertJsonPath('status', 'processed');
        $id = $response->json('result.recommendationId');
        $this->assertNotNull($id);

        $row = DB::table('relationship_recommendations')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame('PENDING_APPROVAL', $row->status, 'must never auto-approve regardless of the payload\'s own review_status');
        $this->assertSame('G2G', $row->source_product);
        $this->assertSame('JobRole', $row->source_label);
        $this->assertSame('Competency', $row->target_label);
        $this->assertSame('REQUIRES_COMPETENCY', $row->relationship_type);
        $this->assertSame('jobrole_task_bridge', $row->discovery_method);

        // Direction preserved exactly as G2G's own engine computed it:
        // the JobRole is the source (it "requires"), the Competency is the target.
        $this->assertSame('g2g:JobRole:41:10', $row->source_id);
        $this->assertSame('g2g:Competency:41:20', $row->target_id);

        // Evidence preserved verbatim.
        $evidence = json_decode((string) $row->evidence, true);
        $this->assertSame(2, $evidence['exercising_task_count']);
    }

    // ---------------------------------------------------------------
    // 2. Valid JobRole -> JobRole succession link
    // ---------------------------------------------------------------

    public function test_a_valid_jobrole_succession_link_candidate_is_accepted_and_stored_pending_approval(): void
    {
        $token = $this->serviceToken('G2G', 'tenant-g2g-41');

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-g2g-41/ingest/relationship', [
                'source_product' => 'G2G',
                'dedup_key' => 'g2g_competency_relationship_candidates:502:2026-12-22 10:00:00',
                'relationship' => $this->jobRoleSuccessionLink(),
            ]);

        $response->assertOk()->assertJsonPath('status', 'processed');
        $id = $response->json('result.recommendationId');

        $row = DB::table('relationship_recommendations')->where('id', $id)->first();
        $this->assertSame('PENDING_APPROVAL', $row->status);
        $this->assertSame('SUGGESTED_SUCCESSION_LINK', $row->relationship_type);
        $this->assertSame('JobRole', $row->source_label);
        $this->assertSame('JobRole', $row->target_label);
        $this->assertSame('competency_overlap_no_pool', $row->discovery_method);
    }

    // ---------------------------------------------------------------
    // 3. Unknown label rejection
    // ---------------------------------------------------------------

    public function test_an_unknown_label_is_rejected(): void
    {
        $token = $this->serviceToken('G2G', 'tenant-g2g-badlabel');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-g2g-badlabel/ingest/relationship', [
                'source_product' => 'G2G',
                'dedup_key' => 'k1',
                'relationship' => $this->jobRoleRequiresCompetency(['source_label' => 'TotallyUnknownLabel']),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'unknown_label');

        $this->assertSame(0, DB::table('relationship_recommendations')->count());
    }

    // ---------------------------------------------------------------
    // 4. Unknown relationship type rejection
    // ---------------------------------------------------------------

    public function test_an_unknown_relationship_type_is_rejected(): void
    {
        $token = $this->serviceToken('G2G', 'tenant-g2g-badtype');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-g2g-badtype/ingest/relationship', [
                'source_product' => 'G2G',
                'dedup_key' => 'k1',
                'relationship' => $this->jobRoleRequiresCompetency(['type' => 'TOTALLY_UNKNOWN_TYPE']),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'unknown_relationship_type');

        $this->assertSame(0, DB::table('relationship_recommendations')->count());
    }

    // ---------------------------------------------------------------
    // 5. Duplicate ingestion
    // ---------------------------------------------------------------

    public function test_a_retried_g2g_push_with_the_same_dedup_key_reports_deduped(): void
    {
        $token = $this->serviceToken('G2G', 'tenant-g2g-dedup');
        $payload = [
            'source_product' => 'G2G',
            'dedup_key' => 'g2g_competency_relationship_candidates:501:2026-12-22 10:00:00',
            'relationship' => $this->jobRoleRequiresCompetency(),
        ];

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-g2g-dedup/ingest/relationship', $payload)
            ->assertOk()->assertJsonPath('status', 'processed');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-g2g-dedup/ingest/relationship', $payload)
            ->assertOk()->assertJsonPath('status', 'deduped');

        $this->assertSame(1, DB::table('relationship_recommendations')->where('tenant_id', 'tenant-g2g-dedup')->count());
    }

    // ---------------------------------------------------------------
    // 6. Tenant isolation
    // ---------------------------------------------------------------

    public function test_a_tenant_mismatch_between_the_service_token_and_the_route_is_rejected(): void
    {
        $token = $this->serviceToken('G2G', 'tenant-g2g-41');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/some-other-tenant/ingest/relationship', [
                'source_product' => 'G2G',
                'dedup_key' => 'k1',
                'relationship' => $this->jobRoleRequiresCompetency(),
            ])
            ->assertStatus(403);

        $this->assertSame(0, DB::table('relationship_recommendations')->count());
    }

    // ---------------------------------------------------------------
    // 7. Source-product authentication mismatch
    // ---------------------------------------------------------------

    public function test_a_g2g_token_claiming_source_product_k12_is_rejected(): void
    {
        $token = $this->serviceToken('G2G', 'tenant-g2g-41');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-g2g-41/ingest/relationship', [
                'source_product' => 'K-12',
                'dedup_key' => 'k1',
                'relationship' => $this->jobRoleRequiresCompetency(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'source_product_mismatch');

        $this->assertSame(0, DB::table('relationship_recommendations')->count());
    }

    public function test_a_k12_token_claiming_source_product_g2g_is_also_rejected(): void
    {
        $token = $this->serviceToken('K-12', 'tenant-k12-1');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-k12-1/ingest/relationship', [
                'source_product' => 'G2G',
                'dedup_key' => 'k1',
                'relationship' => $this->jobRoleRequiresCompetency(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'source_product_mismatch');
    }
}
