<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Findings\Sources;

use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Domain\Intelligence\IntelligenceEngine;
use Throwable;

/**
 * Pattern Detection for EB — reuses PatternDetector::detect() EXACTLY as
 * computed by the existing, cached IntelligenceEngine::forOrganization()
 * composition; no new statistics, no new query. Two primitives:
 *
 *   - significant trends ("moving"): OLS slope that clears its own
 *     standard error (|t| >= 2) — a measured fact about what already
 *     happened, never a projection.
 *   - concentrations: a single field value accounting for >=40% of a
 *     dataset.
 *
 * Both are `claim_kind = observation` over a deterministic, non-generated
 * computation, so both classify VALIDATED_FACT.
 */
final class PatternFindingSource implements FindingSource
{
    public function __construct(private readonly IntelligenceEngine $engine)
    {
    }

    public function key(): string
    {
        return 'operational_patterns';
    }

    public function fetch(array $filters, string $tenantId): array
    {
        try {
            $result = $this->engine->forOrganization($tenantId);
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'intelligence_engine_unavailable', 'drafts' => []];
        }

        $patterns = $result['patterns'] ?? null;

        if ($patterns === null) {
            return ['available' => false, 'reason' => 'patterns_unavailable', 'drafts' => []];
        }

        $drafts = [];

        foreach ($patterns['moving'] ?? [] as $trend) {
            $drafts[] = $this->trendDraft($trend, $tenantId);
        }

        foreach ($patterns['concentrations'] ?? [] as $concentration) {
            $drafts[] = $this->concentrationDraft($concentration, $tenantId);
        }

        return ['available' => true, 'reason' => null, 'drafts' => $drafts];
    }

    private function trendDraft(array $trend, string $tenantId): array
    {
        $statement = sprintf(
            '%s (%s) moved from %s to %s across %s month(s) (t=%s).',
            $trend['label'] ?? $trend['area'], $trend['direction'], $trend['fittedFirst'] ?? '?', $trend['fittedLast'] ?? '?', $trend['periods'] ?? '?', $trend['significance'] ?? '?'
        );

        return [
            'source_key' => $this->key(),
            'source_ref' => ['table' => null, 'id' => null],
            'tenant_scope' => ['tenant_id' => $tenantId, 'module' => (string) ($trend['area'] ?? 'intelligence')],
            'finding_type' => FindingVocabulary::TYPE_OPERATIONAL_PATTERN,
            'claim_kind' => FindingVocabulary::OBSERVATION,
            'graph_paths' => [],
            'evidence' => [[
                'ref_type' => 'inline_computation', 'id' => null, 'kind' => 'ols_trend', 'role' => 'supporting',
                'summary' => sprintf('OLS fit over %s period(s), significance t=%s, r2=%s.', $trend['periods'] ?? '?', $trend['significance'] ?? '?', $trend['fitQuality'] ?? 'n/a'),
                'verified' => true, 'is_generated' => false, 'graph_backed' => false, 'observed_at' => now()->toIso8601String(),
            ]],
            'confidence' => null,
            'confidence_basis' => ['kind' => FindingVocabulary::CONFIDENCE_NONE, 'method' => null, 'explanation' => 'A direction is reported only when the slope clears its own standard error — this is a pass/fail test, not a probability.'],
            'review' => ['status' => FindingVocabulary::REVIEW_NOT_REVIEWABLE, 'reviewed_by' => null, 'reviewed_at' => null, 'human_attributable' => false],
            'limitations' => ['A trend describes what already happened in the data to date, not a projection forward.'],

            'what_changed' => $statement,
            'who_is_affected' => (string) ($trend['area'] ?? 'the organization'),
            'when_did_it_start' => now()->toIso8601String(),
            'how_large_is_the_gap' => isset($trend['changePct']) && $trend['changePct'] !== null ? sprintf('%.1f%% change', (float) $trend['changePct']) : sprintf('%s periods fitted', $trend['periods'] ?? '?'),
            'what_evidence_supports_it' => [['what' => 'periods fitted', 'count' => (int) ($trend['periods'] ?? 0)]],
            // A real, true falsifier — this IS how a trend claim is disproven.
            'what_would_falsify_it' => 'If the next data refresh re-fits this series and the slope no longer clears its own standard error, this trend is no longer reported.',
            // SufficiencyCheck::QUESTIONS requires a non-null answer for every
            // question — 'not_applicable' is an honest, literal sentinel (never
            // a fabricated family): an OBSERVATION asserts no cause by definition.
            'what_is_the_root_cause_family' => 'not_applicable',

            '_dedupe_key' => sprintf('%s:trend:%s', $tenantId, $trend['key'] ?? $statement),
        ];
    }

    private function concentrationDraft(array $concentration, string $tenantId): array
    {
        return [
            'source_key' => $this->key(),
            'source_ref' => ['table' => null, 'id' => null],
            'tenant_scope' => ['tenant_id' => $tenantId, 'module' => (string) ($concentration['area'] ?? 'intelligence')],
            'finding_type' => FindingVocabulary::TYPE_OPERATIONAL_PATTERN,
            'claim_kind' => FindingVocabulary::OBSERVATION,
            'graph_paths' => [],
            'evidence' => [[
                'ref_type' => 'inline_computation', 'id' => null, 'kind' => 'concentration', 'role' => 'supporting',
                'summary' => $concentration['detail'] ?? '', 'verified' => true, 'is_generated' => false, 'graph_backed' => false, 'observed_at' => now()->toIso8601String(),
            ]],
            'confidence' => null,
            'confidence_basis' => ['kind' => FindingVocabulary::CONFIDENCE_NONE, 'method' => null, 'explanation' => 'This is a measured share, not a probabilistic claim.'],
            'review' => ['status' => FindingVocabulary::REVIEW_NOT_REVIEWABLE, 'reviewed_by' => null, 'reviewed_at' => null, 'human_attributable' => false],
            'limitations' => ['Concentration is not, by itself, a judgement that the condition is unhealthy — it states that exposure is not spread.'],

            'what_changed' => $concentration['title'] ?? '',
            'who_is_affected' => (string) ($concentration['area'] ?? 'the organization'),
            'when_did_it_start' => now()->toIso8601String(),
            'how_large_is_the_gap' => sprintf('%s of %s records (%.0f%%)', $concentration['records'] ?? 0, $concentration['of'] ?? 0, (float) ($concentration['share'] ?? 0) * 100),
            'what_evidence_supports_it' => [['what' => 'records sharing this value', 'count' => (int) ($concentration['records'] ?? 0)]],
            'what_would_falsify_it' => 'If the next data refresh no longer shows this value accounting for at least 40% of the dataset, this concentration is no longer reported.',
            'what_is_the_root_cause_family' => 'not_applicable',

            '_dedupe_key' => sprintf('%s:concentration:%s:%s', $tenantId, $concentration['area'] ?? '', $concentration['field'] ?? ''),
        ];
    }
}
