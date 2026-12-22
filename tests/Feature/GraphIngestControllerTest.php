<?php

declare(strict_types=1);

namespace Tests\Feature;

use Firebase\JWT\JWT;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Self-Evolving KG — the new cross-product INGEST half of the bridge
 * (`AuthenticateCrossProductCaller` already had real, if untested, coverage
 * only for the human-JWT path via GraphQuarantineApiTest, and that test
 * uses `withoutMiddleware()`+`actingAs()` rather than a real service JWT).
 * This is the first test anywhere in this repo to exercise the actual
 * service-JWT verification path (`tryServiceToken()`) through the real
 * middleware stack, not a bypass.
 */
final class GraphIngestControllerTest extends TestCase
{
    use BuildsBrainSchema;

    private const SECRET = 'test-cross-product-secret';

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

    public function test_rejects_a_request_with_no_token(): void
    {
        $this->postJson('/api/v1/graph/tenant-k12/ingest/document', [
            'source_product' => 'K-12',
            'dedup_key' => 'k1',
            'document' => ['document_id' => 'd1', 'title' => 'T'],
        ])->assertStatus(401);
    }

    public function test_rejects_when_declared_source_product_does_not_match_the_authenticated_issuer(): void
    {
        // Token says K-12, body claims G2G — must be rejected regardless of
        // what the body says, since the body is a claim, not a fact.
        $token = $this->serviceToken('K-12', 'tenant-k12');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-k12/ingest/document', [
                'source_product' => 'G2G',
                'dedup_key' => 'mismatch-1',
                'document' => ['document_id' => 'd1', 'title' => 'T', 'content' => 'body'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'source_product_mismatch');
    }

    public function test_rejects_a_caller_not_in_the_allowed_callers_list(): void
    {
        $token = $this->serviceToken('EB', 'tenant-eb');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-eb/ingest/document', [
                'source_product' => 'K-12',
                'dedup_key' => 'k1',
                'document' => ['document_id' => 'd1', 'title' => 'T'],
            ])
            ->assertStatus(401);
    }

    public function test_rejects_a_tenant_mismatch_between_token_and_route(): void
    {
        $token = $this->serviceToken('K-12', 'tenant-k12');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/some-other-tenant/ingest/document', [
                'source_product' => 'K-12',
                'dedup_key' => 'k1',
                'document' => ['document_id' => 'd1', 'title' => 'T'],
            ])
            ->assertStatus(403);
    }

    public function test_processes_a_valid_document_payload_and_reports_real_counts(): void
    {
        $token = $this->serviceToken('K-12', 'tenant-k12-ingest');

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-k12-ingest/ingest/document', [
                'source_product' => 'K-12',
                'dedup_key' => 'content-master:1',
                'document' => [
                    'document_id' => 'doc-1',
                    'title' => 'Grade 9 Science Notes',
                    'content' => 'A full set of revision notes covering the unit.',
                    'document_type' => 'KnowledgeAsset',
                    'author' => 'Teacher One',
                    'summary' => 'Revision notes summary.',
                    'tags' => ['science', 'grade9'],
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('status', 'processed')
            ->assertJsonPath('result.entitiesCreated', 1);
    }

    public function test_a_retried_call_with_the_same_dedup_key_reports_deduped(): void
    {
        $token = $this->serviceToken('G2G', 'tenant-g2g-ingest');
        $payload = [
            'source_product' => 'G2G',
            'dedup_key' => 'g2g-ingestion-source:9',
            'document' => [
                'document_id' => 'doc-9',
                'title' => 'Policy Notice',
                'content' => 'A policy notice body with enough text to matter.',
                'document_type' => 'Policy',
            ],
        ];

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-g2g-ingest/ingest/document', $payload)
            ->assertOk()
            ->assertJsonPath('status', 'processed');

        // A FRESH request (new middleware pass, new container-resolved
        // GraphEnrichmentPipelineService instance since it's scoped() per
        // request in the real app — the in-process test client still goes
        // through the full HTTP kernel) — the persisted ingestion log, not
        // the in-memory hash, is what must catch this retry.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-g2g-ingest/ingest/document', $payload)
            ->assertOk()
            ->assertJsonPath('status', 'deduped');
    }

    public function test_rejects_an_empty_document_payload(): void
    {
        $token = $this->serviceToken('K-12', 'tenant-k12-empty');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-k12-empty/ingest/document', [
                'source_product' => 'K-12',
                'dedup_key' => 'k1',
                'document' => [],
            ])
            ->assertStatus(422);
    }

    public function test_connector_endpoint_processes_a_valid_payload(): void
    {
        $token = $this->serviceToken('G2G', 'tenant-g2g-connector');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph/tenant-g2g-connector/ingest/connector', [
                'source_product' => 'G2G',
                'dedup_key' => 'conn-1',
                'connector' => [
                    'source_id' => 'src-1',
                    'source_name' => 'Fixture Connector',
                    'records' => [
                        ['type' => 'Organization', 'id' => 'org-1', 'name' => 'Ministry Office', 'attributes' => ['email' => 'office@test.example']],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('status', 'processed')
            ->assertJsonPath('result.entitiesCreated', 1);
    }
}
