<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Ai\AiGateway;
use App\Domain\Ai\AiRequest;
use App\Domain\ContextGraph\ContextGraphService;
use App\Domain\GraphRag\EvidenceCitationBuilder;
use App\Domain\GraphRag\EvidenceOrchestrator;
use App\Domain\GraphRag\RagEvidenceItem;
use App\Domain\GraphRag\RagEvidenceResult;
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
 */
final class KnowledgeAskController extends Controller
{
    private const SERVICE = 'knowledge_ask';

    public function ask(
        Request $request,
        string $tenantId,
        EvidenceOrchestrator $orchestrator,
        EvidenceCitationBuilder $citationBuilder,
        AiGateway $ai,
    ): JsonResponse {
        $query = trim((string) $request->input('query', ''));

        if ($query === '') {
            return response()->json(['error' => 'query_required'], 422);
        }

        $subjectType = $request->input('subjectType');
        $subjectId = $request->input('subjectId');

        $options = (is_string($subjectType) && in_array($subjectType, ContextGraphService::SUBJECT_TYPES, true) && is_string($subjectId) && $subjectId !== '')
            ? ['subjectType' => $subjectType, 'subjectId' => $subjectId]
            : [];

        $evidence = $orchestrator->build($tenantId, $query, $options);
        $documents = $this->toLegacyDocuments($evidence);

        if (! $ai->isConfigured()) {
            return response()->json([
                'query' => $query,
                'documentsFound' => count($documents),
                'answer' => null,
                'answerStatus' => 'ai_not_configured',
            ]);
        }

        try {
            $response = $ai->completeWithRag(
                $tenantId,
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
            ]);
        }

        $json = $response->json();

        if ($json === null || ! isset($json['answer'])) {
            return response()->json([
                'query' => $query,
                'documentsFound' => count($documents),
                'answer' => null,
                'answerStatus' => 'ai_response_not_json',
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
            'conflicts' => array_map(static fn ($c) => $c->toArray(), $evidence->conflicts),
            'retrievalTraceId' => $evidence->retrievalTraceId,
        ]);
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
