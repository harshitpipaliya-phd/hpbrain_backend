<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Jwt;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Phase 1 KG/CG — knowledge/{tenantId}/ask now retrieves through
 * GraphRagContextBuilder instead of RetrievalService alone. AI_PROVIDER is
 * unset in this suite (phpunit.xml), so every assertion here is about
 * RETRIEVAL (documentsFound), never about a generated answer — the AI step
 * itself is already covered by KnowledgeAskController's own existing tests.
 */
final class KnowledgeAskGraphGroundingTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-ask-grounding';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();

        DB::table('hpbrain_signals')->insert([
            'id' => 'sig-ask-1', 'tenant_id' => self::TENANT, 'source' => 'test',
            'classification' => 'ctx-rag-unique-marker', 'created_by' => 'system',
            'created_date' => '2026-08-01 00:00:00',
        ]);
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-1', 'tenantId' => self::TENANT, 'role' => 'admin',
        ])];
    }

    public function test_a_query_matching_a_real_signal_is_grounded_by_the_graph(): void
    {
        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', ['query' => 'ctx-rag-unique-marker'])
            ->assertOk()
            ->json();

        self::assertGreaterThan(0, $body['documentsFound'], 'the seeded signal must be found through the graph, with no knowledge-library documents in play at all');
        self::assertSame('ai_not_configured', $body['answerStatus']);
    }

    public function test_a_query_matching_nothing_behaves_exactly_as_before(): void
    {
        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', ['query' => 'no-such-term-anywhere-zzz'])
            ->assertOk()
            ->json();

        self::assertSame(0, $body['documentsFound']);
    }

    public function test_a_blank_query_is_still_rejected(): void
    {
        $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', ['query' => ''])
            ->assertStatus(422)
            ->assertJson(['error' => 'query_required']);
    }
}
