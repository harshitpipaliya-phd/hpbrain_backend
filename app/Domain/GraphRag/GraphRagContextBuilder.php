<?php

declare(strict_types=1);

namespace App\Domain\GraphRag;

use App\Domain\ContextGraph\ContextGraphService;
use App\Domain\Graph\GraphQueryPort;
use App\Domain\Graph\GraphRagDocuments;
use App\Domain\Graph\GraphVocabulary;
use App\Services\RetrievalService;

/**
 * Phase 1 KG/CG — the GraphRAG orchestrator: combines RetrievalService's
 * embeddings-based retrieval with GraphQueryPort's graph reads into one
 * grounded document set, in the same `{id,type,content,score}` shape
 * AiGateway::completeWithRag() already expects.
 *
 * WHY THIS DID NOT EXIST BEFORE. RetrievalService (embeddings) and
 * GraphQueryPort (the graph) were two unconnected subsystems — "GraphRAG"
 * existed only as docblock prose and as BuildsGraphRagNarrative, a
 * controller-only trait that turns a graph read into NARRATIVE TEXT for a
 * screen, not into a document set for ANOTHER prompt to be grounded on.
 * This class is the retrieval step; GraphRagDocuments (shared with that
 * trait) is the one place the graph-to-document conversion lives.
 *
 * THE LITERAL "CG + GraphRAG" WIRING. When $options names a subject,
 * ContextGraphService::build() is called and its four layers become
 * documents too — the concrete way Context Graph and GraphRAG "work
 * together" rather than two features that happen to share a tenant id.
 */
final class GraphRagContextBuilder
{
    /** How many graph search matches get a full reasoningTrail() walk. Keeps this bounded, same spirit as RetrievalService's own topK. */
    private const GRAPH_MATCH_LIMIT = 5;

    public function __construct(
        private readonly RetrievalService $retrieval,
        private readonly GraphQueryPort $graph,
        private readonly ContextGraphService $context,
    ) {
    }

    /**
     * @param  array{subjectType?: string, subjectId?: string}  $options
     * @return array<int, array{id:string,type:string,content:string,score:float}>
     */
    public function build(string $tenantId, string $query, array $options = []): array
    {
        $documents = array_merge(
            $this->retrieval->searchDocuments($tenantId, $query),
            $this->retrieval->searchMemory($tenantId, $query),
            $this->graphDocuments($tenantId, $query),
        );

        $subjectType = $options['subjectType'] ?? null;
        $subjectId = $options['subjectId'] ?? null;

        if ($subjectType !== null && $subjectId !== null && in_array($subjectType, ContextGraphService::SUBJECT_TYPES, true)) {
            $documents = array_merge(
                $documents,
                GraphRagDocuments::fromContextGraph($this->context->build($tenantId, $subjectType, $subjectId)),
            );
        }

        return $this->dedupe($documents);
    }

    /**
     * GraphQueryPort::search(), restricted to the intelligence family —
     * the labels reasoningTrail() can actually walk from — then a trail per
     * match, same conversion BuildsGraphRagNarrative's narrative endpoints
     * already use.
     *
     * @return array<int, array{id:string,type:string,content:string,score:float}>
     */
    private function graphDocuments(string $tenantId, string $query): array
    {
        $intelligenceLabels = array_keys(array_filter(
            GraphVocabulary::LABEL_FAMILY,
            fn (string $family): bool => $family === GraphVocabulary::FAMILY_INTELLIGENCE,
        ));

        $found = $this->graph->search($tenantId, $query, $intelligenceLabels);
        $matches = array_slice($found['results'] ?? [], 0, self::GRAPH_MATCH_LIMIT);

        $documents = [];

        foreach ($matches as $match) {
            $label = (string) ($match['label'] ?? '');
            $id = (string) ($match['properties']['id'] ?? '');

            if ($label === '' || $id === '') {
                continue;
            }

            $trail = $this->graph->reasoningTrail($tenantId, $label, $id);
            $documents = array_merge($documents, GraphRagDocuments::fromReasoningTrail($trail));
        }

        return $documents;
    }

    /**
     * De-duplicate by (type, id) across retrieval, graph-search and context
     * sources, first occurrence wins — RetrievalService's own results come
     * first in build() above, so a document already retrieved semantically
     * is not restated as a weaker, generic graph mention of the same entity.
     *
     * @param  array<int, array{id:string,type:string,content:string,score:float}>  $documents
     * @return array<int, array{id:string,type:string,content:string,score:float}>
     */
    private function dedupe(array $documents): array
    {
        $seen = [];
        $out = [];

        foreach ($documents as $document) {
            $key = $document['type'].':'.$document['id'];

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $out[] = $document;
        }

        return $out;
    }
}
