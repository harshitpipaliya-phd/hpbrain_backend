<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Findings\Sources;

use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Domain\Intelligence\IntelligenceEngine;
use Throwable;

/**
 * Decision quality for EB — reuses DecisionAnalyzer::analyse() EXACTLY as
 * computed by IntelligenceEngine::forOrganization(); no new query. Added
 * 2026-12-31: EB's Finding contract already wraps RiskAnalyzer, PatternDetector
 * and GapDetector, but DecisionAnalyzer's own output never reached this shape.
 *
 * DecisionAnalyzer returns a rich dashboard (acceptance rate, latency,
 * accuracy, scatter points by category) — most of that is a metric to chart,
 * not a discrete claim to assert. This source deliberately surfaces only the
 * four counted, already-named quality deficiencies (`quality.*` +
 * `state.syntheticDecisions`) that read as genuine findings in their own
 * right, not the whole dashboard — reporting every number here as a
 * "finding" would manufacture claims nobody asked this contract to make.
 * `accuracy.measurable === false` is deliberately NOT surfaced as a finding:
 * DecisionAnalyzer's own docblock says that state means undetermined, not
 * zero, and a Finding about an undetermined quantity is not a finding.
 *
 * Always `claim_kind = observation`: each is a measured count of decisions
 * with a named property right now, not a causal story or a forecast.
 */
final class OperationalDecisionFindingSource implements FindingSource
{
    public function __construct(private readonly IntelligenceEngine $engine)
    {
    }

    public function key(): string
    {
        return 'operational_decision_quality';
    }

    public function fetch(array $filters, string $tenantId): array
    {
        try {
            $result = $this->engine->forOrganization($tenantId);
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'intelligence_engine_unavailable', 'drafts' => []];
        }

        $decisions = $result['decisions'] ?? null;

        if ($decisions === null) {
            return ['available' => false, 'reason' => 'decisions_unavailable', 'drafts' => []];
        }

        $total = (int) ($decisions['state']['decisions'] ?? 0);

        if ($total === 0) {
            // Nothing to assess -- not the same as a deficiency count of zero.
            return ['available' => true, 'reason' => null, 'drafts' => []];
        }

        $drafts = [];

        $synthetic = (int) ($decisions['state']['syntheticDecisions'] ?? 0);
        if ($synthetic > 0) {
            $drafts[] = $this->draft(
                $tenantId,
                kind: 'synthetic_decisions',
                table: 'hpbrain_decisions',
                statement: (string) ($decisions['state']['provenanceNote'] ?? sprintf('%d of %d decisions were written by a seeder rather than taken by a person.', $synthetic, $total)),
                reachBasis: sprintf('%d of %d decisions', $synthetic, $total),
                count: $synthetic,
                what: 'decisions written by a seeder',
                falsifier: 'If these rows are corrected to a real decided_by, or removed, this count returns to zero on the next data refresh.',
            );
        }

        $withoutRationale = (int) ($decisions['quality']['withoutRationale'] ?? 0);
        if ($withoutRationale > 0) {
            $drafts[] = $this->draft(
                $tenantId,
                kind: 'decisions_without_rationale',
                table: 'hpbrain_decisions',
                statement: sprintf('%d of %d decisions have no recorded rationale.', $withoutRationale, $total),
                reachBasis: sprintf('%d of %d decisions', $withoutRationale, $total),
                count: $withoutRationale,
                what: 'decisions with no rationale text',
                falsifier: 'If a rationale is recorded for these decisions, this count drops on the next data refresh.',
            );
        }

        $withoutRecommendation = (int) ($decisions['quality']['withoutRecommendation'] ?? 0);
        if ($withoutRecommendation > 0) {
            $drafts[] = $this->draft(
                $tenantId,
                kind: 'decisions_without_recommendation',
                table: 'hpbrain_decisions',
                statement: sprintf('%d of %d decisions were made with no backing recommendation on record.', $withoutRecommendation, $total),
                reachBasis: sprintf('%d of %d decisions', $withoutRecommendation, $total),
                count: $withoutRecommendation,
                what: 'decisions with no linked recommendation',
                falsifier: 'If a recommendation is linked for these decisions, this count drops on the next data refresh.',
            );
        }

        $belowFloor = (int) ($decisions['quality']['belowConfidenceFloor'] ?? 0);
        if ($belowFloor > 0) {
            $floor = $decisions['quality']['confidenceFloor'] ?? null;
            $drafts[] = $this->draft(
                $tenantId,
                kind: 'decisions_below_confidence_floor',
                table: 'hpbrain_decisions',
                statement: sprintf(
                    '%d of %d decisions were recorded with a confidence below this organization\'s floor%s.',
                    $belowFloor,
                    $total,
                    $floor !== null ? sprintf(' of %.2f', (float) $floor) : ''
                ),
                reachBasis: sprintf('%d of %d decisions', $belowFloor, $total),
                count: $belowFloor,
                what: 'decisions below the confidence floor',
                falsifier: 'If these decisions\' recorded confidence is corrected, or the floor is changed, this count changes on the next data refresh.',
            );
        }

        return ['available' => true, 'reason' => null, 'drafts' => $drafts];
    }

    /** @return array<string, mixed> */
    private function draft(string $tenantId, string $kind, string $table, string $statement, string $reachBasis, int $count, string $what, string $falsifier): array
    {
        $evidence = [[
            'ref_type' => 'inline_computation',
            'id' => null,
            'kind' => $kind,
            'role' => 'supporting',
            'summary' => sprintf('%s: %d', $what, $count),
            'verified' => true,
            'is_generated' => false,
            'graph_backed' => false,
            'observed_at' => now()->toIso8601String(),
        ]];

        return [
            'source_key' => $this->key(),
            'source_ref' => ['table' => $table, 'id' => null],
            'tenant_scope' => ['tenant_id' => $tenantId, 'module' => 'decisions'],
            'finding_type' => FindingVocabulary::TYPE_OPERATIONAL_GAP,
            'claim_kind' => FindingVocabulary::OBSERVATION,
            'graph_paths' => [],
            'evidence' => $evidence,
            'confidence' => null,
            'confidence_basis' => ['kind' => FindingVocabulary::CONFIDENCE_NONE, 'method' => null, 'explanation' => 'A direct count, not a modelled estimate -- no confidence figure applies.'],
            'review' => ['status' => FindingVocabulary::REVIEW_NOT_REVIEWABLE, 'reviewed_by' => null, 'reviewed_at' => null, 'human_attributable' => false],
            'limitations' => ['This is a decision-quality deficiency count, not a severity score.'],

            'what_changed' => $statement,
            'who_is_affected' => 'the organization\'s decision pipeline',
            'when_did_it_start' => now()->toIso8601String(),
            'how_large_is_the_gap' => $reachBasis,
            'what_evidence_supports_it' => $evidence,
            'what_would_falsify_it' => $falsifier,
            'what_is_the_root_cause_family' => 'not_applicable',

            '_dedupe_key' => sprintf('%s:%s', $tenantId, $kind),
        ];
    }
}
