<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Findings\Sources;

use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Domain\Intelligence\IntelligenceEngine;
use Throwable;

/**
 * Root Cause Analysis for EB — reuses RiskAnalyzer::analyse() EXACTLY as
 * computed by IntelligenceEngine::forOrganization(); no new query. Every
 * DERIVED risk (registered=false) already carries a `rootCauseFamily` from
 * EB's own 8-category taxonomy and a `generator` naming the rule that
 * produced it — this source reshapes that, it does not recompute it.
 *
 * Always `claim_kind = explanatory_inference`: "this is a risk BECAUSE of
 * X" is a causal attribution, so FindingClassifier always returns
 * HYPOTHESIS here, never VALIDATED_FACT — matching RiskAnalyzer's own
 * "derived risks are not registered risks" discipline (an unowned,
 * system-derived claim, not an audited fact).
 *
 * Excludes:
 *  - registered risks (a human already owns these — not this source's claim to make)
 *  - the `adverse_trend` generator (forward-looking; see OperationalFutureRiskFindingSource)
 */
final class OperationalRiskRootCauseFindingSource implements FindingSource
{
    private const EXCLUDED_GENERATORS = ['adverse_trend'];

    public function __construct(private readonly IntelligenceEngine $engine)
    {
    }

    public function key(): string
    {
        return 'operational_risk_root_cause';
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
            if (! empty($risk['registered']) || in_array($risk['generator'] ?? null, self::EXCLUDED_GENERATORS, true)) {
                continue;
            }

            $drafts[] = $this->toDraft($risk, $tenantId);
        }

        return ['available' => true, 'reason' => null, 'drafts' => $drafts];
    }

    private function toDraft(array $risk, string $tenantId): array
    {
        $evidence = [];
        foreach ((array) ($risk['evidence'] ?? []) as $item) {
            $evidence[] = [
                'ref_type' => 'inline_computation',
                'id' => null,
                'kind' => $risk['generator'] ?? 'risk',
                'role' => 'supporting',
                'summary' => sprintf('%s: %s', $item['what'] ?? '', $item['count'] ?? ''),
                'verified' => true,
                'is_generated' => false,
                'graph_backed' => false,
                'observed_at' => now()->toIso8601String(),
            ];
        }

        $confidenceValue = $risk['confidence']['value'] ?? null;

        return [
            'source_key' => $this->key(),
            'source_ref' => ['table' => null, 'id' => (string) ($risk['id'] ?? null)],
            'tenant_scope' => ['tenant_id' => $tenantId, 'module' => (string) ($risk['area'] ?? 'intelligence')],
            'finding_type' => FindingVocabulary::TYPE_RISK_SIGNAL,
            'claim_kind' => FindingVocabulary::EXPLANATORY_INFERENCE,
            'graph_paths' => [],
            'evidence' => $evidence !== [] ? $evidence : [[
                'ref_type' => 'inline_computation', 'id' => null, 'kind' => $risk['generator'] ?? 'risk', 'role' => 'supporting',
                'summary' => (string) ($risk['detail'] ?? ''), 'verified' => true, 'is_generated' => false, 'graph_backed' => false, 'observed_at' => now()->toIso8601String(),
            ]],
            'confidence' => $confidenceValue !== null ? (float) $confidenceValue : null,
            'confidence_basis' => $confidenceValue !== null
                ? ['kind' => FindingVocabulary::CONFIDENCE_MEASURED, 'method' => 'eb.risk_analyzer.'.($risk['generator'] ?? 'unknown'), 'explanation' => 'Computed by RiskAnalyzer from the components named in this finding\'s evidence.']
                : ['kind' => FindingVocabulary::CONFIDENCE_NONE, 'method' => null, 'explanation' => 'No confidence value was computed for this risk.'],
            'review' => ['status' => FindingVocabulary::REVIEW_NOT_REVIEWABLE, 'reviewed_by' => null, 'reviewed_at' => null, 'human_attributable' => false],
            'limitations' => array_values(array_filter([
                ($risk['impactKind'] ?? null) === 'magnitude_proxy' ? 'Impact is a magnitude proxy (share of recorded work touched), not a cost estimate — '.($risk['impactBasis'] ?? '').'.' : null,
                'This is a derived, unowned finding — nothing was written to the risk register.',
            ])),

            'what_changed' => sprintf('%s. %s', $risk['title'] ?? '', $risk['detail'] ?? ''),
            'who_is_affected' => (string) ($risk['area'] ?? 'the organization'),
            'when_did_it_start' => now()->toIso8601String(),
            'how_large_is_the_gap' => ($risk['affectedRecords'] ?? null) !== null ? sprintf('%s affected record(s)', $risk['affectedRecords']) : null,
            // Always non-empty: RiskAnalyzer's own derived() requires a real
            // evidence array from every generator, but this fallback keeps the
            // sufficiency gate correct even if that ever changes.
            'what_evidence_supports_it' => $evidence !== [] ? $evidence : [['what' => 'risk detail', 'count' => 1]],
            'what_would_falsify_it' => (string) ($risk['recommendedAction'] ?? 'If the condition named in this risk\'s evidence no longer holds on the next data refresh, it is falsified.'),
            'what_is_the_root_cause_family' => $risk['rootCauseFamily'] ?? null,

            '_dedupe_key' => sprintf('%s:%s', $tenantId, $risk['id'] ?? $risk['title'] ?? uniqid('', true)),
        ];
    }
}
