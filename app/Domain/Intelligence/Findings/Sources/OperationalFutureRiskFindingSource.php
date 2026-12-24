<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Findings\Sources;

use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Domain\Intelligence\IntelligenceEngine;
use Throwable;

/**
 * Future Risk for EB — the one genuinely forward-looking RiskAnalyzer
 * generator, `adverse_trend` (RiskAnalyzer::deteriorationRisks()): a
 * significant OLS trend (|t| >= 2, PatternDetector's own bar) in an
 * adverse direction, combined with how much recorded work it touches.
 * Reused exactly as computed — no new query.
 *
 * Always `claim_kind = forecast`, so always PREDICTION, never asserts
 * causation (FindingClassifier's R1). `rootCauseFamily` is always
 * `'Process'` for this generator (a fixed property of the rule, per
 * RiskAnalyzer's own docblock) — reused, not re-derived.
 */
final class OperationalFutureRiskFindingSource implements FindingSource
{
    private const GENERATOR = 'adverse_trend';

    public function __construct(private readonly IntelligenceEngine $engine)
    {
    }

    public function key(): string
    {
        return 'operational_future_risk';
    }

    public function fetch(array $filters, string $tenantId): array
    {
        try {
            $result = $this->engine->forOrganization($tenantId);
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'intelligence_engine_unavailable', 'drafts' => []];
        }

        $risks = $result['risks']['risks'] ?? null;

        if ($risks === null) {
            return ['available' => false, 'reason' => 'risks_unavailable', 'drafts' => []];
        }

        $drafts = [];

        foreach ($risks as $risk) {
            if (($risk['generator'] ?? null) !== self::GENERATOR) {
                continue;
            }

            $drafts[] = $this->toDraft($risk, $tenantId);
        }

        return ['available' => true, 'reason' => null, 'drafts' => $drafts];
    }

    private function toDraft(array $risk, string $tenantId): array
    {
        $confidenceValue = $risk['confidence']['value'] ?? null;

        return [
            'source_key' => $this->key(),
            'source_ref' => ['table' => null, 'id' => (string) ($risk['id'] ?? null)],
            'tenant_scope' => ['tenant_id' => $tenantId, 'module' => (string) ($risk['area'] ?? 'intelligence')],
            'finding_type' => FindingVocabulary::TYPE_RISK_SIGNAL,
            'claim_kind' => FindingVocabulary::FORECAST,
            'graph_paths' => [],
            'evidence' => [[
                'ref_type' => 'inline_computation', 'id' => null, 'kind' => 'adverse_trend', 'role' => 'supporting',
                'summary' => (string) ($risk['detail'] ?? ''), 'verified' => true, 'is_generated' => false, 'graph_backed' => false, 'observed_at' => now()->toIso8601String(),
            ]],
            'confidence' => $confidenceValue !== null ? (float) $confidenceValue : null,
            'confidence_basis' => $confidenceValue !== null
                ? ['kind' => FindingVocabulary::CONFIDENCE_MEASURED, 'method' => 'eb.risk_analyzer.adverse_trend', 'explanation' => 'fitStrength (t against the reporting threshold of 2) + fitQuality (r2), the same components RiskAnalyzer::deteriorationRisks() computes.']
                : ['kind' => FindingVocabulary::CONFIDENCE_NONE, 'method' => null, 'explanation' => 'No confidence value was computed for this risk.'],
            'review' => ['status' => FindingVocabulary::REVIEW_NOT_REVIEWABLE, 'reviewed_by' => null, 'reviewed_at' => null, 'human_attributable' => false],
            'limitations' => [
                'This is a straight-line extrapolation of a past OLS trend, not a model of future causes.',
                'Impact is a magnitude proxy (share of recorded work touched), not a cost estimate.',
            ],

            'what_changed' => sprintf('%s. %s', $risk['title'] ?? '', $risk['detail'] ?? ''),
            'who_is_affected' => (string) ($risk['area'] ?? 'the organization'),
            'when_did_it_start' => now()->toIso8601String(),
            'how_large_is_the_gap' => ($risk['affectedRecords'] ?? null) !== null ? sprintf('%s affected record(s)', $risk['affectedRecords']) : 'not recorded',
            'what_evidence_supports_it' => [['what' => 'trend evidence', 'count' => count((array) ($risk['evidence'] ?? []))]],
            'what_would_falsify_it' => (string) ($risk['recommendedAction'] ?? 'If the next data refresh no longer shows this trend clearing its own standard error, this forecast is withdrawn.'),
            'what_is_the_root_cause_family' => $risk['rootCauseFamily'] ?? 'Process',

            '_dedupe_key' => sprintf('%s:%s', $tenantId, $risk['id'] ?? $risk['title'] ?? uniqid('', true)),
        ];
    }
}
