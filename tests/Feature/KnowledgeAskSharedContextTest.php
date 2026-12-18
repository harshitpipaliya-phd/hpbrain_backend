<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\SharedContext\ContextAssemblyContract;
use App\Domain\SharedContext\ContextObject;
use App\Domain\SharedContext\Rejected;
use App\Support\Jwt;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * `KnowledgeAskController::ask()`'s Shared Context Graph wiring — proves the
 * fail-closed rule (`SHARED_CONTEXT_CONTRACT_V1.md`): an authorization
 * failure never silently becomes a broader, still-answerable request.
 *
 * `unauthorized` is never actually produced by EB's own `ContextAssembler`
 * (cross-tenant entity lookups answer `not_found`, by design — see that
 * class's docblock) — so the `unauthorized` branch is exercised against a
 * bound fake `ContextAssemblyContract` for this one test, to prove the
 * controller's own handling is correct independently of whether anything in
 * this product can currently trigger it.
 */
final class KnowledgeAskSharedContextTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-ask-shared-context';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-1', 'tenantId' => self::TENANT, 'role' => 'admin',
        ])];
    }

    public function test_an_unauthorized_subject_is_rejected_outright_never_falling_back_to_general_retrieval(): void
    {
        $this->app->bind(ContextAssemblyContract::class, fn () => new class implements ContextAssemblyContract {
            public function assemble(array $scope, array $hints = []): ContextObject|Rejected
            {
                return new Rejected(Rejected::UNAUTHORIZED);
            }

            public function historyFor(string $tenantId, string $decisionId): array
            {
                return [];
            }
        });

        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', [
                'query' => 'anything',
                'subjectType' => 'Person',
                'subjectId' => '1',
            ])
            ->assertStatus(403)
            ->json();

        self::assertSame('unauthorized_entity', $body['answerStatus']);
        self::assertNull($body['answer']);
        self::assertSame(0, $body['documentsFound'], 'a denied request must retrieve nothing — not a broader, subject-less answer');
    }

    public function test_entity_type_without_entity_id_is_an_explicit_ambiguous_scope_rejection(): void
    {
        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', [
                'query' => 'anything',
                'subjectType' => 'Organization',
                // subjectId deliberately omitted
            ])
            ->assertStatus(422)
            ->json();

        self::assertSame('ambiguous_scope', $body['answerStatus']);
        self::assertNull($body['answer']);
        self::assertSame(0, $body['documentsFound']);
    }

    public function test_graph_failure_does_not_retrieve_for_an_unverified_subject(): void
    {
        $this->app->bind(ContextAssemblyContract::class, fn () => new class implements ContextAssemblyContract {
            public function assemble(array $scope, array $hints = []): ContextObject|Rejected
            {
                return new ContextObject(
                    contextSchemaVersion: 1, tenantId: $scope['tenant_id'], userId: $scope['user_id'],
                    sessionId: null, taskId: null, intentHint: null, role: 'admin', roleCategory: 'admin',
                    module: null, authorizationScope: [], entityType: 'Person', entityId: 'unverified',
                    knowledgeRefs: [['entityType' => 'Person', 'entityId' => 'unverified',
                        'tenantId' => $scope['tenant_id'], 'source' => 'graph_unavailable', 'verified' => false]],
                    knowledgeGraphSource: 'graph_unavailable', situation: null, decisionId: null,
                    decisionType: null, evidenceRefs: [], confidence: null, explanation: null,
                    sourceRecordRefs: [], assemblyTimestamp: '2026-01-01T00:00:00Z',
                    accessControlResult: 'tenant_scope', traceId: 'test-trace',
                );
            }

            public function historyFor(string $tenantId, string $decisionId): array
            {
                return [];
            }
        });

        $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', [
                'query' => 'anything', 'subjectType' => 'Person', 'subjectId' => 'unverified',
            ])
            ->assertStatus(503)
            ->assertJsonPath('answerStatus', 'context_unavailable')
            ->assertJsonPath('documentsFound', 0)
            ->assertJsonPath('traceId', 'test-trace');
    }

    public function test_a_nonexistent_subject_falls_through_to_general_retrieval_same_as_no_subject_at_all(): void
    {
        // not_found carries no authorization concern — the baseline,
        // subject-less retrieval is allowed to proceed, same as if no
        // subject had been named at all. Never an error, never a leak.
        $withBadSubject = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', [
                'query' => 'no-such-term-anywhere-zzz',
                'subjectType' => 'Organization',
                'subjectId' => 'wholly-imaginary-org',
            ])
            ->assertOk()
            ->json();

        $withNoSubject = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', [
                'query' => 'no-such-term-anywhere-zzz',
            ])
            ->assertOk()
            ->json();

        self::assertSame($withNoSubject['documentsFound'], $withBadSubject['documentsFound']);
        self::assertSame('ai_not_configured', $withBadSubject['answerStatus']);
    }

    public function test_the_callers_own_valid_subject_still_completes_successfully(): void
    {
        $body = $this->withHeaders($this->auth())
            ->postJson('/api/v1/knowledge/'.self::TENANT.'/ask', [
                'query' => 'anything',
                'subjectType' => 'Organization',
                'subjectId' => self::TENANT,
            ])
            ->assertOk()
            ->json();

        self::assertSame('ai_not_configured', $body['answerStatus']);
    }
}
