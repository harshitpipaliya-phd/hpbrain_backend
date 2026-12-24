<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Findings\Sources;

use App\Domain\Intelligence\Findings\FindingVocabulary;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Draft findings from `hpbrain_hypotheses` joined to `hpbrain_cases` — the
 * one genuinely cross-domain hypothesis mechanism in EB (every Signal
 * domain eventually routes through the same Case -> Hypothesis chain).
 * Always `claim_kind = explanatory_inference`: a hypothesis is a causal
 * story about WHY, so FindingClassifier's rule means these are always
 * HYPOTHESIS, never VALIDATED_FACT, whatever their stored confidence.
 *
 * `root_cause_family` is read directly off the row — EB already requires
 * it at creation (HypothesisController::store()), unlike K-12/G2G, which
 * have no such taxonomy at all yet.
 *
 * No `confirmed_by`/`reviewed_by` column exists on this table
 * (HypothesisController::confirm()/support()/reject() flip `status` only)
 * — but this does not matter for classification here, since an
 * explanatory_inference claim is always HYPOTHESIS by rule regardless of
 * review state.
 */
final class HypothesisFindingSource implements FindingSource
{
    public function key(): string
    {
        return 'hpbrain_hypotheses';
    }

    public function fetch(array $filters, string $tenantId): array
    {
        if (! Schema::hasTable('hpbrain_hypotheses') || ! Schema::hasTable('hpbrain_cases')) {
            return ['available' => false, 'reason' => 'hypotheses_table_unavailable', 'drafts' => []];
        }

        $query = DB::table('hpbrain_hypotheses as h')
            ->join('hpbrain_cases as c', 'c.id', '=', 'h.case_id')
            ->where('h.tenant_id', $tenantId)
            ->where('c.tenant_id', $tenantId);

        if (isset($filters['case_id'])) {
            $query->where('h.case_id', $filters['case_id']);
        }

        $rows = $query->select('h.*', 'c.title as case_title', 'c.signal_id')
            ->orderByDesc('h.created_date')
            ->limit((int) ($filters['limit'] ?? 100))
            ->get();

        $drafts = [];
        foreach ($rows as $row) {
            $drafts[] = $this->toDraft($row, $tenantId);
        }

        return ['available' => true, 'reason' => null, 'drafts' => $drafts];
    }

    private function toDraft(object $row, string $tenantId): array
    {
        $supportingIds = $row->supporting_evidence_ids ? (json_decode((string) $row->supporting_evidence_ids, true) ?: []) : [];
        $evidence = $this->evidenceFor($supportingIds, $tenantId);

        $evidenceStatus = match ($row->status) {
            'confirmed', 'supported' => FindingVocabulary::EVIDENCE_SUPPORTED,
            'rejected' => FindingVocabulary::EVIDENCE_REFUTED,
            default => $evidence === [] ? FindingVocabulary::EVIDENCE_NONE : FindingVocabulary::EVIDENCE_MIXED,
        };

        return [
            // Finding-specific fields.
            'source_key' => $this->key(),
            'source_ref' => ['table' => 'hpbrain_hypotheses', 'id' => (string) $row->id],
            'tenant_scope' => ['tenant_id' => $tenantId, 'module' => 'intelligence'],
            'finding_type' => FindingVocabulary::TYPE_EXPLANATORY_HYPOTHESIS,
            'claim_kind' => FindingVocabulary::EXPLANATORY_INFERENCE,
            'graph_paths' => [],
            'evidence' => $evidence,
            'evidence_status' => $evidenceStatus,
            'confidence' => $row->confidence !== null ? (float) $row->confidence : null,
            'confidence_basis' => $row->confidence !== null
                ? ['kind' => FindingVocabulary::CONFIDENCE_UNRECORDED, 'method' => null, 'explanation' => 'A confidence value is stored (hpbrain_hypotheses.confidence defaults to 0.5), but no calculation method was recorded for it.']
                : ['kind' => FindingVocabulary::CONFIDENCE_NONE, 'method' => null, 'explanation' => 'No confidence value was recorded.'],
            'review' => [
                'status' => match ($row->status) {
                    'confirmed' => FindingVocabulary::REVIEW_CONFIRMED,
                    'rejected' => FindingVocabulary::REVIEW_REJECTED,
                    'supported' => FindingVocabulary::REVIEW_PENDING,
                    default => FindingVocabulary::REVIEW_UNREVIEWED,
                },
                'reviewed_by' => null,
                'reviewed_at' => null,
                // No confirmed_by/reviewed_by column exists — never attributable from
                // this table alone. Irrelevant to classification here (R2 always applies).
                'human_attributable' => false,
            ],
            'limitations' => array_values(array_filter([
                $evidence === [] ? 'No evidence has been attached to this hypothesis yet.' : null,
                $row->status === 'rejected' ? ('Rejected: '.($row->rejected_reason ?: 'no reason recorded')) : null,
            ])),

            // SufficiencyCheck::QUESTIONS fields — this draft IS the case frame.
            'what_changed' => $row->statement,
            'who_is_affected' => $row->case_title ?: ('Case '.$row->case_id),
            'when_did_it_start' => $row->created_date,
            'how_large_is_the_gap' => $evidence !== [] ? sprintf('%d supporting evidence item(s)', count($evidence)) : null,
            'what_evidence_supports_it' => $evidence !== [] ? $evidence : null,
            'what_would_falsify_it' => 'If this hypothesis is rejected with a recorded reason, or evidence contradicting it is attached, it is falsified.',
            'what_is_the_root_cause_family' => $row->root_cause_family,

            '_dedupe_key' => sprintf('%s:%s', $tenantId, $row->id),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function evidenceFor(array $evidenceIds, string $tenantId): array
    {
        if ($evidenceIds === [] || ! Schema::hasTable('hpbrain_evidence')) {
            return [];
        }

        $rows = DB::table('hpbrain_evidence')
            ->whereIn('id', $evidenceIds)
            ->where('tenant_id', $tenantId)
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'ref_type' => 'hpbrain_evidence',
                'id' => (string) $row->id,
                'kind' => $row->evidence_type,
                'role' => 'supporting',
                'summary' => is_string($row->content) ? mb_substr($row->content, 0, 200) : json_encode($row->content),
                'verified' => $row->status === 'active',
                'is_generated' => false,
                'graph_backed' => false,
                'observed_at' => $row->observed_date,
            ];
        }

        return $out;
    }
}
