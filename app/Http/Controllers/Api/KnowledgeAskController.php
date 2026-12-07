<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Ai\AiGateway;
use App\Domain\Ai\AiRequest;
use App\Domain\ContextGraph\ContextGraphService;
use App\Domain\GraphRag\GraphRagContextBuilder;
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
 * directly instead, now via GraphRagContextBuilder (Phase 1 KG/CG), which
 * wraps the same two RetrievalService calls and adds graph-sourced and
 * (when subjectType/subjectId are given) Context Graph documents on top.
 * ADDITIVE BY CONSTRUCTION: when the graph has no match for the query and
 * no subject is named, GraphRagContextBuilder's output is exactly what the
 * old array_merge() produced, so this change is a strict superset for every
 * existing caller.
 */
final class KnowledgeAskController extends Controller
{
    private const SERVICE = 'knowledge_ask';

    public function ask(Request $request, string $tenantId, GraphRagContextBuilder $graphRag, AiGateway $ai): JsonResponse
    {
        $query = trim((string) $request->input('query', ''));

        if ($query === '') {
            return response()->json(['error' => 'query_required'], 422);
        }

        $subjectType = $request->input('subjectType');
        $subjectId = $request->input('subjectId');

        $options = (is_string($subjectType) && in_array($subjectType, ContextGraphService::SUBJECT_TYPES, true) && is_string($subjectId) && $subjectId !== '')
            ? ['subjectType' => $subjectType, 'subjectId' => $subjectId]
            : [];

        $documents = $graphRag->build($tenantId, $query, $options);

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
                        . 'in the retrieved context.',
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

        return response()->json([
            'query' => $query,
            'documentsFound' => count($documents),
            'answer' => trim((string) $json['answer']),
            'answerStatus' => count($documents) === 0 ? 'ok_no_evidence' : 'ok',
            'sources' => $this->sources($documents),
        ]);
    }

    private const SCHEMA = ['answer' => 'string, 2-5 sentences, json'];

    /**
     * The evidence behind an answer, named rather than just counted — a
     * reader told "3 documents were found" has no way to check any of them.
     * Order-preserving, 1:1 with $documents (GraphRagContextBuilder::dedupe()
     * already decided that order), content trimmed to a citation-sized
     * excerpt rather than the full retrieved text.
     *
     * @param  array<int, array{id:string,type:string,content:string,score:float}>  $documents
     * @return array<int, array{id:string,type:string,score:float,excerpt:string}>
     */
    private function sources(array $documents): array
    {
        return array_map(static function (array $d): array {
            $content = (string) ($d['content'] ?? '');
            $excerpt = mb_strlen($content) > 160 ? mb_substr($content, 0, 160).'…' : $content;

            return [
                'id' => (string) ($d['id'] ?? ''),
                'type' => (string) ($d['type'] ?? ''),
                'score' => (float) ($d['score'] ?? 0.0),
                'excerpt' => $excerpt,
            ];
        }, $documents);
    }
}
