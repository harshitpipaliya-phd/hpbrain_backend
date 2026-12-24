<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Graph\Enrichment\ConfidenceScorer;
use App\Domain\Graph\Enrichment\EnrichmentGraphLookup;
use App\Domain\Graph\Enrichment\EntityResolver;
use App\Domain\Graph\Enrichment\ExtractedEntity;
use App\Domain\Graph\Enrichment\ProvenanceRecord;
use App\Domain\Graph\GraphQueryPort;
use App\Domain\Graph\GraphVocabulary;
use App\Domain\GraphReason\GraphReasoningService;
use App\Domain\Verbs\RecommendVerb;
use App\Http\Controllers\Api\AiIntelligence\AiIntelligenceController;
use App\Repositories\EvidenceRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

/**
 * Universal Graph Intelligence API — EB slice.
 *
 * `/api/v1/graph-intelligence/{tenantId}/*`, the EB half of a cross-product
 * contract defining 5 capabilities (graph.search, graph.traverse,
 * entity.resolve, evidence.retrieve, recommend) that K-12 and G2G's own MCP
 * tools call directly over the same `jwt.cross_product` mechanism the
 * quarantine/ingest bridge already uses (routes/api.php). EB stays REST-only
 * — no MCP server lives in this repo.
 *
 * Every method here is thin wrapping of an EXISTING, working engine — no new
 * graph logic, no new confidence computation, no model calls for
 * `explanation` (always a deterministic string built from real data already
 * in hand). This controller extends AiIntelligenceController purely for its
 * envelope helpers (`success()`/`failure()`/`handle()`), matching the
 * {success, message, data, errors, trace_id}-shaped contract the rest of the
 * AI & Intelligence API already uses — never the other two incompatible
 * shapes this repo also has (plain Controller, or GraphIngestController's/
 * GraphQuarantineController's ad hoc {error, message}, both left untouched).
 *
 * CONFIDENCE, BY CAPABILITY (decided, not re-derived here):
 *   - search/traverse: always null. Neither is a probabilistic claim.
 *     search() gets `relevance` instead, also null — GraphQueryPort::search()
 *     computes no ranked score (confirmed by reading GraphProjection::search()
 *     and Neo4jGraphAdapter::search()), so inventing one here would be a
 *     fabricated signal dressed as a real one.
 *   - entity.resolve: ConfidenceScorer::scoreEntity(), already computed.
 *   - evidence.retrieve: hpbrain_evidence.confidence, a native column.
 *   - recommend: whatever RecommendVerb/VerbResult already computed.
 *
 * GRACEFUL DEGRADATION: search() and traverse() are the only two methods
 * that call GraphQueryPort, so they are the only two where a Neo4j-
 * unavailable condition can genuinely arise (when graph.driver=neo4j but
 * Neo4jGraphAdapter's client is unreachable); each catches that call's
 * Throwable broadly — the same pattern GraphAnalyticsService and
 * RelationshipDiscoveryService already use for their own Neo4j calls — and
 * answers `{available: false, reason}` rather than letting it become a 500.
 * resolveEntity() and evidence() never touch GraphQueryPort/Neo4j at all
 * (EnrichmentGraphLookup and EvidenceRepository are plain MySQL reads), so
 * there is no such condition to degrade there; every other Throwable,
 * everywhere in this controller, funnels through
 * AiIntelligenceController::handle(), same as every sibling AI &
 * Intelligence controller.
 */
final class GraphIntelligenceController extends AiIntelligenceController
{
    public function __construct(
        private readonly GraphQueryPort $graph,
        private readonly EntityResolver $entityResolver,
        private readonly ConfidenceScorer $confidenceScorer,
        private readonly EnrichmentGraphLookup $graphLookup,
        private readonly EvidenceRepository $evidenceRepository,
        private readonly RecommendVerb $recommendVerb,
        private readonly GraphReasoningService $graphReasoning,
        private readonly \App\Domain\Intelligence\Findings\FindingComposer $findingComposer,
    ) {
    }

    /** graph.search */
    public function search(Request $request, string $tenantId): JsonResponse
    {
        try {
            $data = $request->validate([
                'term'     => ['required', 'string', 'min:1', 'max:200'],
                'labels'   => ['nullable', 'array'],
                'labels.*' => ['string'],
                'limit'    => ['nullable', 'integer', 'min:1', 'max:200'],
            ]);

            try {
                $result = $this->graph->search($tenantId, $data['term'], $data['labels'] ?? []);
            } catch (Throwable $e) {
                // Broad on purpose, matching GraphAnalyticsService/
                // RelationshipDiscoveryService's own Neo4j try/catch: a real
                // network failure against Neo4jGraphAdapter's client throws
                // whatever the Laudis driver throws, not only
                // GraphUnavailableException (that one is specifically the
                // "no URI configured" guard).
                return $this->degraded('graph.search', $e);
            }

            $limit = (int) ($data['limit'] ?? 50);
            $rows = $result['results'] ?? [];
            $hits = array_map(
                fn (array $node): array => $this->searchHit($node, (string) ($result['query'] ?? $data['term'])),
                array_slice($rows, 0, $limit),
            );

            $payload = [
                'term'      => (string) ($result['query'] ?? $data['term']),
                'hits'      => $hits,
                // count($rows) > $limit, not >=: a result set exactly at the
                // limit was shown in full, nothing was left out.
                'truncated' => count($rows) > $limit,
            ];

            $this->audit($request, $tenantId, 'search', [
                'capability'     => 'graph.search',
                'params_summary' => ['term_length' => mb_strlen($data['term']), 'label_count' => count($data['labels'] ?? []), 'hit_count' => count($hits)],
            ]);

            return $this->success('ok', $payload);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** @return array<string, mixed> */
    private function searchHit(array $node, string $term): array
    {
        $label = (string) ($node['label'] ?? '');
        $title = (string) ($node['title'] ?? ($node['id'] ?? ''));

        return [
            'node'        => ['entity' => $label, 'id' => (string) ($node['id'] ?? '')],
            'label'       => $title,
            // Never a model call, and never invented: GraphQueryPort::search()
            // computes no ranked score, so this stays null rather than faking one.
            'relevance'   => null,
            'explanation' => sprintf('Matched "%s" against %s "%s".', $term, $label !== '' ? $label : 'node', $title),
        ];
    }

    /** graph.traverse */
    public function traverse(Request $request, string $tenantId): JsonResponse
    {
        try {
            $data = $request->validate([
                'from'       => ['required', 'array'],
                'from.label' => ['required', 'string'],
                'from.id'    => ['required', 'string'],
                'to'         => ['nullable', 'array'],
                'to.label'   => ['required_with:to', 'string'],
                'to.id'      => ['required_with:to', 'string'],
                // Bounded by GraphQueryPort::path()'s own $maxHops default (4)
                // and GraphProjection's EXPAND_BUDGET — reused, not re-derived.
                'maxHops'    => ['nullable', 'integer', 'min:1', 'max:4'],
                'include'    => ['nullable', 'array'],
                'include.*'  => ['string'],
                'offset'     => ['nullable', 'integer', 'min:0'],
            ]);

            $fromLabel = (string) $data['from']['label'];
            $fromId = (string) $data['from']['id'];
            $maxHops = (int) ($data['maxHops'] ?? 4);
            $hasTo = isset($data['to']);

            try {
                if ($hasTo) {
                    $toLabel = (string) $data['to']['label'];
                    $toId = (string) $data['to']['id'];
                    $raw = $this->graph->path($tenantId, $fromLabel, $fromId, $toLabel, $toId, $maxHops);
                    $mode = 'path';
                } else {
                    $raw = $this->graph->expand($tenantId, $fromLabel, $fromId, $data['include'] ?? [], (int) ($data['offset'] ?? 0));
                    $mode = 'expand';
                }
            } catch (Throwable $e) {
                // Broad on purpose — see search()'s identical catch above.
                return $this->degraded('graph.traverse', $e);
            }

            $nodes = $this->traverseNodes($raw['nodes'] ?? [], $raw['edges'] ?? []);
            $edges = $this->traverseEdges($raw['edges'] ?? []);

            $payload = [
                'mode'        => $mode,
                'tenantId'    => $tenantId,
                'from'        => ['entity' => $fromLabel, 'id' => $fromId],
                'to'          => $hasTo ? ['entity' => (string) $data['to']['label'], 'id' => (string) $data['to']['id']] : null,
                'maxHops'     => $maxHops,
                // path()'s own 'found'/'supported' distinction (see
                // GraphProjection::path()'s docblock) travels through
                // unchanged; expand() carries neither, so both are null there.
                'found'       => $raw['found'] ?? null,
                'supported'   => $raw['supported'] ?? null,
                'nodes'       => $nodes,
                'edges'       => $edges,
                'explanation' => $this->traverseExplanation($mode, $raw, $fromLabel, $fromId, $hasTo ? (string) $data['to']['label'] : null, $hasTo ? (string) $data['to']['id'] : null, count($nodes)),
            ];

            $this->audit($request, $tenantId, 'traverse', [
                'capability'     => 'graph.traverse',
                'params_summary' => ['mode' => $mode, 'node_count' => count($nodes), 'edge_count' => count($edges)],
            ]);

            return $this->success('ok', $payload);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $edges
     * @return array<int, array<string, mixed>>
     */
    private function traverseNodes(array $nodes, array $edges): array
    {
        // A node's provenance, for this response, is the stored clause behind
        // the edge that reached it (GraphVocabulary::relationship()'s own
        // provenance string, already carried on every GraphBuilder edge) —
        // real data already in hand, not a new computation.
        $provenanceByKey = [];

        foreach ($edges as $edge) {
            $to = $edge['to'] ?? null;

            if ($to !== null && ! isset($provenanceByKey[$to])) {
                $provenanceByKey[$to] = $edge['provenance'] ?? null;
            }
        }

        return array_map(function (array $node) use ($provenanceByKey): array {
            $label = (string) ($node['label'] ?? '');
            $title = (string) ($node['title'] ?? ($node['id'] ?? ''));
            $key = $node['key'] ?? null;

            return [
                'node'        => ['entity' => $label, 'id' => (string) ($node['id'] ?? '')],
                'id'          => (string) ($node['id'] ?? ''),
                'provenance'  => $key !== null ? ($provenanceByKey[$key] ?? null) : null,
                // Never a probabilistic claim — a traversal result, not a match.
                'confidence'  => null,
                'explanation' => sprintf('%s "%s" reached during the traversal.', $label !== '' ? $label : 'Node', $title),
            ];
        }, $nodes);
    }

    /**
     * @param  array<int, array<string, mixed>>  $edges
     * @return array<int, array<string, mixed>>
     */
    private function traverseEdges(array $edges): array
    {
        return array_map(fn (array $edge): array => [
            'from'         => (string) ($edge['from'] ?? ''),
            'to'           => (string) ($edge['to'] ?? ''),
            'relationship' => (string) ($edge['label'] ?? ($edge['type'] ?? '')),
            'confidence'   => null,
            'provenance'   => $edge['provenance'] ?? null,
            'explanation'  => (string) ($edge['note'] ?? sprintf('Connected via a "%s" relationship.', (string) ($edge['label'] ?? ($edge['type'] ?? '')))),
        ], $edges);
    }

    /** @param array<string, mixed> $raw */
    private function traverseExplanation(string $mode, array $raw, string $fromLabel, string $fromId, ?string $toLabel, ?string $toId, int $nodeCount): string
    {
        if ($mode === 'path') {
            if (($raw['found'] ?? false) === true) {
                return sprintf('Found a path from %s "%s" to %s "%s".', $fromLabel, $fromId, (string) $toLabel, (string) $toId);
            }

            // path()'s own 'reason' — GraphProjection's honest "mysql cannot do
            // this" refusal, or Neo4jGraphAdapter's own explanation — passed
            // through rather than restated.
            return (string) ($raw['reason'] ?? sprintf('No path found from %s "%s" to %s "%s".', $fromLabel, $fromId, (string) $toLabel, (string) $toId));
        }

        return sprintf('Expanded one hop from %s "%s"; found %d connected node%s.', $fromLabel, $fromId, $nodeCount, $nodeCount === 1 ? '' : 's');
    }

    /** entity.resolve */
    public function resolveEntity(Request $request, string $tenantId): JsonResponse
    {
        try {
            $data = $request->validate([
                'label'                      => ['required', 'string'],
                'candidate'                  => ['required', 'array'],
                'candidate.name'             => ['required', 'string', 'max:500'],
                'candidate.external_id'      => ['nullable', 'string', 'max:191'],
                'candidate.domain_context'   => ['nullable', 'string', 'max:64'],
                'candidate.attributes'       => ['nullable', 'array'],
                'candidate.source_type'      => ['nullable', 'string', 'max:40'],
                'candidate.evidence_snippet' => ['nullable', 'string', 'max:1000'],
            ]);

            $label = (string) $data['label'];

            if (! GraphVocabulary::isKnownLabel($label)) {
                return $this->failure('unknown_label', 422, ['supported' => array_keys(GraphVocabulary::LABEL_FAMILY)]);
            }

            $candidate = $data['candidate'];

            $entity = new ExtractedEntity(
                label: $label,
                externalId: (string) ($candidate['external_id'] ?? ''),
                name: (string) $candidate['name'],
                attributes: $candidate['attributes'] ?? [],
                domainContext: (string) ($candidate['domain_context'] ?? ''),
                provenance: new ProvenanceRecord(
                    // Not a real ingestion source — this is a read-oriented
                    // lookup, not the document/connector/system_activity
                    // pipeline EntityResolver normally resolves for. 'api'
                    // falls through ConfidenceScorer::SOURCE_WEIGHTS' default
                    // (0.50) unless the caller names a real source_type.
                    sourceType: (string) ($candidate['source_type'] ?? 'api'),
                    sourceId: $tenantId,
                    sourceName: 'graph-intelligence.entity.resolve',
                    tenant: $tenantId,
                    domainContext: (string) ($candidate['domain_context'] ?? ''),
                    extractedAt: now()->toIso8601String(),
                    extractorClass: self::class,
                    evidenceSnippet: isset($candidate['evidence_snippet']) ? (string) $candidate['evidence_snippet'] : null,
                ),
            );

            // Neither touches GraphQueryPort/Neo4j: EnrichmentGraphLookup
            // reads hpbrain_kg_graph_outbox (plain MySQL, and already
            // tolerates a missing table on its own — see its own try/catch)
            // and EntityResolver::resolve() is pure in-memory comparison. So
            // there is no "graph store unavailable" condition to degrade
            // here; a genuine failure is a real bug and falls through to the
            // generic Throwable catch below, same as every other
            // AiIntelligence controller method.
            $existing = $this->graphLookup->existingEntities($tenantId, $label);
            $resolution = $this->entityResolver->resolve($entity, $existing);

            $status = (string) $resolution['status'];
            $matched = null;
            $candidates = [];

            if (in_array($status, ['matched_existing', 'merged_duplicate'], true)) {
                $matched = $this->resolvedMatch((string) $resolution['target_key'], (float) $resolution['similarity'], $existing, $entity, $status);
            } elseif ($status === 'ambiguous_match') {
                foreach ((array) ($resolution['candidates'] ?? []) as $candidateMatch) {
                    $candidates[] = $this->resolvedCandidate((array) $candidateMatch, $existing, $entity);
                }
            }

            $payload = [
                'status'      => $status,
                'matched'     => $matched,
                'candidates'  => $candidates,
                'explanation' => $this->resolveExplanation($status, $label, $entity),
            ];

            $this->audit($request, $tenantId, 'resolve_entity', [
                'capability'     => 'entity.resolve',
                'params_summary' => ['label' => $label, 'status' => $status, 'candidate_count' => count($candidates)],
                'confidence'     => $matched['confidence'] ?? null,
            ]);

            return $this->success('ok', $payload);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $existing
     * @return array<string, mixed>
     */
    private function resolvedMatch(string $targetKey, float $similarity, array $existing, ExtractedEntity $entity, string $status): array
    {
        [$label, $id] = $this->splitEntityKey($targetKey);
        $name = $existing[$targetKey]['name'] ?? $id;
        $confidence = $this->confidenceScorer->scoreEntity($entity, $similarity);

        return [
            'node'        => ['entity' => $label, 'id' => $id],
            'confidence'  => $confidence,
            // EnrichmentGraphLookup reads hpbrain_kg_graph_outbox, which keeps
            // no original provenance for an already-projected node — honestly
            // null rather than invented.
            'provenance'  => null,
            'explanation' => $status === 'matched_existing'
                ? sprintf('External id "%s" matches an existing %s node exactly.', $entity->externalId, $label)
                : sprintf('Matched to existing %s node "%s" with name similarity %.2f.', $label, (string) $name, $similarity),
        ];
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, array<string, mixed>>  $existing
     * @return array<string, mixed>
     */
    private function resolvedCandidate(array $candidate, array $existing, ExtractedEntity $entity): array
    {
        $key = (string) ($candidate['key'] ?? '');
        [$label, $id] = $this->splitEntityKey($key);
        $name = $existing[$key]['name'] ?? $id;
        $score = (float) ($candidate['score'] ?? 0.0);
        $reason = (string) ($candidate['reason'] ?? 'match');

        return [
            'node'        => ['entity' => $label, 'id' => $id],
            'confidence'  => $this->confidenceScorer->scoreEntity($entity, $score),
            'provenance'  => null,
            'explanation' => sprintf('Candidate %s node "%s" matched via %s (score %.2f).', $label, (string) $name, $reason, $score),
        ];
    }

    /** @return array{0: string, 1: string} */
    private function splitEntityKey(string $key): array
    {
        $pos = strpos($key, ':');

        return $pos === false ? [$key, ''] : [substr($key, 0, $pos), substr($key, $pos + 1)];
    }

    private function resolveExplanation(string $status, string $label, ExtractedEntity $entity): string
    {
        return match ($status) {
            'matched_existing' => sprintf('External id "%s" matches an existing %s node exactly.', $entity->externalId, $label),
            'merged_duplicate' => sprintf('A single existing %s node matched closely enough to be treated as the same entity.', $label),
            'ambiguous_match'  => sprintf('More than one existing %s node matched; review the candidates before merging.', $label),
            default            => sprintf('No existing %s node matched; this candidate would be registered as new.', $label),
        };
    }

    /** evidence.retrieve */
    public function evidence(Request $request, string $tenantId): JsonResponse
    {
        try {
            $data = $request->validate([
                'signal_id' => ['nullable', 'string', 'size:36'],
                'status'    => ['nullable', 'string', 'max:190'],
                'since'     => ['nullable', 'date'],
                // "Bound limit to 200, default 50" — stated explicitly, not
                // derived, so a caller asking for more is rejected rather than
                // silently clamped.
                'limit'     => ['nullable', 'integer', 'min:1', 'max:200'],
            ]);

            $limit = (int) ($data['limit'] ?? 50);

            // EvidenceRepository is a plain MySQL read (hpbrain_evidence) —
            // never Neo4j — so there is no "graph store unavailable"
            // condition to degrade here either; a genuine failure is a real
            // bug and falls through to the generic Throwable catch below.
            $rows = $this->evidenceRepository->list(
                $tenantId,
                $data['status'] ?? null,
                $data['signal_id'] ?? null,
                isset($data['since']) ? date('Y-m-d H:i:s', strtotime((string) $data['since'])) : null,
                $limit,
            );

            $items = array_map(fn (array $row): array => $this->evidenceItem($row), $rows);

            $payload = [
                'items' => $items,
                'count' => count($items),
                'limit' => $limit,
            ];

            $this->audit($request, $tenantId, 'evidence', [
                'capability'     => 'evidence.retrieve',
                'params_summary' => ['count' => count($items), 'has_signal_filter' => isset($data['signal_id'])],
            ]);

            return $this->success('ok', $payload);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** @param array<string, mixed> $row */
    private function evidenceItem(array $row): array
    {
        $status = (string) ($row['status'] ?? '');
        // observed_date is the column this repo's OTHER readers of
        // hpbrain_evidence already prefer over created_date (ExplainVerb,
        // ReasoningController, IntelligenceLoopMetrics, RecommendationRepository
        // all fall back the same way) — created_date is when the ROW was
        // inserted, observed_date is when the evidence itself happened.
        $observedAt = $row['observed_date'] ?? $row['created_date'] ?? null;

        return [
            'id'          => (string) ($row['id'] ?? ''),
            'kind'        => (string) ($row['evidence_type'] ?? ''),
            'summary'     => $this->evidenceSummary($row['content'] ?? null),
            // The repository's own hydrate() already json_decodes this column.
            'confidence'  => isset($row['confidence']) ? (float) $row['confidence'] : null,
            'verified'    => $status === 'verified',
            'observed_at' => $observedAt,
            'provenance'  => $row['provenance'] ?? null,
            'explanation' => sprintf(
                '%s evidence from "%s", recorded %s.',
                $status !== '' ? ucfirst($status) : 'Evidence',
                (string) ($row['source'] ?? 'an unknown source'),
                $observedAt !== null ? (string) $observedAt : 'at an unrecorded time',
            ),
        ];
    }

    private function evidenceSummary(mixed $content): string
    {
        if (is_array($content)) {
            foreach (['summary', 'description', 'text', 'title'] as $field) {
                if (! empty($content[$field]) && is_string($content[$field])) {
                    return Str::limit($content[$field], 200);
                }
            }

            return Str::limit((string) json_encode($content), 200);
        }

        return Str::limit((string) $content, 200);
    }

    /** recommend */
    public function recommend(Request $request, string $tenantId): JsonResponse
    {
        try {
            $data = $request->validate(['signalId' => ['required', 'string', 'size:36']]);

            // Same pre-check ReasoningEngineController::recommend() runs
            // before calling the verb, so this wrapper fails the same way for
            // the same reason rather than letting RecommendVerb run against a
            // signal that was never this tenant's.
            $exists = DB::table('hpbrain_signals')
                ->where('tenant_id', $tenantId)->where('id', $data['signalId'])->exists();

            if (! $exists) {
                return $this->failure('signal_not_found', 404);
            }

            try {
                $result = $this->recommendVerb->run(
                    $tenantId,
                    $data['signalId'],
                    $this->actorId($request),
                    (string) $request->attributes->get('auth.role'),
                );
            } catch (RuntimeException $e) {
                // VerbPipeline throws for a denied governance pre-check — a
                // refusal, not a fault, exactly as ReasoningEngineController::
                // runVerb() treats it (403), not the generic 422 handle()
                // gives every other RuntimeException.
                return $this->failure($e->getMessage(), 403);
            }

            $payload = $result->jsonSerialize();
            $payload['explanation'] = $this->recommendExplanation($payload);

            $this->audit($request, $tenantId, 'recommend', [
                'capability'     => 'recommend',
                'params_summary' => ['signal_id' => $data['signalId'], 'state' => $payload['state'] ?? null],
                'confidence'     => $payload['confidence'] ?? null,
            ]);

            return $this->success('ok', $payload);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * graph.reason — the 6th Universal Graph Intelligence API capability. A
     * thin wrapper over GraphReasoningService, which itself wraps the EXISTING
     * EntityIntelligenceComposer / OrganizationScorecard / IntelligenceSummaryComposer
     * chain — no new scoring, no new confidence computation. Read-only:
     * `permission:read` on the route, matching search/traverse/evidence (not
     * `permission:create` like recommend(), since this writes nothing).
     */
    public function reason(Request $request, string $tenantId): JsonResponse
    {
        try {
            $data = $request->validate([
                'subject' => ['required', 'array'],
                'subject.entity' => ['required', 'string', 'in:person,department,organization'],
                'subject.id' => ['required', 'string'],
            ]);

            $result = $this->graphReasoning->reason($data, $tenantId);

            $this->audit($request, $tenantId, 'reason', [
                'capability' => 'reason',
                'params_summary' => ['subject' => $data['subject']],
                'confidence' => null,
            ]);

            return $this->success('ok', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * `findings.retrieve` — the Finding contract's general-purpose read.
     * Every registered FindingSource (today: hpbrain_hypotheses), each
     * finding classified VALIDATED_FACT/HYPOTHESIS/PREDICTION via the SAME
     * App\Domain\Undetermined\SufficiencyCheck gate the rest of this
     * product's governed pipeline already uses — not a re-derived copy.
     * Deliberately separate from `reason()` above, which returns live,
     * unclassified findings from the existing intelligence composers.
     */
    public function findings(Request $request, string $tenantId): JsonResponse
    {
        try {
            $data = $request->validate([
                'sources' => ['nullable', 'array'],
                'sources.*' => ['string'],
                'case_id' => ['nullable', 'string'],
                'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            ]);

            $filters = array_filter([
                'case_id' => $data['case_id'] ?? null,
                'limit' => $data['limit'] ?? 50,
            ], static fn ($v) => $v !== null);

            $result = $this->findingComposer->compose((array) ($data['sources'] ?? []), $filters, $tenantId);

            $payload = [
                'findings' => array_map(static fn ($finding) => $finding->toArray(), $result['findings']),
                'undetermined' => $result['undetermined'],
                'sources' => $result['sources'],
            ];

            $this->audit($request, $tenantId, 'findings', [
                'capability' => 'findings.retrieve',
                'params_summary' => ['finding_count' => count($payload['findings'])],
                'confidence' => null,
            ]);

            return $this->success('ok', $payload);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** `graph.patterns` — findings.retrieve preset to the operational-pattern source (PatternDetector, reused). */
    public function patterns(Request $request, string $tenantId): JsonResponse
    {
        try {
            $result = $this->findingComposer->compose(['operational_patterns'], [], $tenantId);
            $payload = ['findings' => array_map(static fn ($f) => $f->toArray(), $result['findings']), 'undetermined' => $result['undetermined'], 'sources' => $result['sources']];

            $this->audit($request, $tenantId, 'patterns', ['capability' => 'graph.patterns', 'params_summary' => ['finding_count' => count($payload['findings'])], 'confidence' => null]);

            return $this->success('ok', $payload);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** `graph.root_cause` — findings.retrieve preset to the operational-risk root-cause source (RiskAnalyzer, reused). Always HYPOTHESIS. */
    public function rootCause(Request $request, string $tenantId): JsonResponse
    {
        try {
            $result = $this->findingComposer->compose(['operational_risk_root_cause'], [], $tenantId);
            $payload = ['findings' => array_map(static fn ($f) => $f->toArray(), $result['findings']), 'undetermined' => $result['undetermined'], 'sources' => $result['sources']];

            $this->audit($request, $tenantId, 'root_cause', ['capability' => 'graph.root_cause', 'params_summary' => ['finding_count' => count($payload['findings'])], 'confidence' => null]);

            return $this->success('ok', $payload);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** `graph.risk_indicators` — findings.retrieve preset to the adverse-trend future-risk source (RiskAnalyzer::deteriorationRisks(), reused). Always PREDICTION. */
    public function riskIndicators(Request $request, string $tenantId): JsonResponse
    {
        try {
            $result = $this->findingComposer->compose(['operational_future_risk'], [], $tenantId);
            $payload = ['findings' => array_map(static fn ($f) => $f->toArray(), $result['findings']), 'undetermined' => $result['undetermined'], 'sources' => $result['sources']];

            $this->audit($request, $tenantId, 'risk_indicators', ['capability' => 'graph.risk_indicators', 'params_summary' => ['finding_count' => count($payload['findings'])], 'confidence' => null]);

            return $this->success('ok', $payload);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** @param array<string, mixed> $payload */
    private function recommendExplanation(array $payload): string
    {
        if (($payload['state'] ?? null) === 'UNDETERMINED') {
            $gaps = (array) ($payload['gaps'] ?? []);

            return $gaps === []
                ? 'No recommendation could be produced: the evidence was insufficient.'
                : 'No recommendation could be produced: '.implode(', ', $gaps).'.';
        }

        $count = count((array) ($payload['value']['recommendations'] ?? []));
        $confidence = $payload['confidence'] ?? null;

        return sprintf(
            'Generated %d recommendation%s%s.',
            $count,
            $count === 1 ? '' : 's',
            $confidence === null ? '' : sprintf(' with confidence %.2f', (float) $confidence),
        );
    }

    /**
     * A configured-but-unreachable graph store must not 500 the caller —
     * GraphAnalyticsService/RelationshipDiscoveryService's own Neo4j calls
     * degrade the same way (see their docblocks). `available: false` is the
     * honest answer; a bare empty result pretending to be complete is not.
     * Takes any Throwable, not only GraphUnavailableException — a real
     * network failure against Neo4jGraphAdapter's client throws whatever the
     * Laudis driver throws, and GraphUnavailableException itself is only the
     * narrower "no URI configured" construction-time guard.
     *
     * FIX (2026-12, production-readiness audit): this used to put
     * `$e->getMessage()` straight into the `reason` field of a 200 response —
     * the same class of leak G2G's `GraphModuleBrowser` had and was fixed
     * for in this same feature (its own `graphFailure()` helper). A Neo4j
     * driver exception can legitimately contain the Bolt URI and connection
     * detail; the real message is logged here (safe, server-side only) and
     * the caller gets a fixed, safe code instead — never raw exception text.
     */
    private function degraded(string $capability, Throwable $e): JsonResponse
    {
        Log::warning('GraphIntelligenceController: graph store unavailable', [
            'capability' => $capability,
            'error'      => $e->getMessage(),
        ]);

        return $this->success('The graph store is currently unavailable.', [
            'available' => false,
            'reason'    => 'graph_unavailable',
        ]);
    }

    /**
     * One hpbrain_audit_logs row per call. Tolerant of a missing table/
     * connection the same way every other audit() helper in this repo already
     * is (CrmController::audit(), RequirePermission::auditDenial(), etc.) —
     * an audit write failing must never change the answer the caller gets.
     *
     * @param  array<string, mixed>  $changes
     */
    private function audit(Request $request, string $tenantId, string $action, array $changes): void
    {
        try {
            if (! Schema::hasTable('hpbrain_audit_logs')) {
                return;
            }

            $actorId = (string) $request->attributes->get('auth.userId', $this->actorId($request));
            $onBehalfOf = $request->attributes->get('auth.onBehalfOf');

            DB::table('hpbrain_audit_logs')->insert([
                'id'          => (string) Uuid::uuid4(),
                'tenant_id'   => $tenantId,
                'entity_type' => 'graph_intelligence',
                'entity_id'   => $tenantId,
                'action'      => $action,
                'actor_id'    => $actorId,
                'actor_name'  => is_string($onBehalfOf) && $onBehalfOf !== '' ? $onBehalfOf : $actorId,
                // Never raw tenant PII here — ids and counts only, per capability.
                'changes'     => json_encode($changes),
                'ip_address'  => $request->ip(),
                'user_agent'  => (string) $request->userAgent(),
                'created_at'  => now()->format('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            Log::warning('graph_intelligence.audit_failed', ['exception' => $e::class, 'action' => $action]);
        }
    }
}
