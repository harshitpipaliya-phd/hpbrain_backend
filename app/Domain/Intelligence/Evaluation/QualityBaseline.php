<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Evaluation;

/**
 * The metric registry for `graph:quality-evaluate` ("Engine 8" — Graph
 * Intelligence Evaluation and Controlled Self-Improvement) plus baseline
 * load/save/compare.
 *
 * EVERY METRIC BELOW WAS CHOSEN BY AUDITING EB's OWN ENGINES 1-7 FIRST, not
 * by porting K-12's `App\Domain\Intelligence\Evaluation\QualityBaseline`
 * blindly. EB has its own engine shapes, its own live data, and its own
 * gaps — several of which differ structurally from K-12's:
 *   - EB's `FindingComposer` (Engine 7) has NO `rejected` field on a source
 *     report at all (K-12's does) — so there is no `explainability.
 *     contract_rejection_rate` analogue here; `reasoning.undetermined_rate`
 *     is the honest EB-shaped replacement (drafts that failed
 *     SufficiencyCheck, a concept K-12's FindingComposer does not surface
 *     the same way).
 *   - EB already has THREE separate, dedicated per-engine evaluation
 *     harnesses K-12 does not: `graphrag:evaluate` (Engine 2),
 *     `graph-health:evaluate` (Engine 6), `graph:enrich-evaluate` (Engine 4).
 *     This registry deliberately does NOT re-run or duplicate any of them —
 *     see `IntelligenceEvaluationService`'s own docblock for exactly how
 *     each is reused or deferred to instead.
 *   - EB's Engine 5 (Relationship Discovery & Analytics) has real code and
 *     real tests, but `relationship_recommendations`/
 *     `relationship_recommendation_events` both have ZERO rows in this
 *     environment's live database today (confirmed by direct query) — every
 *     metric that would depend on real acceptance/rejection history is
 *     honestly `measurable_today => false` here, the same discipline this
 *     file's K-12 sibling already applies to its own
 *     `recommendation.kg_correction_acceptance`/`pal_improved_rate`.
 *
 * Every metric actually collected is either backed by a real, currently
 * measurable source (`IntelligenceEvaluationService::collectLive()`/
 * `runContract()`) or is explicitly listed with no value and an
 * `unblock_action` — never a fabricated 0% or 100% standing in for "we
 * don't actually know yet".
 */
final class QualityBaseline
{
    public const DATASET_VERSION = '1.0.0';

    /**
     * key => {area, direction (up|down better; null = informational only),
     * gate (must equal gate_value or the run fails --fail-on-gate),
     * tolerance (delta within this is "unchanged", not a regression),
     * measurable_today, unblock_action (set only when measurable_today is false)}.
     *
     * @var array<string, array{area: string, direction: ?string, gate: bool, gate_value?: float, tolerance: float, measurable_today: bool, unblock_action?: string}>
     */
    public const METRICS = [
        // ---- Engine 1 — graph construction / outbox sync -------------------
        // GraphOutbox -> GraphDrain -> Neo4j. Live data (79,754 rows at audit
        // time): 0 ever FAILED; 363 permanently stuck PENDING with
        // last_error='endpoint not found' because the Department/Person
        // org-chart family has no Neo4j write pipeline at all (GraphVocabulary's
        // own documented caveat). Both are real, queryable today.
        'sync.outbox_failed_rate' => [
            'area' => 'sync', 'direction' => 'down', 'gate' => false, 'tolerance' => 0.0, 'measurable_today' => true,
        ],
        'sync.outbox_missing_endpoint_rate' => [
            'area' => 'sync', 'direction' => 'down', 'gate' => false, 'tolerance' => 0.01, 'measurable_today' => true,
        ],
        // Whether the outbox is CURRENTLY being drained is a different claim
        // than "0% has ever failed". `graph:drain --once` is scheduled every
        // minute (routes/console.php) but is a documented no-op unless
        // GRAPH_DRIVER=neo4j and GRAPH_NEO4J_WRITES_ENABLED=true are both set
        // for that scheduled process, not just for a manual override run —
        // and this outbox's last `created_date` (newest enqueued fact) is
        // several days stale at audit time. Reporting a "% synced within N
        // minutes" SLA today would fabricate an actively-healthy pipeline
        // this installation's default config does not actually run.
        'sync.live_drain_health' => [
            'area' => 'sync', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => false,
            'unblock_action' => 'Set GRAPH_DRIVER=neo4j and GRAPH_NEO4J_WRITES_ENABLED=true for the actual scheduled process running routes/console.php\'s `graph:drain --once` (not just a manual CLI override), then measure the % of hpbrain_kg_graph_outbox rows reaching SENT within 5 minutes of created_date.',
        ],

        // ---- Engine 4 — enrichment (live traffic, NOT the fixture-batch
        // suite `graph:enrich-evaluate` already covers — see service docblock) --
        // Real (non-fixture) hpbrain_kg_enrichment_ingestion_log rows: every
        // one recorded so far rejected exactly 1 item via schema/vocabulary
        // validation and produced nothing else. Thin sample, genuinely real.
        'enrichment.live_validation_rejection_rate' => [
            'area' => 'enrichment', 'direction' => 'down', 'gate' => false, 'tolerance' => 0.2, 'measurable_today' => true,
        ],

        // ---- Engine 5 — relationship discovery & analytics -----------------
        // Static, deterministic fact (not live data): how many of
        // RelationshipRecommendationService's own CONTRADICTORY_PAIRS keys are
        // even reachable through GraphVocabulary::RELATIONSHIPS, the whitelist
        // RelationshipIngestService::ingest() actually gates real pushes
        // against. A regression here (coverage dropping further) means a
        // future contradiction-rate metric would silently read ~0 for a
        // vocabulary reason, not a data-quality reason.
        'relationship.contradiction_vocabulary_coverage' => [
            'area' => 'relationship', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.0, 'measurable_today' => true,
        ],
        'relationship.recommendation_acceptance_rate' => [
            'area' => 'relationship', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => false,
            'unblock_action' => 'Approve or reject real relationship_recommendations rows via POST /api/v1/graph/{tenantId}/relationship-recommendations/{id}/approve|reject (0 rows exist in this environment\'s live table today — RelationshipIngestService::ingest() has never completed a write that reached that table).',
        ],
        'relationship.neo4j_projection_success_rate' => [
            'area' => 'relationship', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => false,
            'unblock_action' => 'Requires relationship_recommendation_acceptance_rate\'s unblock first, AND a persisted noop-vs-error column on the row (RelationshipRecommendationGovernanceService::project() currently only logs that distinction via Log::warning, so COUNT(promoted_at IS NOT NULL)/COUNT(status=APPROVED) alone cannot separate "not yet attempted" from "attempted and failed").',
        ],

        // ---- Engine 6 — graph health monitoring / governance ---------------
        // Reused, not duplicated: GraphHealthEvaluationService already replays
        // GraphHealthEvaluationDataset's cases through the real
        // GraphChangeGovernanceService lifecycle, deterministically, with no
        // DB/Neo4j writes (its own docblock). This metric calls that service
        // directly rather than re-implementing its lifecycle assertions.
        'health.governance_lifecycle_pass_rate' => [
            'area' => 'health', 'direction' => 'up', 'gate' => true, 'gate_value' => 1.0, 'tolerance' => 0.0, 'measurable_today' => true,
        ],
        // graph_health_proposals has 0 rows in this environment's live DB
        // today (confirmed by direct query) — same honest gap K-12's own
        // sibling metric discloses for its own copy of this exact table.
        'health.correction_acceptance_rate' => [
            'area' => 'health', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => false,
            'unblock_action' => 'Approve or reject real graph_health_proposals rows via POST /api/v1/health/proposals/{id}/approve|reject (0 rows exist in this environment\'s live table today).',
        ],

        // ---- Engine 7 — graph reasoning / findings --------------------------
        // FindingComposer::compose() already self-reports a per-source
        // {state, count} report and a separate `undetermined` list (drafts
        // that failed SufficiencyCheck) — these three metrics tabulate what
        // the engine itself already computes, not a re-derivation.
        'reasoning.source_health_ratio' => [
            'area' => 'reasoning', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => true,
        ],
        'reasoning.undetermined_rate' => [
            'area' => 'reasoning', 'direction' => 'down', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => true,
        ],
        'reasoning.confidence_measured_rate' => [
            'area' => 'reasoning', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => true,
        ],
        // Straight SQL over hpbrain_hypotheses/hpbrain_evidence — independent
        // of calling FindingComposer at all.
        'reasoning.hypothesis_evidence_attachment_rate' => [
            'area' => 'reasoning', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => true,
        ],
        // ReasoningEngineController's ADR-004 EXPLAIN/ASSESS/RECOMMEND/EVALUATE
        // verb pipeline persists nothing for an UNDETERMINED run by design, and
        // has zero production callers today (confirmed: only
        // src/api/reasoning-engine.ts references it, itself never imported by
        // any mounted screen) — there is no real invocation log to compute an
        // outcome rate from.
        'reasoning.verb_pipeline_outcome_rate' => [
            'area' => 'reasoning', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => false,
            'unblock_action' => 'ReasoningEngineController\'s EXPLAIN/ASSESS/RECOMMEND/EVALUATE verbs have no production caller and persist nothing on an UNDETERMINED outcome by design. Add invocation logging (regardless of outcome) before any live-traffic metric is possible here.',
        ],

        // ---- Cross-cutting: this command's own contract/isolation suite -----
        'isolation.case_pass_rate' => [
            'area' => 'isolation', 'direction' => 'up', 'gate' => true, 'gate_value' => 1.0, 'tolerance' => 0.0, 'measurable_today' => true,
        ],
        'contract.case_pass_rate' => [
            'area' => 'contract', 'direction' => 'up', 'gate' => true, 'gate_value' => 1.0, 'tolerance' => 0.0, 'measurable_today' => true,
        ],
        'contract.evidence_retrieval_precision' => [
            'area' => 'contract', 'direction' => 'up', 'gate' => true, 'gate_value' => 1.0, 'tolerance' => 0.0, 'measurable_today' => true,
        ],
    ];

    /** @return array<string, mixed>|null */
    public function load(string $path): ?array
    {
        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    /** @param  array<string, float|null>  $metrics */
    public function save(string $path, array $metrics, string $tenant): void
    {
        $payload = [
            'dataset_version' => self::DATASET_VERSION,
            'generated_at' => now()->toAtomString(),
            'tenant' => $tenant,
            'metrics' => $metrics,
        ];

        file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    /**
     * Direction-aware comparison against the baseline. A metric absent from
     * `$current` is `not_measurable` regardless of what the baseline says —
     * never silently compared as if it were 0.
     *
     * @param  array<string, float|null>  $current
     * @param  array<string, mixed>|null  $baseline
     * @return array<string, array{status: string, current: float|null, baseline: float|null, delta: float|null, unblock_action?: string}>
     */
    public function compare(array $current, ?array $baseline): array
    {
        $baselineMetrics = is_array($baseline['metrics'] ?? null) ? $baseline['metrics'] : [];
        $versionMismatch = $baseline !== null && ($baseline['dataset_version'] ?? null) !== self::DATASET_VERSION;

        $report = [];

        foreach (self::METRICS as $key => $spec) {
            $value = $current[$key] ?? null;
            $before = is_numeric($baselineMetrics[$key] ?? null) ? (float) $baselineMetrics[$key] : null;

            if ($value === null) {
                // Always the same keys, 'unblock_action' included as null
                // when absent — a consumer must never need to guess which
                // keys exist for which status.
                $report[$key] = [
                    'status' => 'not_measurable',
                    'current' => null,
                    'baseline' => $before,
                    'delta' => null,
                    'unblock_action' => $spec['unblock_action'] ?? null,
                ];

                continue;
            }

            if ($spec['gate'] && abs($value - $spec['gate_value']) > 1e-9) {
                $report[$key] = ['status' => 'gate_breach', 'current' => $value, 'baseline' => $before, 'delta' => $before !== null ? round($value - $before, 4) : null, 'unblock_action' => null];

                continue;
            }

            if ($before === null) {
                $report[$key] = ['status' => 'no_baseline', 'current' => $value, 'baseline' => null, 'delta' => null, 'unblock_action' => null];

                continue;
            }

            if ($versionMismatch) {
                $report[$key] = ['status' => 'incomparable', 'current' => $value, 'baseline' => $before, 'delta' => null, 'unblock_action' => null];

                continue;
            }

            $delta = round($value - $before, 4);
            $direction = $spec['direction'];
            $regressed = $direction === 'up' ? $delta < -$spec['tolerance'] : ($direction === 'down' ? $delta > $spec['tolerance'] : false);
            $improved = $direction === 'up' ? $delta > $spec['tolerance'] : ($direction === 'down' ? $delta < -$spec['tolerance'] : false);

            $report[$key] = [
                'status' => $regressed ? 'regressed' : ($improved ? 'improved' : 'unchanged'),
                'current' => $value,
                'baseline' => $before,
                'delta' => $delta,
                'unblock_action' => null,
            ];
        }

        return $report;
    }
}
