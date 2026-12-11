<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Ai\AiProvider;
use App\Domain\Ai\AiRequest;
use App\Domain\Ai\AiResponse;
use App\Support\Jwt;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Phase 1 KG/CG follow-up — knowledge/{tenantId}/ask's retrieved $documents
 * were computed and counted (documentsFound) but never returned, so a reader
 * had no way to see WHICH evidence backed an answer. These tests reach the
 * `ok`/`ok_no_evidence` branches (unlike KnowledgeAskGraphGroundingTest, which
 * runs with AI_PROVIDER="" and only ever observes `ai_not_configured`) by
 * binding a fake AiProvider, the same way CoachVerbTest/AiGatewayQuotaTest do.
 *
 * Shared Evidence Contract follow-up — `sources` now reflects what the model
 * actually cited (EvidenceCitationBuilder, wrapping GroundedClaims), not
 * everything retrieved. The default fake model below echoes back every id it
 * was shown in RETRIEVED CONTEXT as `evidenceRefs`, so the pre-existing
 * "one source per document found" intent still holds for a model that cites
 * honestly; test_a_fabricated_citation_is_dropped_not_substituted below
 * covers the new, deliberately-changed behaviour for one that does not.
 */
final class KnowledgeAskSourcesTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-ask-sources';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();

        DB::table('hpbrain_signals')->insert([
            'id' => 'sig-src-1', 'tenant_id' => self::TENANT, 'source' => 'test',
            'classification' => 'sources-unique-marker', 'created_by' => 'system',
            'created_date' => '2026-08-01 00:00:00',
        ]);
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-1', 'tenantId' => self::TENANT, 'role' => 'admin',
        ])];
    }

    /**
     * Same device KnowledgeAskGraphGroundingTest/CoachVerbTest use:
     * `brain.ai.provider` is '' under phpunit, so AiGateway::isConfigured()
     * is false until a named provider is bound.
     *
     * $answerJson may already carry its own `evidenceRefs` (for a test that
     * wants to control citation behaviour explicitly, e.g. a fabricated id);
     * otherwise every id shown in RETRIEVED CONTEXT is echoed back, so a
     * model that cites honestly still cites everything it was given.
     */
    private function withModel(string $answerJson): void
    {
        config(['brain.ai.provider' => 'test-provider']);

        $this->app->instance(AiProvider::class, new class($answerJson) implements AiProvider
        {
            public function __construct(private string $body)
            {
            }

            public function complete(AiRequest $request): AiResponse
            {
                $decoded = json_decode($this->body, true);

                if (is_array($decoded) && ! isset($decoded['evidenceRefs'])) {
                    preg_match_all('/\[\S+ ([^\]]+)\]/', $request->userPrompt, $matches);
                    $decoded['evidenceRefs'] = array_values(array_unique($matches[1] ?? []));

                    return new AiResponse(content: (string) json_encode($decoded), model: 'test-model-1');
                }

                return new AiResponse(content: $this->body, model: 'test-model-1');
            }
        });
    }

    public function test_the_ok_response_carries_one_source_per_document_found(): void
    {
        $this->withModel('{"answer":"grounded answer"}');

        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', ['query' => 'sources-unique-marker'])
            ->assertOk()
            ->json();

        self::assertSame('ok', $body['answerStatus']);
        self::assertGreaterThan(0, $body['documentsFound']);
        self::assertArrayHasKey('sources', $body);
        self::assertCount($body['documentsFound'], $body['sources']);
        self::assertSame(['id', 'type', 'score', 'excerpt'], array_keys($body['sources'][0]));
    }

    public function test_every_source_excerpt_is_capped_at_about_160_characters(): void
    {
        $this->withModel('{"answer":"grounded answer"}');

        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', ['query' => 'sources-unique-marker'])
            ->assertOk()
            ->json();

        foreach ($body['sources'] as $source) {
            self::assertLessThanOrEqual(161, mb_strlen($source['excerpt']), 'excerpt must be truncated to 160 chars plus the ellipsis');
        }
    }

    public function test_ok_no_evidence_still_returns_an_empty_sources_array(): void
    {
        $this->withModel('{"answer":"I cannot find anything on that"}');

        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', ['query' => 'no-such-term-anywhere-zzz'])
            ->assertOk()
            ->json();

        self::assertSame('ok_no_evidence', $body['answerStatus']);
        self::assertSame(0, $body['documentsFound']);
        self::assertSame([], $body['sources']);
    }

    public function test_ai_not_configured_response_still_has_no_sources_key(): void
    {
        // No withModel() call: `brain.ai.provider` stays '' (phpunit.xml default).
        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', ['query' => 'sources-unique-marker'])
            ->assertOk()
            ->json();

        self::assertSame('ai_not_configured', $body['answerStatus']);
        self::assertArrayNotHasKey('sources', $body);
    }

    /**
     * The behaviour change EvidenceCitationBuilder exists for: a citation
     * the model invented (never shown in RETRIEVED CONTEXT) is dropped, not
     * substituted with "cite everything" the way AiController::summarizeEvidence()
     * used to. The real, retrieved evidence is still found and counted —
     * only the fabricated id fails to become a source.
     */
    public function test_a_fabricated_citation_is_dropped_not_substituted(): void
    {
        $this->withModel('{"answer":"grounded answer","evidenceRefs":["fabricated-id-not-in-context"]}');

        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', ['query' => 'sources-unique-marker'])
            ->assertOk()
            ->json();

        self::assertSame('ok', $body['answerStatus']);
        self::assertGreaterThan(0, $body['documentsFound'], 'the signal was still genuinely retrieved');
        self::assertSame([], $body['sources'], 'a fabricated id must never become a source');
    }

    public function test_the_ok_response_carries_a_retrieval_trace_id_and_an_empty_conflicts_list(): void
    {
        $this->withModel('{"answer":"grounded answer"}');

        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', ['query' => 'sources-unique-marker'])
            ->assertOk()
            ->json();

        self::assertArrayHasKey('retrievalTraceId', $body);
        self::assertNotSame('', $body['retrievalTraceId']);
        self::assertSame([], $body['conflicts'], 'a single retrieval pass cannot produce a conflict today - see EvidenceOrchestrator::detectConflicts()');
    }
}
