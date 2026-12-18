<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Ai\AiGateway;
use App\Domain\Ai\AiRequest;
use App\Domain\AiIntelligence\Support\AiAuditLogger;
use App\Domain\Authorization\Role;
use App\Domain\GraphRag\EvidenceBudget;
use App\Domain\GraphRag\EvidenceBudgetEnforcer;
use App\Domain\GraphRag\EvidenceCitationBuilder;
use App\Domain\GraphRag\EvidenceOrchestrator;
use App\Domain\GraphRag\RagEvidenceItem;
use App\Domain\GraphRag\RagEvidenceResult;
use App\Domain\SharedContext\ContextAssemblyContract;
use App\Domain\SharedContext\ContextObject;
use App\Domain\SharedContext\Rejected;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Phase 6's first real caller. RetrievalService and AiGateway::completeWithRag()
 * were both fixed earlier this session and had zero callers anywhere in the
 * app — fixing them made them correct, not used. This is "ask a question
 * against your org's knowledge": Knowledge Library documents and
 * Organizational Memory (learnings/mental models/ESO definitions) are
 * retrieved first, then AiGateway::completeWithRag() is told to answer only
 * from what was retrieved.
 *
 * Deliberately NOT through RagService — that class's own retrieve() only
 * ever calls searchEntities() (signal/evidence/decision/capability), never
 * searchDocuments()/searchMemory(), so it would silently answer from the
 * wrong sources for a "knowledge" question. RetrievalService is called
 * directly instead, now via EvidenceOrchestrator (shared Evidence Contract),
 * which wraps GraphRagContextBuilder — itself unchanged, still the one
 * authoritative source for which documents survive, in what order, with
 * what score — and enriches each surviving item with the RagEvidenceItem
 * shape (identity, provenance, authorization trail) before anything is
 * shown to the model or to this endpoint's caller.
 *
 * CITATIONS NOW REFLECT WHAT THE MODEL ACTUALLY CITED, NOT EVERYTHING
 * RETRIEVED. The model is asked for evidenceRefs alongside its answer;
 * EvidenceCitationBuilder validates those refs against the real evidence
 * ids supplied (wrapping GroundedClaims — a fabricated or uncited ref is
 * dropped, never substituted with "cite everything"). `documentsFound` and
 * the ai_not_configured/ok_no_evidence/ai_call_failed/ai_response_not_json
 * branches are otherwise unchanged — this is additive, not a replacement of
 * the existing response contract.
 *
 * SHARED CONTEXT GRAPH — FAIL CLOSED, NEVER BROADENED. When a caller names a
 * subject, `ContextAssemblyContract::assemble()` re-verifies it (tenant-
 * scoped) before it reaches `EvidenceOrchestrator`. An `unauthorized` or
 * `ambiguous_scope` rejection returns immediately — it NEVER falls through to
 * a broader, still-answerable, subject-less retrieval; that would turn a
 * denied request into a different one that still returns something. Only
 * `not_found` (the entity genuinely doesn't exist — no authorization concern)
 * falls through to the same subject-less retrieval that already runs when no
 * subject is named at all. See
 * `docs/context-graph/SHARED_CONTEXT_CONTRACT_V1.md`'s fail-closed rule.
 */
final class KnowledgeAskController extends Controller
{
    private const SERVICE = 'knowledge_ask';

    public function ask(
        Request $request,
        string $tenantId,
        ContextAssemblyContract $contextAssembler,
        EvidenceOrchestrator $orchestrator,
        EvidenceCitationBuilder $citationBuilder,
        EvidenceBudgetEnforcer $budgetEnforcer,
        AiAuditLogger $auditLogger,
        AiGateway $ai,
    ): JsonResponse {
        $requestStartedAt = microtime(true);

        $query = trim((string) $request->input('query', ''));

        if ($query === '') {
            return response()->json(['error' => 'query_required'], 422);
        }

        // Never the raw route-bound string — EnsureTenantScope already
        // guarantees the two match, but this is the one consistent source
        // of truth every other call in this method should read from.
        $verifiedTenantId = $this->tenantId($request);

        // Baseline role/roleCategory, resolved unconditionally — previously
        // only the subject-named branch below ever populated these, so the
        // common no-subject request never carried a roleCategory into
        // EvidenceOrchestrator::build() at all. The subject-named branch's
        // optionsFromContext() still runs afterward and overwrites these
        // with the same values plus the subject fields — no behavior change
        // there.
        $callerRole = $request->attributes->get('auth.role');

        $options = array_filter([
            'role' => $callerRole,
            'roleCategory' => Role::tryFromName($callerRole)?->category(),
        ], static fn (mixed $value): bool => $value !== null);

        $subjectType = $request->input('subjectType');
        $subjectId = $request->input('subjectId');
        $hasSubjectType = is_string($subjectType) && $subjectType !== '';
        $hasSubjectId = is_string($subjectId) && $subjectId !== '';

        if ($hasSubjectType || $hasSubjectId) {
            $context = $contextAssembler->assemble([
                'tenant_id' => $verifiedTenantId,
                'user_id' => $this->actorId($request),
                'role' => $request->attributes->get('auth.role'),
                'entity_type' => $hasSubjectType ? $subjectType : null,
                'entity_id' => $hasSubjectId ? $subjectId : null,
            ]);

            if ($context instanceof Rejected) {
                $failClosedResponse = $this->failClosedResponse($context, $query);

                if ($failClosedResponse !== null) {
                    return $failClosedResponse;
                }

                // Rejected::NOT_FOUND only, reaching here: the entity
                // genuinely doesn't exist, which is not an authorization
                // concern. $options stays [] — general, non-entity-specific
                // retrieval proceeds, the same baseline as no subject named
                // at all. Never a "broadened" scope: it's the same scope
                // this exact request would have had if no subject had been
                // given in the first place.
            } else {
                // A failed graph lookup cannot establish that the selected
                // subject belongs to this tenant. Do not retrieve evidence
                // using an unverified subject when the graph is unavailable.
                foreach ($context->knowledgeRefs as $reference) {
                    if (($reference['source'] ?? null) === 'graph_unavailable') {
                        return response()->json([
                            'query' => $query,
                            'documentsFound' => 0,
                            'answer' => null,
                            'answerStatus' => 'context_unavailable',
                            'traceId' => $context->traceId,
                        ], 503);
                    }
                }
                $options = $this->optionsFromContext($context);
            }
        }

        $evidence = $orchestrator->build($verifiedTenantId, $query, $options);
        $evidence = $this->escalateBudgetIfRoundTripAtRisk($evidence, $verifiedTenantId, $requestStartedAt, $budgetEnforcer, $auditLogger);
        $documents = $this->toLegacyDocuments($evidence);

        if (! $ai->isConfigured()) {
            return response()->json([
                'query' => $query,
                'documentsFound' => count($documents),
                'answer' => null,
                'answerStatus' => 'ai_not_configured',
                'truncated' => $evidence->truncated,
                'truncationReasons' => $evidence->truncationReasons,
            ]);
        }

        try {
            $response = $ai->completeWithRag(
                $verifiedTenantId,
                $this->actorId($request),
                self::SERVICE,
                new AiRequest(
                    systemPrompt: 'You answer questions about this organization using only the knowledge '
                        . 'documents and organizational memory given to you. Never invent a fact not present '
                        . 'in the retrieved context. Also return evidenceRefs: the exact ids (shown in brackets '
                        . 'in RETRIEVED CONTEXT) of the items you actually used to answer. Never invent an id.',
                    userPrompt: $query,
                    responseSchema: self::SCHEMA,
                    maxTokens: 700,
                    temperature: 0.2,
                ),
                ['documents' => $documents],
            );
        } catch (Throwable $e) {
            return response()->json([
                'query' => $query,
                'documentsFound' => count($documents),
                'answer' => null,
                'answerStatus' => 'ai_call_failed',
                'truncated' => $evidence->truncated,
                'truncationReasons' => $evidence->truncationReasons,
            ]);
        }

        // Nothing retrieved: the gateway made no model call. Say so plainly
        // rather than reporting a malformed AI response.
        if ($response->finishReason === 'no_context') {
            return response()->json([
                'query' => $query,
                'documentsFound' => 0,
                'answer' => null,
                'answerStatus' => 'ok_no_evidence',
                'sources' => [],
                'truncated' => $evidence->truncated,
                'truncationReasons' => $evidence->truncationReasons,
            ]);
        }

        $json = $response->json();

        if ($json === null || ! isset($json['answer'])) {
            return response()->json([
                'query' => $query,
                'documentsFound' => count($documents),
                'answer' => null,
                'answerStatus' => 'ai_response_not_json',
                'truncated' => $evidence->truncated,
                'truncationReasons' => $evidence->truncationReasons,
            ]);
        }

        $claimedRefs = array_values(array_filter((array) ($json['evidenceRefs'] ?? []), 'is_string'));
        $citationResult = $citationBuilder->buildFromEvidenceResult($claimedRefs, $evidence);

        return response()->json([
            'query' => $query,
            'documentsFound' => count($documents),
            'answer' => trim((string) $json['answer']),
            'answerStatus' => count($documents) === 0 ? 'ok_no_evidence' : 'ok',
            'sources' => $this->sources($citationResult['citations']),
            'truncated' => $evidence->truncated,
            'truncationReasons' => $evidence->truncationReasons,
            'conflicts' => array_map(static fn ($c) => $c->toArray(), $evidence->conflicts),
            'retrievalTraceId' => $evidence->retrievalTraceId,
        ]);
    }

    /**
     * `unauthorized`/`ambiguous_scope` → an explicit, immediate rejection —
     * never a fallback to broader retrieval. `null` return means "not one
     * of those two" (i.e. `not_found`), which the caller handles by falling
     * through instead.
     */
    private function failClosedResponse(Rejected $context, string $query): ?JsonResponse
    {
        return match ($context->reason) {
            Rejected::UNAUTHORIZED => response()->json([
                'query' => $query,
                'documentsFound' => 0,
                'answer' => null,
                'answerStatus' => 'unauthorized_entity',
                'sources' => [],
            ], 403),
            Rejected::AMBIGUOUS_SCOPE => response()->json([
                'query' => $query,
                'documentsFound' => 0,
                'answer' => null,
                'answerStatus' => 'ambiguous_scope',
                'sources' => [],
            ], 422),
            default => null,
        };
    }

    /**
     * The tenant-re-verified subject, plus the additive fields
     * `EvidenceOrchestrator::build()` already accepts (role/roleCategory/
     * module/situation) — recorded for provenance, never used to filter or
     * re-rank retrieval.
     *
     * @return array{subjectType?: string, subjectId?: string, role?: string, roleCategory?: string, module?: string, situation?: string}
     */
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
     * Generation-phase escalation of the end-to-end wall-clock budget.
     * `EvidenceOrchestrator::build()` already enforces its own
     * retrieval-phase budgets; this catches the case where retrieval alone
     * was fast but has already used more than half the total round-trip
     * budget, so proceeding to generation with the full evidence set risks
     * blowing it. Re-trims to the degraded cap before the prompt is built —
     * trim and still answer, never reject outright.
     */
    private function escalateBudgetIfRoundTripAtRisk(
        RagEvidenceResult $evidence,
        string $tenantId,
        float $requestStartedAt,
        EvidenceBudgetEnforcer $budgetEnforcer,
        AiAuditLogger $auditLogger,
    ): RagEvidenceResult {
        $budget = EvidenceBudget::fromConfig();
        $elapsedMs = (int) round((microtime(true) - $requestStartedAt) * 1000);

        if ($elapsedMs <= intdiv($budget->maxRoundTripWallClockMs, 2) || count($evidence->items) <= $budget->degradedItems) {
            return $evidence;
        }

        $outcome = $budgetEnforcer->apply(
            $evidence->items,
            $budget,
            $budget->degradedItems,
            ['generation_wall_clock_budget_at_risk'],
        );

        $survivingEvidenceIds = array_flip(array_map(
            static fn (RagEvidenceItem $i): string => $i->evidenceId,
            $outcome->items,
        ));

        $conflicts = array_values(array_filter(
            $evidence->conflicts,
            static function ($conflict) use ($survivingEvidenceIds): bool {
                foreach ($conflict->conflictingEvidenceIds as $id) {
                    if (! isset($survivingEvidenceIds[$id])) {
                        return false;
                    }
                }

                return true;
            },
        ));

        $auditLogger->record(AiAuditLogger::EVIDENCE_TRUNCATED, null, [
            'tenant_id' => $tenantId,
            'actor_type' => 'system',
            'related_type' => 'RagEvidenceResult',
            'related_id' => $evidence->retrievalTraceId,
            'payload' => [
                'reasons' => $outcome->truncationReasons,
                'droppedEvidenceIds' => $outcome->droppedEvidenceIds,
                'originalItemCount' => $outcome->originalItemCount,
                'survivingItemCount' => count($outcome->items),
                'estimatedTokens' => $outcome->estimatedTokens,
                'stage' => 'generation_escalation',
            ],
        ]);

        return new RagEvidenceResult(
            $outcome->items,
            $conflicts,
            $evidence->retrievalTraceId,
            true,
            array_values(array_unique([...$evidence->truncationReasons, ...$outcome->truncationReasons])),
        );
    }

    private const SCHEMA = [
        'answer' => 'string, 2-5 sentences, json',
        'evidenceRefs' => ['string, ids of the evidence items actually used, exactly as given — never invent one'],
    ];

    /**
     * The exact {id,type,content,score} shape AiGateway::completeWithRag()
     * and every pre-existing caller already expect — reconstructed from
     * each RagEvidenceItem's own preserved originalId/originalType, using
     * the evidenceId (not the raw row id) as the id shown to the model, so
     * a citation the model returns can be validated against the same id
     * space EvidenceCitationBuilder checks it against.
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

    /**
     * The evidence actually cited, named rather than just counted — a
     * reader told "3 documents were found" has no way to check any of them.
     * Content trimmed to a citation-sized excerpt rather than the full
     * retrieved text.
     *
     * @param  array<int, RagEvidenceItem>  $citations
     * @return array<int, array{id:string,type:string,score:float,excerpt:string}>
     */
    private function sources(array $citations): array
    {
        return array_map(static function (RagEvidenceItem $item): array {
            $content = $item->evidenceContent;
            $excerpt = mb_strlen($content) > 160 ? mb_substr($content, 0, 160).'…' : $content;

            return [
                'id' => $item->evidenceId,
                'type' => (string) ($item->provenanceMetadata['originalType'] ?? $item->evidenceType),
                'score' => $item->relevanceScore,
                'excerpt' => $excerpt,
            ];
        }, $citations);
    }
}
