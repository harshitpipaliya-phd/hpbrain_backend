<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Universal, incremental Automated Knowledge Graph Enrichment Engine.
 *
 * Extracts entities, attributes, and relationships from connector data,
 * documents, and system activities; performs semantic mapping, entity
 * resolution, duplicate detection, confidence scoring, and validation;
 * and applies incremental updates without rebuilding the Knowledge Graph.
 */
final class GraphEnrichmentEngine
{
    /**
     * Below this score, a non-ambiguous resolution still goes to quarantine
     * for review rather than straight to the outbox.
     *
     * `document`'s real floor is 0.70, not its 0.65 base weight —
     * `SemanticMapper::normalizeAttributes()` always injects a
     * `domain_context` key (completeness bonus min(0.10, count*0.02) is
     * never truly zero), and `DocumentExtractor`'s evidenceSnippet falls
     * back to the title (non-null in practice), so a completely
     * attribute-less document still scores 0.65 + 0.02 + 0.03 = 0.70. Set
     * just above that floor so a genuinely thin extraction (no attributes
     * beyond what's auto-injected) still gets a human check, while one or
     * two real attributes (0.65 + 0.06 + 0.03 = 0.74 for 2+) clears it.
     * `connector`/`system_activity` sources clear this by base weight
     * alone (floor 0.90/0.85 by the same arithmetic) unless their source
     * type isn't one ConfidenceScorer recognizes — itself worth a human
     * look, not a free pass.
     */
    private const REVIEW_CONFIDENCE_THRESHOLD = 0.72;

    /** @var array<int, EnrichmentExtractor> */
    private readonly array $extractors;

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $graphNodes = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $graphEdges = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $quarantined = [];

    /** @var array<string, true> "{tenant}:{label}" pairs already seeded from the persisted graph this request. */
    private array $seededLabels = [];

    /**
     * @param  array<int, EnrichmentExtractor>|null  $extractors
     */
    public function __construct(
        ?array $extractors = null,
        private readonly SemanticMapper $mapper = new SemanticMapper(),
        private readonly EntityResolver $resolver = new EntityResolver(),
        private readonly ConfidenceScorer $scorer = new ConfidenceScorer(),
        private readonly EnrichmentValidator $validator = new EnrichmentValidator(),
        private readonly ?QuarantineRepository $quarantineRepository = null,
        private readonly ?EnrichmentGraphLookup $graphLookup = null,
        private readonly ?SemanticEntityMatcher $semanticMatcher = null,
    ) {
        $this->extractors = $extractors ?? [
            new ConnectorDataExtractor(),
            new DocumentExtractor(),
            new SystemActivityExtractor(),
        ];
    }

    /**
     * Seeds $graphNodes[$tenant] from the real persisted outbox for this
     * tenant+label, once per request (tracked via $seededLabels) — never
     * per entity, to avoid an N+1 query inside the foreach below. Only
     * fills keys not already present, so anything this same request has
     * already created/updated in-memory always wins over a persisted copy.
     * A lookup failure (missing table, unreachable DB) degrades to "no
     * persisted entities found" rather than blocking ingestion — it never
     * silently merges on a failed read, it just can't widen what it checks.
     */
    private function seedFromPersistedGraph(string $tenant, string $label): void
    {
        $seedKey = "{$tenant}:{$label}";
        if ($this->graphLookup === null || isset($this->seededLabels[$seedKey])) {
            return;
        }

        $this->seededLabels[$seedKey] = true;

        try {
            foreach ($this->graphLookup->existingEntities($tenant, $label) as $key => $existing) {
                $this->graphNodes[$tenant][$key] ??= $existing;
            }
        } catch (Throwable $e) {
            Log::warning('enrichment_graph_lookup_failed', [
                'tenant' => $tenant,
                'label' => $label,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Run incremental enrichment for a given source type, payload, tenant, and domain context (K-12, G2G, EB).
     *
     * @param  array<string, mixed>  $payload
     */
    public function enrich(
        string $sourceType,
        array $payload,
        string $tenant,
        string $domainContext = 'K-12',
    ): EnrichmentResult {
        $extractor = $this->resolveExtractor($sourceType);
        $bundle = $extractor->extract($payload, $tenant, $domainContext);

        $this->graphNodes[$tenant] ??= [];
        $this->graphEdges[$tenant] ??= [];

        $created = 0;
        $updated = 0;
        $merged = 0;
        $relationshipsAdded = 0;
        $rejected = [];
        $quarantined = [];
        $provenance = [];
        $deltaNodes = [];
        $deltaEdges = [];
        $idMap = [];

        foreach ($bundle->entities as $rawEntity) {
            $mappedLabel = $this->mapper->mapLabel($rawEntity->label, $domainContext);
            $mappedAttrs = $this->mapper->normalizeAttributes($rawEntity->attributes, $domainContext);

            $this->seedFromPersistedGraph($tenant, $mappedLabel);

            $mappedEntity = $rawEntity->withMapped($mappedLabel, $mappedAttrs, 0.0);
            $resolution = $this->resolver->resolve($mappedEntity, $this->graphNodes[$tenant]);

            // Semantic matching, for real: only runs when the cheap tiers
            // (exact-id/unique-attribute/normalized-name/fuzzy-string, all
            // inside EntityResolver) found nothing at all — one embedding
            // call per genuinely-new entity, never per cheap-tier hit. A
            // semantic hit upgrades $resolution exactly as if EntityResolver
            // itself had found it, so every downstream branch (ambiguous
            // quarantine, merge) behaves identically regardless of which
            // tier actually matched. embedVector carries the incoming
            // entity's own vector forward so a genuinely new node can cache
            // it on write without a second API call.
            $embedVector = null;
            if ($resolution['status'] === 'new_entity' && $this->semanticMatcher !== null) {
                $semantic = $this->semanticMatcher->match($mappedEntity, $this->graphNodes[$tenant]);
                $embedVector = $semantic['vector'];

                if (count($semantic['candidates']) > 1) {
                    $resolution = [
                        'status' => 'ambiguous_match',
                        'target_key' => '',
                        'similarity' => 0.0,
                        'candidates' => $semantic['candidates'],
                    ];
                } elseif (count($semantic['candidates']) === 1) {
                    $resolution = [
                        'status' => 'merged_duplicate',
                        'target_key' => $semantic['candidates'][0]['key'],
                        'similarity' => $semantic['candidates'][0]['score'],
                    ];
                }
            }

            // Scored before either review-gate branch below, so a quarantined
            // entity (ambiguous OR low-confidence) always carries a real
            // confidence value — previously this ran only on the path that
            // skipped quarantine entirely, so every quarantined row had none.
            $confidence = $this->scorer->scoreEntity($mappedEntity, $resolution['similarity'] ?? 0.0);

            if ($resolution['status'] === 'ambiguous_match') {
                $record = [
                    'tenant_id' => $tenant,
                    'domain_context' => $domainContext,
                    'entity' => [
                        'label' => $mappedLabel,
                        'external_id' => $rawEntity->externalId,
                        'name' => $rawEntity->name,
                        'attributes' => $mappedAttrs,
                    ],
                    'candidates' => $resolution['candidates'] ?? [],
                    'provenance' => $rawEntity->provenance->toArray(),
                    'status' => 'quarantined',
                    'created_at' => gmdate('c'),
                ];
                $quarantined[] = $record;
                $this->quarantined[$tenant][] = $record;
                if ($this->quarantineRepository !== null) {
                    $this->quarantineRepository->recordAmbiguous($record, $confidence, 'ambiguous_match');
                }
                continue;
            }

            // Non-ambiguous but thin: a single, unambiguous target was found
            // (or none — new_entity), yet the extraction itself scored below
            // the auto-accept bar. Previously every non-ambiguous resolution
            // went straight to the outbox with no review state at all; this
            // is the fix for "validation status for candidate knowledge"
            // covering the common case, not just the quarantined minority.
            // `matched_existing` (this exact external_id already present) is
            // excluded — that's an update to a record this same source
            // already created, not a new identity claim.
            if ($confidence < self::REVIEW_CONFIDENCE_THRESHOLD && $resolution['status'] !== 'matched_existing') {
                $record = [
                    'tenant_id' => $tenant,
                    'domain_context' => $domainContext,
                    'entity' => [
                        'label' => $mappedLabel,
                        'external_id' => $rawEntity->externalId,
                        'name' => $rawEntity->name,
                        'attributes' => $mappedAttrs,
                    ],
                    'candidates' => [[
                        'key' => $resolution['target_key'],
                        'score' => $resolution['similarity'] ?? 0.0,
                        'reason' => $resolution['status'],
                    ]],
                    'provenance' => $rawEntity->provenance->toArray(),
                    'status' => 'quarantined',
                    'created_at' => gmdate('c'),
                ];
                $quarantined[] = $record;
                $this->quarantined[$tenant][] = $record;
                if ($this->quarantineRepository !== null) {
                    $this->quarantineRepository->recordAmbiguous($record, $confidence, 'low_confidence');
                }
                continue;
            }

            $scoredEntity = $mappedEntity->withMapped($mappedLabel, $mappedAttrs, $confidence);

            $validation = $this->validator->validateEntity($scoredEntity);
            if (! $validation['valid']) {
                $rejected[] = [
                    'kind' => 'entity',
                    'id' => $scoredEntity->externalId,
                    'label' => $scoredEntity->label,
                    'reason' => $validation['reason'],
                ];
                continue;
            }

            $targetKey = $resolution['target_key'];
            $idMap["{$rawEntity->label}:{$rawEntity->externalId}"] = $targetKey;
            $idMap["{$mappedLabel}:{$rawEntity->externalId}"] = $targetKey;
            $provenance[] = $scoredEntity->provenance;

            // Universal candidate ledger: every entity that clears the gates
            // above — not just the quarantined minority — gets an explicit,
            // queryable validation-status row. Previously a clean resolution
            // went straight to the outbox with NO stored status at all;
            // "auto_accepted" is now a real, persisted fact, not an absence.
            if ($this->quarantineRepository !== null) {
                $this->quarantineRepository->recordAutoAccepted([
                    'tenant_id' => $tenant,
                    'domain_context' => $domainContext,
                    'entity' => [
                        'label' => $mappedLabel,
                        'external_id' => $rawEntity->externalId,
                        'name' => $rawEntity->name,
                        'attributes' => $mappedAttrs,
                    ],
                    'resolution_status' => $resolution['status'],
                    'provenance' => $rawEntity->provenance->toArray(),
                ], $confidence);
            }

            if ($resolution['status'] === 'new_entity') {
                $node = [
                    'key' => $targetKey,
                    'label' => $scoredEntity->label,
                    'id' => $scoredEntity->externalId,
                    'name' => $scoredEntity->name,
                    'attributes' => $scoredEntity->attributes,
                    'confidence' => $scoredEntity->confidence,
                    'provenance' => [$scoredEntity->provenance->toArray()],
                    'embedding' => $embedVector,
                ];
                $this->graphNodes[$tenant][$targetKey] = $node;
                $deltaNodes[$targetKey] = $node;
                $created++;
            } else {
                $existing = $this->graphNodes[$tenant][$targetKey];
                $existing['attributes'] = array_merge($existing['attributes'] ?? [], $scoredEntity->attributes);
                $existing['confidence'] = max((float) ($existing['confidence'] ?? 0.0), $scoredEntity->confidence);
                $existing['provenance'][] = $scoredEntity->provenance->toArray();
                $this->graphNodes[$tenant][$targetKey] = $existing;
                $deltaNodes[$targetKey] = $existing;

                if ($resolution['status'] === 'merged_duplicate') {
                    $merged++;
                } else {
                    $updated++;
                }
            }
        }

        foreach ($bundle->relationships as $rawRel) {
            $mappedType = $this->mapper->mapRelationship($rawRel->type);
            $fromLabel = $this->mapper->mapLabel($rawRel->fromLabel, $domainContext);
            $toLabel = $this->mapper->mapLabel($rawRel->toLabel, $domainContext);
            $confidence = $this->scorer->scoreRelationship($rawRel);

            $mappedRel = $rawRel->withMapped($mappedType, $fromLabel, $toLabel, $confidence);
            $validation = $this->validator->validateRelationship($mappedRel);
            if (! $validation['valid']) {
                $rejected[] = [
                    'kind' => 'relationship',
                    'type' => $mappedRel->type,
                    'from' => $mappedRel->fromExternalId,
                    'to' => $mappedRel->toExternalId,
                    'reason' => $validation['reason'],
                ];
                continue;
            }

            $fromKey = $idMap["{$fromLabel}:{$mappedRel->fromExternalId}"] ?? "{$fromLabel}:{$mappedRel->fromExternalId}";
            $toKey = $idMap["{$toLabel}:{$mappedRel->toExternalId}"] ?? "{$toLabel}:{$mappedRel->toExternalId}";
            $edgeKey = "{$fromKey}-[:{$mappedType}]->{$toKey}";

            $edge = [
                'key' => $edgeKey,
                'type' => $mappedType,
                'from' => $fromKey,
                'to' => $toKey,
                'attributes' => $mappedRel->attributes,
                'confidence' => $mappedRel->confidence,
                'provenance' => [$mappedRel->provenance->toArray()],
            ];

            if (isset($this->graphEdges[$tenant][$edgeKey])) {
                $edge['provenance'] = array_merge(
                    $this->graphEdges[$tenant][$edgeKey]['provenance'] ?? [],
                    $edge['provenance'],
                );
            } else {
                $relationshipsAdded++;
            }

            $this->graphEdges[$tenant][$edgeKey] = $edge;
            $deltaEdges[$edgeKey] = $edge;
            $provenance[] = $mappedRel->provenance;
        }

        return new EnrichmentResult(
            tenant: $tenant,
            domainContext: $domainContext,
            entitiesCreated: $created,
            entitiesUpdated: $updated,
            duplicatesMerged: $merged,
            relationshipsAdded: $relationshipsAdded,
            rejectedCount: count($rejected),
            rejected: $rejected,
            provenance: $provenance,
            delta: [
                'nodes' => array_values($deltaNodes),
                'edges' => array_values($deltaEdges),
            ],
            quarantinedCount: count($quarantined),
            quarantined: $quarantined,
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function quarantined(string $tenant): array
    {
        return $this->quarantined[$tenant] ?? [];
    }

    /**
     * @return array{nodes: array<string, array<string, mixed>>, edges: array<string, array<string, mixed>>}
     */
    public function snapshot(string $tenant): array
    {
        return [
            'nodes' => $this->graphNodes[$tenant] ?? [],
            'edges' => $this->graphEdges[$tenant] ?? [],
        ];
    }

    private function resolveExtractor(string $sourceType): EnrichmentExtractor
    {
        foreach ($this->extractors as $extractor) {
            if ($extractor->supports($sourceType)) {
                return $extractor;
            }
        }

        throw new InvalidArgumentException("No enrichment extractor registered for source type: {$sourceType}");
    }
}
