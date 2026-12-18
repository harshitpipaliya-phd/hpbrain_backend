<?php

declare(strict_types=1);

namespace App\Domain\GraphRag;

use App\Domain\AiIntelligence\Support\AiAuditLogger;
use App\Domain\ContextGraph\ContextGraphService;
use App\Domain\Graph\GraphBuilder;
use App\Domain\Graph\GraphQueryPort;
use App\Domain\Graph\GraphVocabulary;
use App\Services\RetrievalService;
use Ramsey\Uuid\Uuid;

/**
 * Enterprise Brain's Evidence Orchestrator — maps GraphRagContextBuilder's
 * existing, authoritative, already-deduped {id,type,content,score} list
 * into the shared RagEvidenceItem contract, with richer provenance and an
 * honest authorization trail. Sits BESIDE GraphRagContextBuilder, never
 * inside it: that class's return shape is load-bearing for 12 other
 * narrative controllers (BuildsGraphRagNarrative) and must not change.
 *
 * ZERO NEW RETRIEVAL CODE. Every fact this class adds comes from calling
 * RetrievalService/GraphQueryPort/ContextGraphService's own existing public
 * methods a second time (cheap, read-only, already-used queries) — never a
 * new query, never a new store. GraphRagContextBuilder::build() remains the
 * one authoritative source for WHICH items survive, in what order, with
 * what score; this class only enriches, never re-ranks or re-filters.
 *
 * AUTHORIZATION (correction #2): the only check this installation can make
 * today is tenant scope — RetrievalService and GraphQueryPort already
 * filter every query by $tenantId, and hpbrain_knowledge_assets has no
 * row-level ACL column to check beyond that. authorizationChecksPerformed
 * says exactly that, honestly, rather than implying a finer-grained check
 * that does not exist.
 */
final class EvidenceOrchestrator implements RagEvidenceContract
{
    /** Mirrors GraphRagContextBuilder::GRAPH_MATCH_LIMIT — same bound, same spirit. */
    private const GRAPH_MATCH_LIMIT = 5;

    private const PRODUCT_ID = 'enterprise_brain';

    /**
     * The exact 'type' labels RetrievalService::searchDocuments()/searchMemory()
     * themselves produce (RetrievalService.php: 'document' for
     * hpbrain_knowledge_assets; 'memory'/'mental_model'/'eso_definition' for
     * the three memory tables). A row that is ALSO represented as a graph
     * node (e.g. a Learning or KnowledgeAsset label) carries its OWN row id,
     * so a graph-sourced document in $documents can have the exact same
     * $id as a genuinely retrieval-sourced one while carrying a graph
     * vocabulary label ('Learning', 'KnowledgeAsset', ...) as its $originalType
     * instead. Only this exact set of labels may trust $retrievalIndex — an
     * id match alone is not enough, since an id is not type-scoped.
     */
    private const RETRIEVAL_SERVICE_TYPES = ['document', 'memory', 'mental_model', 'eso_definition'];

    public function __construct(
        private readonly GraphRagContextBuilder $graphRag,
        private readonly RetrievalService $retrieval,
        private readonly GraphQueryPort $graph,
        private readonly ContextGraphService $context,
        private readonly AiAuditLogger $auditLogger,
        private readonly EvidenceAccessGate $accessGate,
        private readonly EvidenceBudgetEnforcer $budgetEnforcer,
    ) {
    }

    public function retrieve(array $scope, string $query, array $hints = []): RagEvidenceResult|Rejected
    {
        $tenantId = trim((string) ($scope['tenantId'] ?? $scope['tenant_id'] ?? ''));
        if ($tenantId === '') {
            return new Rejected(
                reasonCode: 'MISSING_TENANT_SCOPE',
                message: 'Server-resolved tenantId is required in scope.',
            );
        }

        $options = array_filter([
            'subjectType' => $scope['subjectType'] ?? $scope['entityType'] ?? null,
            'subjectId' => $scope['subjectId'] ?? $scope['entityId'] ?? null,
            'role' => $scope['role'] ?? null,
            'roleCategory' => $scope['roleCategory'] ?? null,
            'module' => $scope['module'] ?? null,
            'situation' => $scope['situation'] ?? null,
        ], static fn (mixed $v): bool => $v !== null && $v !== '');

        return $this->build($tenantId, $query, array_merge($options, $hints));
    }

    /**
     * Shared Context Graph integration contract: a caller holding a
     * `ContextObject` (`App\Domain\SharedContext`) may pass its
     * `entityType`/`entityId` as `subjectType`/`subjectId` unchanged — the
     * two shapes already line up, no adapter needed. `role`/`roleCategory`/
     * `module`/`situation` are accepted ADDITIVELY: when present, they are
     * recorded on the `evidence.retrieved` audit row for governance/
     * provenance ("what context was this retrieval made under"), and
     * nothing else. They never filter, re-rank or otherwise change which
     * evidence is retrieved — omitting them is exactly today's behavior.
     *
     * @param  array{subjectType?: string, subjectId?: string, role?: string, roleCategory?: string, module?: string, situation?: string}  $options
     */
    public function build(string $tenantId, string $query, array $options = []): RagEvidenceResult
    {
        $retrievalStartedAt = microtime(true);

        $documents = $this->graphRag->build($tenantId, $query, $options);

        $retrievalIndex = $this->retrievalIndex($tenantId, $query);
        $graphIndex = $this->graphIndex($tenantId, $query);

        $subjectType = $options['subjectType'] ?? null;
        $subjectId = $options['subjectId'] ?? null;
        $contextIndex = (is_string($subjectType) && is_string($subjectId))
            ? $this->contextGraphIndex($tenantId, $subjectType, $subjectId)
            : [];

        $seen = [];
        $items = [];

        foreach ($documents as $document) {
            $item = $this->mapDocument($tenantId, $document, $retrievalIndex, $graphIndex, $contextIndex);
            $key = $item->identityKey();

            // Defensive only: GraphRagContextBuilder::build() already dedupes
            // by (type,id). Correction #3 requires the identity rule to be
            // part of the contract, not just an assumption about the caller.
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $items[] = $item;
        }

        // Gap A: role-category gate, over already-retrieved items — never a
        // new query, never a re-ranking. See EvidenceAccessGate's own
        // docblock for why only hpbrain_eso_definitions has a floor today.
        $accessResult = $this->accessGate->apply($items, $options['roleCategory'] ?? null);
        $items = $accessResult['items'];

        // Gap B: trim-and-answer budgets. A retrieval phase that already ran
        // long gets the smaller degraded cap, so a slow retrieval degrades
        // to a fast, partial answer rather than a slow, complete one.
        $budget = EvidenceBudget::fromConfig();
        $retrievalElapsedMs = (int) round((microtime(true) - $retrievalStartedAt) * 1000);
        $overRetrievalTime = $retrievalElapsedMs > $budget->maxRetrievalWallClockMs;

        $budgetOutcome = $this->budgetEnforcer->apply(
            $items,
            $budget,
            $overRetrievalTime ? $budget->degradedItems : $budget->maxItems,
            $overRetrievalTime ? ['retrieval_wall_clock_exceeded'] : [],
        );
        $items = $budgetOutcome->items;

        // Conflicts are detected only on final survivors: a conflict
        // involving an item the budget/access gate already trimmed away is
        // unaddressable by the caller and would be confusing to surface.
        $conflicts = self::detectConflicts($items);
        $traceId = Uuid::uuid4()->toString();

        $requestContext = array_filter([
            'role' => $options['role'] ?? null,
            'roleCategory' => $options['roleCategory'] ?? null,
            'module' => $options['module'] ?? null,
            'situation' => $options['situation'] ?? null,
        ], static fn (mixed $v): bool => $v !== null);

        $this->auditLogger->record('evidence.retrieved', null, [
            'tenant_id' => $tenantId,
            'actor_type' => 'system',
            'related_type' => 'RagEvidenceResult',
            'related_id' => $traceId,
            'payload' => [
                'query' => $query,
                'evidenceCount' => count($items),
                'conflictCount' => count($conflicts),
                'retrievalMethods' => array_values(array_unique(array_map(
                    static fn (RagEvidenceItem $i): string => $i->retrievalMethod,
                    $items,
                ))),
                ...($requestContext === [] ? [] : ['requestContext' => $requestContext]),
                ...($accessResult['deniedEvidenceIds'] === [] ? [] : ['accessDenied' => $accessResult['deniedEvidenceIds']]),
            ],
        ]);

        if ($budgetOutcome->truncated) {
            $this->auditLogger->record(AiAuditLogger::EVIDENCE_TRUNCATED, null, [
                'tenant_id' => $tenantId,
                'actor_type' => 'system',
                'related_type' => 'RagEvidenceResult',
                'related_id' => $traceId,
                'payload' => [
                    'reasons' => $budgetOutcome->truncationReasons,
                    'droppedEvidenceIds' => $budgetOutcome->droppedEvidenceIds,
                    'originalItemCount' => $budgetOutcome->originalItemCount,
                    'survivingItemCount' => count($items),
                    'estimatedTokens' => $budgetOutcome->estimatedTokens,
                ],
            ]);
        }

        return new RagEvidenceResult($items, $conflicts, $traceId, $budgetOutcome->truncated, $budgetOutcome->truncationReasons);
    }

    /**
     * @param  array{id:string,type:string,content:string,score:float}  $document
     * @param  array<string, array{method:string, sourceType:string}>  $retrievalIndex
     * @param  array<string, array{relationshipIds: array<int,string>}>  $graphIndex
     * @param  array<string, array{subLayer:string, nodeIds:array<int,string>}>  $contextIndex
     */
    private function mapDocument(
        string $tenantId,
        array $document,
        array $retrievalIndex,
        array $graphIndex,
        array $contextIndex,
    ): RagEvidenceItem {
        $id = (string) ($document['id'] ?? '');
        $originalType = (string) ($document['type'] ?? '');
        $content = (string) ($document['content'] ?? '');
        $score = (float) ($document['score'] ?? 0.0);

        $provenance = ['originalId' => $id, 'originalType' => $originalType];

        // Gated on $originalType, not just the id's presence in the index:
        // a graph-sourced item (e.g. type='Learning'/'KnowledgeAsset') can
        // share an id with a genuinely document/memory-sourced one without
        // being one — see RETRIEVAL_SERVICE_TYPES's own docblock. Without
        // this check, a graph-sourced item was previously either silently
        // dropped by dedup (the document branch, whose evidenceId ignores
        // $originalType) or kept but mislabeled as organizational_memory
        // with a false retrievalMethod/sourceType (the memory branch).
        if (isset($retrievalIndex[$id]) && in_array($originalType, self::RETRIEVAL_SERVICE_TYPES, true)) {
            $retrieval = $retrievalIndex[$id];
            $isDocument = $retrieval['sourceType'] === 'hpbrain_knowledge_assets';

            return new RagEvidenceItem(
                evidenceId: $isDocument ? 'doc:'.$id : 'mem:'.$originalType.':'.$id,
                evidenceType: $isDocument ? 'document_chunk' : 'organizational_memory',
                productId: self::PRODUCT_ID,
                tenantId: $tenantId,
                sourceType: $retrieval['sourceType'],
                sourceId: $id,
                evidenceContent: $content,
                relevanceScore: $score,
                retrievalMethod: $retrieval['method'],
                documentId: $isDocument ? $id : null,
                // No stable per-chunk id exists in this schema today (the
                // embedding JSON column holds positional chunks with no row
                // id of their own) — null, honestly, never a fabricated one.
                documentChunkId: null,
                provenanceMetadata: $provenance,
            );
        }

        if (isset($contextIndex[$id])) {
            $ctx = $contextIndex[$id];

            return new RagEvidenceItem(
                evidenceId: 'ctx:'.$ctx['subLayer'].':'.$id,
                evidenceType: 'context_graph_layer',
                productId: self::PRODUCT_ID,
                tenantId: $tenantId,
                sourceType: 'ContextGraphService',
                sourceId: $id,
                evidenceContent: $content,
                relevanceScore: $score,
                retrievalMethod: 'context_graph',
                graphNodeIds: $ctx['nodeIds'],
                provenanceMetadata: $provenance + ['subLayer' => $ctx['subLayer']],
            );
        }

        // Falls through to graph_fact: GraphRagContextBuilder's only other
        // source is graph search + reasoningTrail().
        return new RagEvidenceItem(
            evidenceId: 'graph:'.$originalType.':'.$id,
            evidenceType: 'graph_fact',
            productId: self::PRODUCT_ID,
            tenantId: $tenantId,
            sourceType: 'GraphQueryPort::reasoningTrail',
            sourceId: $id,
            graphNodeIds: [$id],
            graphRelationshipIds: $graphIndex[$id]['relationshipIds'] ?? [],
            graphPath: $graphIndex[$id]['path'] ?? null,
            evidenceContent: $content,
            relevanceScore: $score,
            retrievalMethod: 'graph_traversal',
            provenanceMetadata: $provenance,
        );
    }

    /**
     * RetrievalService::searchDocuments()/searchMemory() called directly
     * (the exact same two existing calls GraphRagContextBuilder::build()
     * already makes internally) so this class can see the 'retrieval'
     * (semantic|keyword_only) field GraphRagContextBuilder's own
     * {id,type,content,score} return shape discards.
     *
     * @return array<string, array{method:string, sourceType:string}>
     */
    private function retrievalIndex(string $tenantId, string $query): array
    {
        $index = [];

        foreach ($this->retrieval->searchDocuments($tenantId, $query) as $row) {
            $index[(string) $row['id']] = [
                'method' => (string) ($row['retrieval'] ?? 'semantic'),
                'sourceType' => 'hpbrain_knowledge_assets',
            ];
        }

        $memoryTables = [
            'memory' => 'hpbrain_learnings',
            'mental_model' => 'hpbrain_mental_models',
            'eso_definition' => 'hpbrain_eso_definitions',
        ];

        foreach ($this->retrieval->searchMemory($tenantId, $query) as $row) {
            $index[(string) $row['id']] = [
                'method' => (string) ($row['retrieval'] ?? 'semantic'),
                'sourceType' => $memoryTables[(string) ($row['type'] ?? '')] ?? 'hpbrain_memory',
            ];
        }

        return $index;
    }

    /**
     * GraphQueryPort::search()/reasoningTrail() called directly (mirroring
     * GraphRagContextBuilder::graphDocuments(), which is private) solely to
     * recover each step's reaching relationship id, and (Gap C) the ordered
     * walk itself as `graphPath` — never to re-derive content, which still
     * comes only from GraphRagContextBuilder::build().
     *
     * `path` reports the order reasoningTrail() itself walked the node in
     * (BFS, confirmed in GraphProjection::reasoningTrail()/
     * Neo4jGraphAdapter::reasoningTrail() — each step dequeues one node and
     * appends all its neighbours at the same step), never a claim of "the
     * shortest route from origin." Honest about what the underlying call
     * actually promises, same spirit as this file's other docblocks.
     *
     * @return array<string, array{relationshipIds: array<int,string>, path: array{origin: array{label:string,id:string}, steps: array<int, array{step:int,label:string,id:string,relationship:mixed}>}}>
     */
    private function graphIndex(string $tenantId, string $query): array
    {
        $intelligenceLabels = array_keys(array_filter(
            GraphVocabulary::LABEL_FAMILY,
            fn (string $family): bool => $family === GraphVocabulary::FAMILY_INTELLIGENCE,
        ));

        $found = $this->graph->search($tenantId, $query, $intelligenceLabels);
        $matches = array_slice($found['results'] ?? [], 0, self::GRAPH_MATCH_LIMIT);

        $index = [];

        foreach ($matches as $match) {
            $label = (string) ($match['label'] ?? '');
            $id = (string) ($match['properties']['id'] ?? '');

            if ($label === '' || $id === '') {
                continue;
            }

            $trail = $this->graph->reasoningTrail($tenantId, $label, $id);

            $edgesByPair = [];

            foreach ($trail['edges'] ?? [] as $edge) {
                $edgesByPair[$edge['from'].'|'.$edge['to']] = $edge;
                $edgesByPair[$edge['to'].'|'.$edge['from']] = $edge;
            }

            $origin = ['label' => $label, 'id' => $id];
            $pathSoFar = [];
            $previousKey = null;

            foreach ($trail['trail'] ?? [] as $step) {
                $key = GraphBuilder::key((string) $step['label'], (string) $step['id']);
                $stepId = (string) $step['id'];
                $relationshipIds = [];

                if ($previousKey !== null) {
                    $edge = $edgesByPair[$previousKey.'|'.$key] ?? null;

                    if ($edge !== null && isset($edge['id'])) {
                        $relationshipIds[] = (string) $edge['id'];
                    }
                }

                $pathSoFar[] = [
                    'step' => (int) ($step['step'] ?? count($pathSoFar)),
                    'label' => (string) ($step['label'] ?? ''),
                    'id' => $stepId,
                    'relationship' => $step['relationship'] ?? null,
                ];

                $index[$stepId] = [
                    'relationshipIds' => $relationshipIds,
                    // Snapshot: origin through THIS node, inclusive.
                    'path' => ['origin' => $origin, 'steps' => $pathSoFar],
                ];
                $previousKey = $key;
            }
        }

        return $index;
    }

    /**
     * ContextGraphService::build() called directly (the exact same call
     * GraphRagContextBuilder::build() already makes when a subject is
     * named) so each surviving document can be tagged with which of the
     * four Context Graph layers it came from, and relationships-layer
     * entries can carry their real graph node id.
     *
     * @return array<string, array{subLayer:string, nodeIds:array<int,string>}>
     */
    private function contextGraphIndex(string $tenantId, string $subjectType, string $subjectId): array
    {
        $contextGraph = $this->context->build($tenantId, $subjectType, $subjectId);
        $layers = $contextGraph['layers'] ?? [];
        $index = [];

        if ($layers['identity'] ?? null) {
            $index[$subjectId] = ['subLayer' => 'identity', 'nodeIds' => [$subjectId]];
        }

        foreach ($layers['activity'] ?? [] as $item) {
            $id = (string) ($item['id'] ?? '');

            if ($id !== '') {
                $index[$id] = ['subLayer' => 'activity', 'nodeIds' => []];
            }
        }

        foreach ($layers['relationships']['nodes'] ?? [] as $node) {
            $id = (string) ($node['id'] ?? '');

            if ($id !== '') {
                $index[$id] = ['subLayer' => 'relationships', 'nodeIds' => [$id]];
            }
        }

        foreach ($layers['history'] ?? [] as $item) {
            $id = (string) ($item['id'] ?? '');

            if ($id !== '') {
                $index[$id] = ['subLayer' => 'history', 'nodeIds' => []];
            }
        }

        return $index;
    }

    /**
     * Correction #4's conservative rule, made real. A conflict requires
     * ALL of: the same subject identity (provenanceMetadata['subjectKey'],
     * never a loose string match), the same named dimension
     * (provenanceMetadata['dimension']), no legitimate temporal/version
     * explanation (sourceTimestamp/sourceVersion must both be absent, or
     * equal — a difference there means history, not contradiction, and is
     * never compared), and genuinely different values
     * (provenanceMetadata['value']). None of this installation's current
     * retrieval paths populate subjectKey/dimension/value — by design,
     * GraphRagContextBuilder already dedupes by (type,id), so today's live
     * retrieval cannot structurally produce two different items about the
     * exact same node. This method exists, and is directly unit-testable,
     * for the day a retrieval path genuinely can (e.g. two document chunks
     * asserting different values for the same fact) — "when uncertain, do
     * not emit a conflict" means absent tagging is never guessed at.
     *
     * @param  array<int, RagEvidenceItem>  $items
     * @return array<int, RagEvidenceConflict>
     */
    public static function detectConflicts(array $items): array
    {
        $bySubjectAndDimension = [];

        foreach ($items as $item) {
            $subjectKey = $item->provenanceMetadata['subjectKey'] ?? null;
            $dimension = $item->provenanceMetadata['dimension'] ?? null;

            if (! is_string($subjectKey) || $subjectKey === '' || ! is_string($dimension) || $dimension === '') {
                continue;
            }

            $bySubjectAndDimension[$subjectKey.'|'.$dimension][] = $item;
        }

        $conflicts = [];

        foreach ($bySubjectAndDimension as $groupKey => $group) {
            if (count($group) < 2) {
                continue;
            }

            for ($i = 0; $i < count($group); $i++) {
                for ($j = $i + 1; $j < count($group); $j++) {
                    $a = $group[$i];
                    $b = $group[$j];

                    if (self::explainedByVersionOrTime($a, $b)) {
                        continue;
                    }

                    $valueA = $a->provenanceMetadata['value'] ?? null;
                    $valueB = $b->provenanceMetadata['value'] ?? null;

                    if ($valueA === $valueB) {
                        continue;
                    }

                    [$subjectKey, $dimension] = explode('|', $groupKey, 2);

                    $conflicts[] = new RagEvidenceConflict(
                        conflictId: Uuid::uuid4()->toString(),
                        subjectKey: $subjectKey,
                        conflictingEvidenceIds: [$a->evidenceId, $b->evidenceId],
                        conflictDimension: $dimension,
                        values: [$a->evidenceId => $valueA, $b->evidenceId => $valueB],
                        detectedBy: 'EvidenceOrchestrator::detectConflicts',
                    );
                }
            }
        }

        return $conflicts;
    }

    /**
     * A difference in sourceTimestamp or sourceVersion between two items
     * about the same subject/dimension is history, not a contradiction —
     * both items are still preserved in the result, just never flagged as
     * conflicting.
     */
    private static function explainedByVersionOrTime(RagEvidenceItem $a, RagEvidenceItem $b): bool
    {
        if ($a->sourceVersion !== null && $b->sourceVersion !== null && $a->sourceVersion !== $b->sourceVersion) {
            return true;
        }

        if ($a->sourceTimestamp !== null && $b->sourceTimestamp !== null && $a->sourceTimestamp !== $b->sourceTimestamp) {
            return true;
        }

        return false;
    }
}
