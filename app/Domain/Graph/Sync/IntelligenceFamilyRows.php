<?php

declare(strict_types=1);

namespace App\Domain\Graph\Sync;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Turns an EXISTING row of one of the seven intelligence-family tables into
 * the graph facts GraphOutbox would have been given at insert time.
 *
 * WHY THIS EXISTS SEPARATELY FROM THE LIVE PRODUCER WIRING. The live call
 * sites (SignalRepository::insert(), OperationalSignalWriter::raise(),
 * RecommendVerb::persist(), etc.) enqueue a fact from data they already hold
 * in memory at the moment of writing. graph:backfill-outbox and
 * graph:reconcile --fix instead start from a row already sitting in MySQL,
 * read cold — this class is the one place that knows how to turn such a row
 * back into the same shape, so both tools share it rather than each
 * re-deriving "what does a Case row's graph fact look like" independently
 * and risking the two definitions drifting apart.
 *
 * ONLY DIRECT, PRESENT-TENSE FACTS. A relationship is derived from a column
 * the row ACTUALLY HAS SET, read at scan time — not from how the row looked
 * when the live writer created it. This matters concretely for Case: at
 * insert time hpbrain_cases.signal_id is deliberately null (CaseSignalLinker
 * owns it, see that class), but by the time anything is scanning existing
 * rows, a real case has it populated, so reading it directly here is
 * correct rather than a shortcut.
 */
final class IntelligenceFamilyRows
{
    public static function table(string $label): string
    {
        return match ($label) {
            'Signal'         => 'hpbrain_signals',
            'Evidence'       => 'hpbrain_evidence',
            'Case'           => 'hpbrain_cases',
            'Hypothesis'     => 'hpbrain_hypotheses',
            'Recommendation' => 'hpbrain_recommendations',
            'Decision'       => 'hpbrain_decisions',
            'Capability'     => 'hpbrain_capabilities',
            'EsoDefinition'  => 'hpbrain_eso_definitions',
            'EsoExecution'   => 'hpbrain_eso_executions',
            'Outcome'        => 'hpbrain_outcomes',
            'Learning'       => 'hpbrain_learnings',
            'Risk'           => 'hpbrain_risks',
            'CapabilityProficiency' => 'hpbrain_capability_proficiency',
            'CapabilityTask'        => 'hpbrain_capability_tasks',
            'KnowledgeAsset'        => 'hpbrain_knowledge_assets',
            'Policy'                => 'hpbrain_policies',
            'Role'                  => 'hpbrain_roles',
            'ImportJob'             => 'hpbrain_import_jobs',
            default          => throw new InvalidArgumentException("IntelligenceFamilyRows given non-intelligence-family label \"{$label}\"."),
        };
    }

    /** @return array<int, string> every intelligence-family label, in sync dependency order (nodes with no intra-family dependency first) */
    public static function labels(): array
    {
        return [
            'Signal', 'Evidence', 'Case', 'Hypothesis', 'Recommendation', 'Decision', 'Capability',
            // EsoDefinition has no intra-family dependency (authored/seeded); EsoExecution depends on
            // both Decision (already above) and EsoDefinition; Outcome depends on Decision; Learning
            // depends on Outcome. Each listed after everything it can reference.
            'EsoDefinition', 'EsoExecution', 'Outcome', 'Learning',
            // Risk depends only on Decision/Recommendation (already above), when either is set.
            'Risk',
            // CapabilityTask depends only on Capability (already above). CapabilityProficiency
            // depends on Capability (via its assignment) and optionally Evidence (already above).
            'CapabilityTask', 'CapabilityProficiency',
            // KnowledgeAsset depends on Person/Department/Capability, all already above.
            'KnowledgeAsset',
            // Policy's own supersedes edge points at another Policy row, which does not
            // need to already be synced for the fact to enqueue (GraphOutbox does not
            // check target existence). Role has no intra-family dependency.
            'Policy', 'Role',
            // ImportJob has no intra-family dependency it can reconstruct from a cold
            // row — see GraphProjection::expandEntity()'s ImportJob comment.
            'ImportJob',
        ];
    }

    /** @return array<string, mixed> */
    public static function properties(string $label, object $row): array
    {
        return match ($label) {
            'Signal' => [
                'source'         => $row->source ?? null,
                'classification' => $row->classification ?? null,
                'priority'       => $row->priority ?? null,
                'severity'       => $row->severity ?? null,
                'status'         => $row->status ?? null,
            ],
            'Evidence' => [
                'source'        => $row->source ?? null,
                'evidence_type' => $row->evidence_type ?? null,
                'status'        => $row->status ?? null,
            ],
            'Case' => [
                'title'  => $row->title ?? null,
                'status' => $row->status ?? null,
            ],
            'Hypothesis' => [
                'root_cause_family' => $row->root_cause_family ?? null,
                'status'            => $row->status ?? null,
                'confidence'        => $row->confidence ?? null,
            ],
            'Recommendation' => [
                'title'    => $row->title ?? null,
                'category' => $row->category ?? null,
                'priority' => $row->priority ?? null,
                'status'   => $row->status ?? null,
            ],
            'Decision' => [
                'status'        => $row->status ?? null,
                'executor_type' => $row->executor_type ?? null,
            ],
            'Capability' => [
                'name'            => $row->name ?? null,
                'capability_code' => $row->capability_code ?? null,
                'category'        => $row->category ?? null,
                'status'          => $row->status ?? null,
            ],
            'EsoDefinition' => [
                'esoCode'   => $row->eso_code ?? null,
                'status'    => $row->status ?? null,
                'objective' => $row->objective ?? null,
            ],
            'EsoExecution' => [
                'status'       => $row->status ?? null,
                'executorType' => $row->executor_type ?? null,
            ],
            'Outcome' => [
                'result'     => $row->result ?? null,
                'confidence' => $row->confidence ?? null,
            ],
            'Learning' => [
                'pattern'    => $row->pattern ?? null,
                'reusable'   => $row->reusable ?? null,
                'confidence' => $row->confidence ?? null,
            ],
            'Risk' => [
                'category' => $row->category ?? null,
                'score'    => $row->score ?? null,
                'status'   => $row->status ?? null,
            ],
            'CapabilityProficiency' => [
                'capabilityState' => $row->capability_state ?? null,
                'assessedDate'    => $row->assessed_date ?? null,
            ],
            'CapabilityTask' => [
                'name'             => $row->name ?? null,
                'evidenceRequired' => $row->evidence_required ?? null,
            ],
            'KnowledgeAsset' => [
                'title'    => $row->title ?? null,
                'category' => $row->category ?? null,
                'status'   => $row->status ?? null,
            ],
            'Policy' => [
                'policyType' => $row->policy_type ?? null,
                'version'    => $row->version ?? null,
                'status'     => $row->status ?? null,
            ],
            'Role' => [
                'category' => $row->category ?? null,
                'status'   => $row->status ?? null,
            ],
            'ImportJob' => [
                'importType' => $row->import_type ?? null,
                'entityType' => $row->entity_type ?? null,
                'status'     => $row->status ?? null,
            ],
            default => throw new InvalidArgumentException("IntelligenceFamilyRows given non-intelligence-family label \"{$label}\"."),
        };
    }

    /**
     * Relationships derivable directly from this row, plus — for
     * Recommendation only — the same dependencies -> evidence -> signal (->
     * case_signals -> case) walk GraphProjection::recommendationsLinkedTo()
     * already reads for the opposite direction. Everything else here is a
     * straight column read.
     *
     * @return array<int, array{type: string, fromLabel: string, fromId: string, toLabel: string, toId: string}>
     */
    public static function relationships(string $tenantId, string $label, object $row): array
    {
        return match ($label) {
            'Evidence' => empty($row->signal_id) ? [] : [
                self::edge('supported_by', 'Signal', (string) $row->signal_id, 'Evidence', (string) $row->id),
            ],
            'Case' => empty($row->signal_id) ? [] : [
                self::edge('opened_case', 'Signal', (string) $row->signal_id, 'Case', (string) $row->id),
            ],
            'Hypothesis' => empty($row->case_id) ? [] : [
                self::edge('has_hypothesis', 'Case', (string) $row->case_id, 'Hypothesis', (string) $row->id),
            ],
            'Decision' => self::decisionEdges($tenantId, $row),
            'Recommendation' => self::recommendationLedTo($tenantId, $row),
            'Capability' => self::capabilityHasCapability($tenantId, $row),
            'EsoExecution' => self::esoExecutionEdges($tenantId, $row),
            'Outcome' => empty($row->decision_id) ? [] : [
                self::edge('resulted_in', 'Decision', (string) $row->decision_id, 'Outcome', (string) $row->id),
            ],
            'Learning' => empty($row->outcome_id) ? [] : [
                self::edge('learned_from', 'Outcome', (string) $row->outcome_id, 'Learning', (string) $row->id),
            ],
            'Risk' => self::riskEdges($row),
            'CapabilityTask' => empty($row->capability_id) ? [] : [
                self::edge('breaks_down_into', 'Capability', (string) $row->capability_id, 'CapabilityTask', (string) $row->id),
            ],
            'CapabilityProficiency' => self::capabilityProficiencyEdges($tenantId, $row),
            'KnowledgeAsset' => self::knowledgeAssetEdges($row),
            'Policy' => empty($row->previous_version_id) ? [] : [
                self::edge('supersedes', 'Policy', (string) $row->id, 'Policy', (string) $row->previous_version_id),
            ],
            'Role' => self::roleAssignedEdges($tenantId, $row),
            default => [],
        };
    }

    /**
     * assigned_role (Person -> Role), one per current hpbrain_person_roles
     * row for this role — the join table has no label of its own, so (same
     * pattern as capabilityHasCapability()) it is derived here from the Role
     * side, current assignments only (no end_date, or end_date in the
     * future — same discipline GraphVocabulary's reports_to entry already
     * documents for a lapsed-vs-current assignment).
     *
     * @return array<int, array{type: string, fromLabel: string, fromId: string, toLabel: string, toId: string}>
     */
    private static function roleAssignedEdges(string $tenantId, object $row): array
    {
        return DB::table('hpbrain_person_roles')
            ->where('tenant_id', $tenantId)
            ->where('role_id', $row->id)
            ->where(function ($w): void {
                $w->whereNull('end_date')->orWhere('end_date', '>', now()->format('Y-m-d H:i:s'));
            })
            ->pluck('person_id')
            ->map(fn ($personId): array => self::edge('assigned_role', 'Person', (string) $personId, 'Role', (string) $row->id))
            ->all();
    }

    /**
     * authored_by (-> Person, always attempted — created_by is never null),
     * filed_under (-> Department) and documents (-> Capability, one edge per
     * id in the JSON array) — the same edges KnowledgeLibraryController::
     * store() enqueues live for created_by, re-derived here from a cold row,
     * plus the two columns store() never actually sets (see
     * GraphVocabulary's caveat) for any row populated out of band.
     *
     * @return array<int, array{type: string, fromLabel: string, fromId: string, toLabel: string, toId: string}>
     */
    private static function knowledgeAssetEdges(object $row): array
    {
        $edges = [];

        if (! empty($row->created_by)) {
            $edges[] = self::edge('authored_by', 'KnowledgeAsset', (string) $row->id, 'Person', (string) $row->created_by);
        }

        if (! empty($row->department_id)) {
            $edges[] = self::edge('filed_under', 'KnowledgeAsset', (string) $row->id, 'Department', (string) $row->department_id);
        }

        $capabilityIds = json_decode((string) ($row->related_capability_ids ?? '[]'), true);
        $capabilityIds = is_array($capabilityIds) ? array_map('strval', $capabilityIds) : [];

        foreach ($capabilityIds as $capabilityId) {
            $edges[] = self::edge('documents', 'KnowledgeAsset', (string) $row->id, 'Capability', $capabilityId);
        }

        return $edges;
    }

    /**
     * demonstrates (CapabilityProficiency -> Capability, via the row's
     * assignment) and assessed_with (Evidence -> CapabilityProficiency, when
     * evidence_ref is set) — the same two edges KasbaController::
     * recordProficiency() enqueues live, re-derived here from a cold row.
     *
     * @return array<int, array{type: string, fromLabel: string, fromId: string, toLabel: string, toId: string}>
     */
    private static function capabilityProficiencyEdges(string $tenantId, object $row): array
    {
        $edges = [];

        $capabilityId = empty($row->assignment_id) ? null : DB::table('hpbrain_capability_assignments')
            ->where('tenant_id', $tenantId)
            ->where('id', $row->assignment_id)
            ->value('capability_id');

        if ($capabilityId !== null) {
            $edges[] = self::edge('demonstrates', 'CapabilityProficiency', (string) $row->id, 'Capability', (string) $capabilityId);
        }

        // `evidence_ref` is not always a real hpbrain_evidence.id — confirmed live,
        // 2026-12-23: all 460 rows that had one set it to a baseline/review-cycle label
        // ("BASELINE-JUL2025-T1", "REVIEW-MAR2026-YEND"), not an evidence record, because a
        // periodic/baseline proficiency assessment is never tied to one specific piece of
        // evidence. Enqueueing an edge to a node that will never exist left these stuck
        // PENDING forever with 'endpoint not found' (see GraphDrain::requeue()) — only build
        // the edge when the reference genuinely resolves to a real Evidence row.
        if (! empty($row->evidence_ref) && DB::table('hpbrain_evidence')->where('id', $row->evidence_ref)->exists()) {
            $edges[] = self::edge('assessed_with', 'Evidence', (string) $row->evidence_ref, 'CapabilityProficiency', (string) $row->id);
        }

        return $edges;
    }

    /**
     * against_decision / against_recommendation — set only by offline
     * seed/derive tooling (RiskController::insertRow(), the live write path,
     * never populates either column); most registered risks carry neither.
     *
     * @return array<int, array{type: string, fromLabel: string, fromId: string, toLabel: string, toId: string}>
     */
    private static function riskEdges(object $row): array
    {
        $edges = [];

        if (! empty($row->decision_id)) {
            $edges[] = self::edge('against_decision', 'Risk', (string) $row->id, 'Decision', (string) $row->decision_id);
        }

        if (! empty($row->recommendation_id)) {
            $edges[] = self::edge('against_recommendation', 'Risk', (string) $row->id, 'Recommendation', (string) $row->recommendation_id);
        }

        return $edges;
    }

    /**
     * ran_via (EsoDefinition -> EsoExecution), decided_execution (Decision ->
     * EsoExecution), and cited_in_execution (Evidence -> EsoExecution, one per
     * row of the real hpbrain_eso_execution_evidence join table) — the same
     * three edges EsoExecutionRepository::insert() / EsoExecutionController::
     * linkExecutionEvidence() enqueue live, re-derived here from a cold row.
     *
     * @return array<int, array{type: string, fromLabel: string, fromId: string, toLabel: string, toId: string}>
     */
    private static function esoExecutionEdges(string $tenantId, object $row): array
    {
        $edges = [];

        if (! empty($row->eso_id)) {
            $edges[] = self::edge('ran_via', 'EsoDefinition', (string) $row->eso_id, 'EsoExecution', (string) $row->id);
        }

        if (! empty($row->decision_id)) {
            $edges[] = self::edge('decided_execution', 'Decision', (string) $row->decision_id, 'EsoExecution', (string) $row->id);
        }

        if (Schema::hasTable('hpbrain_eso_execution_evidence')) {
            $evidenceIds = DB::table('hpbrain_eso_execution_evidence')
                ->where('tenant_id', $tenantId)
                ->where('execution_id', $row->id)
                ->pluck('evidence_id')
                ->map('strval')
                ->all();

            foreach ($evidenceIds as $evidenceId) {
                $edges[] = self::edge('cited_in_execution', 'Evidence', $evidenceId, 'EsoExecution', (string) $row->id);
            }
        }

        return $edges;
    }

    /**
     * decided_by (-> Recommendation) plus changed_by (-> Person, latest
     * hpbrain_audit_logs row for this Decision — the same edge
     * DecisionController::writeAudit() enqueues live).
     *
     * @return array<int, array{type: string, fromLabel: string, fromId: string, toLabel: string, toId: string}>
     */
    private static function decisionEdges(string $tenantId, object $row): array
    {
        $edges = [];

        if (! empty($row->recommendation_id)) {
            $edges[] = self::edge('decided_by', 'Recommendation', (string) $row->recommendation_id, 'Decision', (string) $row->id);
        }

        $actorId = DB::table('hpbrain_audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('entity_type', 'Decision')
            ->where('entity_id', $row->id)
            ->orderByDesc('created_at')
            ->value('actor_id');

        if ($actorId !== null) {
            $edges[] = self::edge('changed_by', 'Decision', (string) $row->id, 'Person', (string) $actorId);
        }

        return $edges;
    }

    /**
     * 'has_capability' edges for this capability — same direction and same
     * "known GraphVocabulary label only" guard CapabilityController::assign()
     * applies live: hpbrain_capability_assignments.target_type=JobRole is
     * valid for the assignment itself but has no graph label, so it is
     * skipped here exactly as it is skipped there (the "honest answer for a
     * target this phase's graph does not model", not a bug to route around).
     *
     * @return array<int, array{type: string, fromLabel: string, fromId: string, toLabel: string, toId: string}>
     */
    private static function capabilityHasCapability(string $tenantId, object $row): array
    {
        return DB::table('hpbrain_capability_assignments')
            ->where('tenant_id', $tenantId)
            ->where('capability_id', $row->id)
            ->get(['target_type', 'target_id'])
            ->filter(fn ($assignment): bool => \App\Domain\Graph\GraphVocabulary::isKnownLabel((string) $assignment->target_type))
            ->map(fn ($assignment): array => self::edge(
                'has_capability', (string) $assignment->target_type, (string) $assignment->target_id, 'Capability', (string) $row->id,
            ))
            ->all();
    }

    /** @return array{type: string, fromLabel: string, fromId: string, toLabel: string, toId: string} */
    private static function edge(string $type, string $fromLabel, string $fromId, string $toLabel, string $toId): array
    {
        return ['type' => $type, 'fromLabel' => $fromLabel, 'fromId' => $fromId, 'toLabel' => $toLabel, 'toId' => $toId];
    }

    /** @return array<int, array{type: string, fromLabel: string, fromId: string, toLabel: string, toId: string}> */
    private static function recommendationLedTo(string $tenantId, object $row): array
    {
        $evidenceIds = json_decode((string) ($row->dependencies ?? '[]'), true);
        $evidenceIds = is_array($evidenceIds) ? array_map('strval', $evidenceIds) : [];

        if ($evidenceIds === []) {
            return [];
        }

        $signalIds = array_values(array_unique(DB::table('hpbrain_evidence')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $evidenceIds)
            ->pluck('signal_id')
            ->filter()
            ->map('strval')
            ->all()));

        $edges = array_map(
            fn (string $signalId): array => self::edge('led_to', 'Signal', $signalId, 'Recommendation', (string) $row->id),
            $signalIds,
        );

        if ($signalIds === []) {
            return $edges;
        }

        $caseIds = array_values(array_unique(DB::table('hpbrain_case_signals')
            ->where('tenant_id', $tenantId)
            ->whereIn('signal_id', $signalIds)
            ->pluck('case_id')
            ->filter()
            ->map('strval')
            ->all()));

        foreach ($caseIds as $caseId) {
            $edges[] = self::edge('led_to', 'Case', $caseId, 'Recommendation', (string) $row->id);
        }

        return $edges;
    }
}
