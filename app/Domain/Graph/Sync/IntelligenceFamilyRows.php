<?php

declare(strict_types=1);

namespace App\Domain\Graph\Sync;

use Illuminate\Support\Facades\DB;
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
            default          => throw new InvalidArgumentException("IntelligenceFamilyRows given non-intelligence-family label \"{$label}\"."),
        };
    }

    /** @return array<int, string> every intelligence-family label, in sync dependency order (nodes with no intra-family dependency first) */
    public static function labels(): array
    {
        return ['Signal', 'Evidence', 'Case', 'Hypothesis', 'Recommendation', 'Decision', 'Capability'];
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
            'Decision' => empty($row->recommendation_id) ? [] : [
                self::edge('decided_by', 'Recommendation', (string) $row->recommendation_id, 'Decision', (string) $row->id),
            ],
            'Recommendation' => self::recommendationLedTo($tenantId, $row),
            'Capability' => self::capabilityHasCapability($tenantId, $row),
            default => [],
        };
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
