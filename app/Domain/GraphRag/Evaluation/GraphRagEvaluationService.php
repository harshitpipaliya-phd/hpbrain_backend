<?php

declare(strict_types=1);

namespace App\Domain\GraphRag\Evaluation;

use App\Domain\Ai\AiGateway;
use App\Domain\Ai\AiRequest;
use App\Domain\Authorization\Role;
use App\Domain\GraphRag\EvidenceCitationBuilder;
use App\Domain\GraphRag\EvidenceOrchestrator;
use App\Domain\GraphRag\RagEvidenceItem;
use App\Domain\GraphRag\RagEvidenceResult;
use App\Domain\SharedContext\ContextAssemblyContract;
use App\Domain\SharedContext\ContextObject;
use App\Domain\SharedContext\Rejected;
use Throwable;

/**
 * Evaluation & Integration layer, Enterprise Brain. Replays
 * `GraphRagEvaluationDataset::cases()` through the REAL
 * `EvidenceOrchestrator` → citation-validation → `answerStatus` pipeline —
 * the exact call sequence `KnowledgeAskController::ask()` makes, reproduced
 * here rather than driven over HTTP, specifically so each case can inspect
 * the intermediate `RagEvidenceResult` directly (the HTTP response only ever
 * exposes evidence that survived CITATION validation in `sources[]`, which
 * is a strictly narrower set than everything genuinely retrieved — scoring
 * "retrieval relevance" needs the wider, pre-citation set).
 *
 * WHAT THIS DOES NOT EXERCISE. Because the pipeline is called directly
 * rather than over HTTP, route-level middleware (`jwt`, `tenant`,
 * `permission:create`) never runs here — those are already covered by
 * `tests/Feature/EbOrganizationalQueryEndToEndTest.php` and
 * `tests/Feature/GraphRag/EvidenceSecurityTest.php`. See
 * `docs/shared-graph-rag/EVALUATION_INTEGRATION_REPORT.md`'s "what is NOT
 * claimed" section.
 *
 * DETERMINISTIC BY CONSTRUCTION, NEVER A LIVE MODEL CALL. The caller (
 * `GraphRagEvaluateCommand`) binds the same echo-back fake `AiProvider`
 * `EbOrganizationalQueryEndToEndTest` uses — it echoes back every evidence
 * id shown to it in `[type id]` bracket notation, so a passing citation-
 * validity score here proves the MECHANISM (grounded ids survive, nothing
 * ungrounded is ever accepted), never that any particular model answers
 * faithfully. No live AI provider is ever called by this class.
 *
 * ONE DELIBERATE SUBSTITUTION, FOR ONE CASE TYPE ONLY. `caseType ===
 * 'unauthorized'` uses a locally-constructed fake `ContextAssemblyContract`
 * that always returns `Rejected::UNAUTHORIZED`, following the exact
 * precedent `KnowledgeAskSharedContextTest::
 * test_an_unauthorized_subject_is_rejected_outright_never_falling_back_to_general_retrieval()`
 * already set — because EB's own, real `ContextAssembler` never actually
 * produces that rejection (cross-tenant entity lookups answer `not_found`
 * by design; see that class's own docblock). Every other case runs against
 * the real, container-bound `ContextAssemblyContract`.
 */
final class GraphRagEvaluationService
{
    private const SERVICE = 'graphrag_evaluation';

    public function __construct(
        private readonly ContextAssemblyContract $contextAssembler,
        private readonly EvidenceOrchestrator $orchestrator,
        private readonly EvidenceCitationBuilder $citationBuilder,
        private readonly AiGateway $ai,
    ) {
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $cases  defaults to GraphRagEvaluationDataset::cases()
     */
    public function run(string $tenantId, ?array $cases = null): GraphRagEvaluationResult
    {
        $cases = $cases ?? GraphRagEvaluationDataset::cases();

        $results = array_map(
            fn (array $case): GraphRagEvaluationCaseResult => $this->runCase($tenantId, $case),
            $cases,
        );

        return new GraphRagEvaluationResult(GraphRagEvaluationDataset::DATASET_VERSION, $results);
    }

    private function runCase(string $tenantId, array $case): GraphRagEvaluationCaseResult
    {
        try {
            return $this->evaluate($tenantId, $case);
        } catch (Throwable $e) {
            return new GraphRagEvaluationCaseResult(
                caseId: (string) ($case['id'] ?? 'unknown'),
                caseType: (string) ($case['caseType'] ?? 'unknown'),
                workflowCategory: (string) ($case['workflowCategory'] ?? 'unknown'),
                retrievalRelevancePassed: false,
                missingEvidenceIds: $case['expectedEvidenceIds'] ?? [],
                citationValidityPassed: false,
                fabricatedRefsRejected: [],
                workflowSuccessPassed: false,
                expectedAnswerStatus: (string) ($case['expectedAnswerStatus'] ?? ''),
                actualAnswerStatus: 'exception',
                actualEvidenceIds: [],
                error: $e->getMessage(),
            );
        }
    }

    private function evaluate(string $tenantId, array $case): GraphRagEvaluationCaseResult
    {
        $caseId = (string) $case['id'];
        $caseType = (string) $case['caseType'];
        $workflowCategory = (string) $case['workflowCategory'];
        $query = (string) $case['query'];
        $expectedAnswerStatus = (string) ($case['expectedAnswerStatus'] ?? '');

        $callerRole = $case['callerRole'] ?? null;

        $options = array_filter([
            'role' => $callerRole,
            'roleCategory' => is_string($callerRole) ? Role::tryFromName($callerRole)?->category() : null,
        ], static fn (mixed $v): bool => $v !== null);

        $subjectType = $case['subjectType'] ?? null;
        $subjectId = $case['subjectId'] ?? null;
        $hasSubjectType = is_string($subjectType) && $subjectType !== '';
        $hasSubjectId = is_string($subjectId) && $subjectId !== '';

        if ($hasSubjectType || $hasSubjectId) {
            $context = $this->contextAssemblerFor($caseType)->assemble([
                'tenant_id' => $tenantId,
                'user_id' => 'graphrag-eval-harness',
                'role' => is_string($callerRole) ? $callerRole : null,
                'entity_type' => $hasSubjectType ? $subjectType : null,
                'entity_id' => $hasSubjectId ? $subjectId : null,
            ]);

            if ($context instanceof Rejected) {
                $forced = match ($context->reason) {
                    Rejected::UNAUTHORIZED => 'unauthorized_entity',
                    Rejected::AMBIGUOUS_SCOPE => 'ambiguous_scope',
                    default => null, // NOT_FOUND falls through to general retrieval, same as the controller.
                };

                if ($forced !== null) {
                    return new GraphRagEvaluationCaseResult(
                        caseId: $caseId,
                        caseType: $caseType,
                        workflowCategory: $workflowCategory,
                        // Retrieval/citation are never attempted on a fail-closed
                        // rejection — vacuously true, documented rather than
                        // silently defaulted. See this class's own docblock.
                        retrievalRelevancePassed: true,
                        missingEvidenceIds: [],
                        citationValidityPassed: true,
                        fabricatedRefsRejected: [],
                        workflowSuccessPassed: $forced === $expectedAnswerStatus,
                        expectedAnswerStatus: $expectedAnswerStatus,
                        actualAnswerStatus: $forced,
                        actualEvidenceIds: [],
                    );
                }
            } else {
                $options = $this->optionsFromContext($context);
            }
        }

        $evidence = $this->orchestrator->build($tenantId, $query, $options);
        $actualEvidenceIds = $evidence->evidenceIds();

        $expectedEvidenceIds = $case['expectedEvidenceIds'] ?? null;
        [$retrievalRelevancePassed, $missingEvidenceIds] = $this->scoreRetrievalRelevance(
            $caseType,
            $expectedEvidenceIds,
            $actualEvidenceIds,
        );

        $documents = $this->toLegacyDocuments($evidence);

        if (! $this->ai->isConfigured()) {
            // Should not happen under the harness's own bound fake provider —
            // handled honestly rather than assumed unreachable.
            return new GraphRagEvaluationCaseResult(
                caseId: $caseId, caseType: $caseType, workflowCategory: $workflowCategory,
                retrievalRelevancePassed: $retrievalRelevancePassed, missingEvidenceIds: $missingEvidenceIds,
                citationValidityPassed: true, fabricatedRefsRejected: [],
                workflowSuccessPassed: 'ai_not_configured' === $expectedAnswerStatus,
                expectedAnswerStatus: $expectedAnswerStatus, actualAnswerStatus: 'ai_not_configured',
                actualEvidenceIds: $actualEvidenceIds,
            );
        }

        $response = $this->ai->completeWithRag(
            $tenantId,
            'graphrag-eval-harness',
            self::SERVICE,
            new AiRequest(
                systemPrompt: 'You answer questions about this organization using only the knowledge '
                    .'documents and organizational memory given to you. Also return evidenceRefs: the exact '
                    .'ids (shown in brackets in RETRIEVED CONTEXT) of the items you actually used.',
                userPrompt: $query,
                responseSchema: [
                    'answer' => 'string',
                    'evidenceRefs' => ['string'],
                ],
                maxTokens: 700,
                temperature: 0.2,
            ),
            ['documents' => $documents],
        );

        if ($response->finishReason === 'no_context') {
            return new GraphRagEvaluationCaseResult(
                caseId: $caseId, caseType: $caseType, workflowCategory: $workflowCategory,
                retrievalRelevancePassed: $retrievalRelevancePassed, missingEvidenceIds: $missingEvidenceIds,
                citationValidityPassed: true, fabricatedRefsRejected: [],
                workflowSuccessPassed: 'ok_no_evidence' === $expectedAnswerStatus,
                expectedAnswerStatus: $expectedAnswerStatus, actualAnswerStatus: 'ok_no_evidence',
                actualEvidenceIds: $actualEvidenceIds,
            );
        }

        $json = $response->json();

        if ($json === null || ! isset($json['answer'])) {
            return new GraphRagEvaluationCaseResult(
                caseId: $caseId, caseType: $caseType, workflowCategory: $workflowCategory,
                retrievalRelevancePassed: $retrievalRelevancePassed, missingEvidenceIds: $missingEvidenceIds,
                citationValidityPassed: true, fabricatedRefsRejected: [],
                workflowSuccessPassed: 'ai_response_not_json' === $expectedAnswerStatus,
                expectedAnswerStatus: $expectedAnswerStatus, actualAnswerStatus: 'ai_response_not_json',
                actualEvidenceIds: $actualEvidenceIds,
            );
        }

        $claimedRefs = array_values(array_filter((array) ($json['evidenceRefs'] ?? []), 'is_string'));
        $citationResult = $this->citationBuilder->buildFromEvidenceResult($claimedRefs, $evidence);
        $citedIds = array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $citationResult['citations']);

        [$citationValidityPassed, $fabricatedRefsRejected] = $this->scoreCitationValidity(
            $claimedRefs,
            $actualEvidenceIds,
            $citedIds,
        );

        $actualAnswerStatus = count($documents) === 0 ? 'ok_no_evidence' : 'ok';

        return new GraphRagEvaluationCaseResult(
            caseId: $caseId,
            caseType: $caseType,
            workflowCategory: $workflowCategory,
            retrievalRelevancePassed: $retrievalRelevancePassed,
            missingEvidenceIds: $missingEvidenceIds,
            citationValidityPassed: $citationValidityPassed,
            fabricatedRefsRejected: $fabricatedRefsRejected,
            workflowSuccessPassed: $actualAnswerStatus === $expectedAnswerStatus,
            expectedAnswerStatus: $expectedAnswerStatus,
            actualAnswerStatus: $actualAnswerStatus,
            actualEvidenceIds: $actualEvidenceIds,
        );
    }

    /**
     * @param  array<int, string>|null  $expectedEvidenceIds
     * @param  array<int, string>  $actualEvidenceIds
     * @return array{0: bool, 1: array<int, string>}
     */
    private function scoreRetrievalRelevance(string $caseType, ?array $expectedEvidenceIds, array $actualEvidenceIds): array
    {
        if ($caseType === 'missing_data') {
            // The case's entire premise is "nothing exists" — relevance
            // passes only if retrieval genuinely found nothing, never
            // vacuously.
            return [$actualEvidenceIds === [], $actualEvidenceIds];
        }

        if ($expectedEvidenceIds === null || $expectedEvidenceIds === []) {
            return [true, []];
        }

        $missing = array_values(array_diff($expectedEvidenceIds, $actualEvidenceIds));

        return [$missing === [], $missing];
    }

    /**
     * Two real, re-checked invariants rather than an assumption that
     * `GroundedClaims` did its job: (1) nothing cited falls outside the
     * grounding set actually supplied (always true by construction — kept
     * as a live assertion, not a trusted given), and (2) nothing genuinely
     * grounded that the model claimed was wrongly dropped.
     *
     * @param  array<int, string>  $claimedRefs
     * @param  array<int, string>  $groundingIds
     * @param  array<int, string>  $citedIds
     * @return array{0: bool, 1: array<int, string>}
     */
    private function scoreCitationValidity(array $claimedRefs, array $groundingIds, array $citedIds): array
    {
        $citedButUngrounded = array_values(array_diff($citedIds, $groundingIds));
        $groundedButWronglyDropped = array_values(array_diff(array_intersect($claimedRefs, $groundingIds), $citedIds));
        $fabricatedRefsRejected = array_values(array_diff($claimedRefs, $groundingIds));

        return [$citedButUngrounded === [] && $groundedButWronglyDropped === [], $fabricatedRefsRejected];
    }

    private function contextAssemblerFor(string $caseType): ContextAssemblyContract
    {
        if ($caseType !== 'unauthorized') {
            return $this->contextAssembler;
        }

        return new class implements ContextAssemblyContract
        {
            public function assemble(array $scope, array $hints = []): ContextObject|Rejected
            {
                return new Rejected(Rejected::UNAUTHORIZED);
            }

            public function historyFor(string $tenantId, string $decisionId): array
            {
                return [];
            }
        };
    }

    /** @return array{subjectType?: string, subjectId?: string, role?: string, roleCategory?: string, module?: string, situation?: string} */
    private function optionsFromContext(ContextObject $context): array
    {
        return array_filter([
            'subjectType' => $context->entityType,
            'subjectId' => $context->entityId,
            'role' => $context->role,
            'roleCategory' => $context->roleCategory,
            'module' => $context->module,
            'situation' => $context->situation,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The exact {id,type,content,score} shape `AiGateway::completeWithRag()`
     * expects — identical to `KnowledgeAskController::toLegacyDocuments()`.
     *
     * @return array<int, array{id:string,type:string,content:string,score:float}>
     */
    private function toLegacyDocuments(RagEvidenceResult $evidence): array
    {
        return array_map(static fn (RagEvidenceItem $item): array => [
            'id' => $item->evidenceId,
            'type' => (string) ($item->provenanceMetadata['originalType'] ?? $item->evidenceType),
            'content' => $item->evidenceContent,
            'score' => $item->relevanceScore,
        ], $evidence->items);
    }
}
