<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Ai\AiProvider;
use App\Domain\Ai\AiRequest;
use App\Domain\Ai\AiResponse;
use App\Domain\GraphRag\Evaluation\GraphRagEvaluationDataset;
use App\Support\Jwt;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Tests\Support\BuildsAiIntelligenceSchema;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Shared Graph RAG, Gap D — one real "EB organizational query" exercised
 * end to end over HTTP: Shared Context Graph authorization
 * (ContextAssemblyContract), hybrid graph+document evidence retrieval
 * (EvidenceOrchestrator, now with the role-category access gate, trim-and-
 * answer budgets, and a populated graphPath), and citation-backed
 * generation (EvidenceCitationBuilder/GroundedClaims) — all through the one
 * public endpoint a real caller would use.
 *
 * K-12 (next_lms_erp) and G2G (hp_erp) have no implementation of the Shared
 * Evidence Contract to run an equivalent "learning insight"/"competency
 * query" test against from this working tree — see
 * docs/shared-graph-rag/DEPENDENCY_GAPS.md. This is EB's own case only.
 */
final class EbOrganizationalQueryEndToEndTest extends TestCase
{
    use BuildsBrainSchema;
    use BuildsAiIntelligenceSchema;

    private const TENANT = 'tenant-eb-org-query';

    private const MARKER = 'eb-org-query-marker';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
        $this->buildAiIntelligenceSchema();

        $signalId = Uuid::uuid4()->toString();

        DB::table('hpbrain_signals')->insert([
            'id' => $signalId, 'tenant_id' => self::TENANT, 'source' => 'test',
            'classification' => self::MARKER, 'created_by' => 'system',
            'created_date' => '2026-08-01 00:00:00',
        ]);

        DB::table('hpbrain_evidence')->insert([
            'id' => Uuid::uuid4()->toString(), 'tenant_id' => self::TENANT, 'signal_id' => $signalId,
            'source' => 'erp.test', 'evidence_type' => 'observation',
            'content' => json_encode(['issue' => self::MARKER]),
            'provenance' => json_encode(['source' => 'erp']),
            'confidence' => 1.0, 'hash' => hash('sha256', $signalId), 'status' => 'active',
            'created_by' => 'system', 'created_date' => '2026-08-01 00:00:00',
        ]);

        DB::table('hpbrain_knowledge_assets')->insert([
            'id' => Uuid::uuid4()->toString(), 'tenant_id' => self::TENANT,
            'title' => self::MARKER, 'category' => 'policy',
            'content' => 'Document body mentioning '.self::MARKER.'.',
            'created_by' => 'system', 'created_date' => '2026-08-01 00:00:00',
        ]);
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-1', 'tenantId' => self::TENANT, 'role' => 'manager',
        ])];
    }

    /** Same device KnowledgeAskSourcesTest::withModel() uses. */
    private function withModel(): void
    {
        config(['brain.ai.provider' => 'test-provider']);

        $this->app->instance(AiProvider::class, new class implements AiProvider
        {
            public function complete(AiRequest $request): AiResponse
            {
                preg_match_all('/\[\S+ ([^\]]+)\]/', $request->userPrompt, $matches);
                $evidenceRefs = array_values(array_unique($matches[1] ?? []));

                return new AiResponse(
                    content: (string) json_encode(['answer' => 'grounded organizational answer', 'evidenceRefs' => $evidenceRefs]),
                    model: 'test-model-1',
                );
            }
        });
    }

    public function test_the_full_pipeline_answers_with_citations_and_truncation_fields(): void
    {
        $this->withModel();

        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', [
                'query' => self::MARKER,
                'subjectType' => 'Organization',
                'subjectId' => self::TENANT,
            ])
            ->assertOk()
            ->json();

        self::assertSame('ok', $body['answerStatus']);
        self::assertGreaterThan(0, $body['documentsFound']);
        self::assertNotEmpty($body['sources'], 'the manager role must see every source here — none of this fixture\'s evidence has a declared access floor');
        self::assertArrayHasKey('retrievalTraceId', $body);
        self::assertNotSame('', $body['retrievalTraceId']);

        // Additive budget-truncation fields, present on every branch now —
        // false/empty under the default budget with this small a fixture.
        self::assertArrayHasKey('truncated', $body);
        self::assertArrayHasKey('truncationReasons', $body);
        self::assertFalse($body['truncated']);
        self::assertSame([], $body['truncationReasons']);
    }

    public function test_a_tiny_evidence_budget_trims_the_result_through_the_full_http_pipeline(): void
    {
        $this->withModel();
        config(['graph_rag.budgets.max_evidence_items' => 1]);

        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', [
                'query' => self::MARKER,
                'subjectType' => 'Organization',
                'subjectId' => self::TENANT,
            ])
            ->assertOk()
            ->json();

        self::assertSame(1, $body['documentsFound'], 'the budget must have trimmed to exactly one surviving item');
        self::assertTrue($body['truncated']);
        self::assertContains('max_items_exceeded', $body['truncationReasons']);

        $row = DB::table('hpbrain_ai_audit_logs')
            ->where('tenant_id', self::TENANT)
            ->where('event_type', 'evidence.truncated')
            ->first();

        self::assertNotNull($row, 'the trim must be audited');
    }

    // --- Shared Evidence Contract Evaluation & Integration layer: the
    // versioned dataset's missing_data/ambiguous_scope cases, run over the
    // same real HTTP endpoint (incl. the jwt/tenant/permission:create
    // middleware stack) this class already exercises for its own fixture —
    // GraphRagEvaluationService (App\Domain\GraphRag\Evaluation) runs the
    // FULL dataset, but does so by replicating the pipeline directly rather
    // than over HTTP (see that class's own docblock for why); these two
    // cases specifically are re-proven here, end to end, through the real
    // route. ---

    private function datasetCase(string $caseType): array
    {
        foreach (GraphRagEvaluationDataset::cases() as $case) {
            if ($case['caseType'] === $caseType) {
                return $case;
            }
        }

        self::fail('GraphRagEvaluationDataset has no case of type '.$caseType);
    }

    public function test_the_datasets_missing_data_case_yields_ok_no_evidence_over_real_http(): void
    {
        $this->withModel();
        $case = $this->datasetCase('missing_data');

        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', ['query' => $case['query']])
            ->assertOk()
            ->json();

        self::assertSame($case['expectedAnswerStatus'], $body['answerStatus']);
        self::assertSame(0, $body['documentsFound']);
        self::assertSame([], $body['sources']);
    }

    public function test_the_datasets_ambiguous_scope_case_is_rejected_over_real_http(): void
    {
        $case = $this->datasetCase('ambiguous_scope');

        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', [
                'query' => $case['query'],
                'subjectType' => $case['subjectType'],
                // subjectId deliberately omitted, per the case definition.
            ])
            ->assertStatus(422)
            ->json();

        self::assertSame($case['expectedAnswerStatus'], $body['answerStatus']);
        self::assertNull($body['answer']);
        self::assertSame(0, $body['documentsFound']);
    }
}
