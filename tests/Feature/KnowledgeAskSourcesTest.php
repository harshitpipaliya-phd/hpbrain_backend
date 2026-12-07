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

    /** Same device KnowledgeAskGraphGroundingTest/CoachVerbTest use: `brain.ai.provider` is '' under phpunit, so AiGateway::isConfigured() is false until a named provider is bound. */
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
}
