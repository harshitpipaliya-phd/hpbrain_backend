<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Findings\Sources;

use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Domain\Intelligence\IntelligenceEngine;
use Throwable;

/**
 * Operational Gaps for EB — reuses GapDetector::detect() EXACTLY as computed
 * by IntelligenceEngine::forOrganization(); no new query. Added 2026-12-31:
 * EB's Finding contract already wraps RiskAnalyzer (2 sources) and
 * PatternDetector (1 source), but GapDetector's own output — named,
 * closeable absences, not just low scores — never reached this shape before.
 *
 * Always `claim_kind = observation`: a gap is a measured absence right now
 * ("27 recommendations never reached a decision"), not a causal story or a
 * forecast — `what_is_the_root_cause_family` is the `not_applicable`
 * sentinel for exactly this reason (FindingComposer::buildFinding() converts
 * it back to a clean null). FindingClassifier::classifyObservation() marks
 * it VALIDATED_FACT as long as the evidence is verified and not
 * AI-generated, which GapDetector's own row-count evidence honestly is.
 */
final class OperationalGapFindingSource implements FindingSource
{
    public function __construct(private readonly IntelligenceEngine $engine)
    {
    }

    public function key(): string
    {
        return 'operational_gap';
    }

    public function fetch(array $filters, string $tenantId): array
    {
        try {
            $result = $this->engine->forOrganization($tenantId);
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'intelligence_engine_unavailable', 'drafts' => []];
        }

        $gaps = $result['gaps']['gaps'] ?? null;

        if ($gaps === null) {
            return ['available' => false, 'reason' => 'gaps_unavailable', 'drafts' => []];
        }

        $drafts = [];

        foreach ($gaps as $gap) {
            $drafts[] = $this->toDraft($gap, $tenantId);
        }

        return ['available' => true, 'reason' => null, 'drafts' => $drafts];
    }

    private function toDraft(array $gap, string $tenantId): array
    {
        $evidence = [];
        foreach ((array) ($gap['evidence'] ?? []) as $item) {
            $evidence[] = [
                'ref_type' => 'inline_computation',
                'id' => null,
                'kind' => $gap['kind'] ?? 'gap',
                'role' => 'supporting',
                'summary' => sprintf('%s: %s', $item['what'] ?? '', $item['count'] ?? ''),
                'verified' => true,
                'is_generated' => false,
                'graph_backed' => false,
                'observed_at' => now()->toIso8601String(),
            ];
        }

        if ($evidence === []) {
            $evidence[] = [
                'ref_type' => 'inline_computation', 'id' => null, 'kind' => $gap['kind'] ?? 'gap', 'role' => 'supporting',
                'summary' => (string) ($gap['detail'] ?? ''), 'verified' => true, 'is_generated' => false, 'graph_backed' => false, 'observed_at' => now()->toIso8601String(),
            ];
        }

        $confidenceValue = $gap['confidence']['value'] ?? null;

        return [
            'source_key' => $this->key(),
            'source_ref' => ['table' => null, 'id' => (string) ($gap['id'] ?? null)],
            'tenant_scope' => ['tenant_id' => $tenantId, 'module' => (string) ($gap['area'] ?? 'intelligence')],
            'finding_type' => FindingVocabulary::TYPE_OPERATIONAL_GAP,
            'claim_kind' => FindingVocabulary::OBSERVATION,
            'graph_paths' => [],
            'evidence' => $evidence,
            'confidence' => $confidenceValue !== null ? (float) $confidenceValue : null,
            'confidence_basis' => $confidenceValue !== null
                ? ['kind' => FindingVocabulary::CONFIDENCE_MEASURED, 'method' => 'eb.gap_detector.'.($gap['kind'] ?? 'unknown'), 'explanation' => 'Computed by GapDetector from the components named in this finding\'s evidence.']
                : ['kind' => FindingVocabulary::CONFIDENCE_NONE, 'method' => null, 'explanation' => 'No confidence value was computed for this gap.'],
            'review' => ['status' => FindingVocabulary::REVIEW_NOT_REVIEWABLE, 'reviewed_by' => null, 'reviewed_at' => null, 'human_attributable' => false],
            'limitations' => ['This is a named, closeable gap, not a severity score -- see this finding\'s `what_would_falsify_it` for exactly what would close it.'],

            'what_changed' => sprintf('%s. %s', $gap['title'] ?? '', $gap['detail'] ?? ''),
            'who_is_affected' => (string) ($gap['area'] ?? 'the organization'),
            'when_did_it_start' => now()->toIso8601String(),
            'how_large_is_the_gap' => isset($gap['reachBasis']) && $gap['reachBasis'] !== ''
                ? (string) $gap['reachBasis']
                : 'not recorded',
            'what_evidence_supports_it' => $evidence,
            'what_would_falsify_it' => (string) ($gap['closedWhen'] ?? 'If the condition named in this gap\'s evidence no longer holds on the next data refresh, it is closed.'),
            'what_is_the_root_cause_family' => 'not_applicable',

            '_dedupe_key' => sprintf('%s:%s', $tenantId, $gap['id'] ?? $gap['title'] ?? uniqid('', true)),
        ];
    }
}
