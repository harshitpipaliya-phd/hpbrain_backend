<?php

declare(strict_types=1);

namespace App\Domain\ContextGraph;

use App\Domain\Graph\GraphQueryPort;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1 KG/CG — EB's Context Graph: a four-layer view of what is known
 * about one Person or Organization, composed from data this installation
 * already holds rather than re-derived.
 *
 * WHY PERSON/ORGANIZATION/DEPARTMENT AND NOT "LEARNER". K-12's Context
 * Graph is learner-centric because K-12's loop happens TO a student. EB's
 * loop happens about an organization's people, its departments and the
 * organization itself — Signal/Case/Hypothesis/Recommendation/Decision name
 * a Person, a Department or an Organization as who they concern
 * (hpbrain_signals.related_entity_type genuinely takes all three values in
 * this installation's own data, hpbrain_decisions.decided_by the first) —
 * so those are this product's three valid subjects.
 *
 * DEPARTMENT'S ACTIVITY LAYER IS DELIBERATELY NARROWER THAN PERSON'S. It is
 * signals filed directly against the department (related_entity_type =
 * 'Department'), the same direct read personActivity() already does for a
 * Person — NOT a roll-up of every decision made by someone who works there,
 * which would need a department-membership join this class does not already
 * have a verified, existing read for. A narrower, honest Context Graph beats
 * a broader one built on an inferred join.
 *
 * FOUR LAYERS, EACH FROM AN EXISTING READ:
 *   A — identity:      GraphQueryPort::detail() — node, facts, connections.
 *   B — activity:      this subject's own recent Signals/Decisions, the
 *                       same tenant-scoped columns PersonIntelligenceService
 *                       and WorkspaceController already read for "what has
 *                       happened involving this subject" — just returned as
 *                       rows here instead of counts, since Layer C needs ids
 *                       to walk from.
 *   C — relationships: GraphQueryPort::reasoningTrail() for every Layer-B
 *                       entity, merged into one {nodes, edges} payload.
 *   D — history:        hpbrain_outcomes rows for the Decisions Layer B
 *                       found — what actually happened afterward.
 *
 * NOTHING HERE IS GENERATED. Every layer is a direct read; there is no model
 * call and no synthesis in this class — that is GraphRagContextBuilder's
 * job, which consumes this output as grounding, not as a finished answer.
 */
final class ContextGraphService
{
    /** Matches WorkspaceController::RECENT — the same "short recent list" convention. */
    private const RECENT = 10;

    public const SUBJECT_TYPES = ['Person', 'Organization', 'Department'];

    public function __construct(private readonly GraphQueryPort $graph)
    {
    }

    /** @return array<string, mixed> */
    public function build(string $tenantId, string $subjectType, string $subjectId): array
    {
        $identity = $this->graph->detail($tenantId, $subjectType, $subjectId);
        $activity = match ($subjectType) {
            'Person'     => $this->personActivity($tenantId, $subjectId),
            'Department' => $this->departmentActivity($tenantId, $subjectId),
            default      => $this->organizationActivity($tenantId),
        };

        return [
            'subjectType' => $subjectType,
            'subjectId'   => $subjectId,
            'layers'      => [
                'identity'      => $identity,
                'activity'      => $activity,
                'relationships' => $this->relationshipsFor($tenantId, $activity),
                'history'       => $this->historyFor($tenantId, $activity),
            ],
        ];
    }

    /**
     * Signals this person is the named subject of, and decisions they
     * personally decided — the same two columns PersonIntelligenceService's
     * loop() already reads for a person's counts
     * (related_entity_type/related_entity_id, decided_by), returned as rows.
     *
     * @return array<int, array{id: string, label: string, summary: string}>
     */
    private function personActivity(string $tenantId, string $personId): array
    {
        $signals = DB::table('hpbrain_signals')
            ->where('tenant_id', $tenantId)
            ->where('related_entity_type', 'Person')
            ->where('related_entity_id', $personId)
            ->orderByDesc('created_date')
            ->limit(self::RECENT)
            ->get();

        $decisions = DB::table('hpbrain_decisions')
            ->where('tenant_id', $tenantId)
            ->where('decided_by', $personId)
            ->orderByDesc('created_date')
            ->limit(self::RECENT)
            ->get();

        return [
            ...$this->rowsToActivity($signals, 'Signal', fn ($s) => sprintf('%s signal, %s', $s->classification, $s->status)),
            ...$this->rowsToActivity($decisions, 'Decision', fn ($d) => sprintf('Decision %s', $d->status)),
        ];
    }

    /**
     * Signals filed directly against this department — the same direct
     * related_entity_type/related_entity_id read personActivity() uses for a
     * Person, genuinely a real value in this installation's own data (see
     * this class's docblock for why no broader roll-up is attempted here).
     *
     * @return array<int, array{id: string, label: string, summary: string}>
     */
    private function departmentActivity(string $tenantId, string $departmentId): array
    {
        $signals = DB::table('hpbrain_signals')
            ->where('tenant_id', $tenantId)
            ->where('related_entity_type', 'Department')
            ->where('related_entity_id', $departmentId)
            ->orderByDesc('created_date')
            ->limit(self::RECENT)
            ->get();

        return $this->rowsToActivity($signals, 'Signal', fn ($s) => sprintf('%s signal, %s', $s->classification, $s->status));
    }

    /**
     * Organization-wide recent decisions — the same tenant-scoped, no-filter
     * query WorkspaceController::summary() already reads as recentDecisions.
     *
     * @return array<int, array{id: string, label: string, summary: string}>
     */
    private function organizationActivity(string $tenantId): array
    {
        $decisions = DB::table('hpbrain_decisions')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('created_date')
            ->limit(self::RECENT)
            ->get();

        return $this->rowsToActivity($decisions, 'Decision', fn ($d) => sprintf('Decision %s', $d->status));
    }

    /** @return array<int, array{id: string, label: string, summary: string}> */
    private function rowsToActivity(iterable $rows, string $label, callable $summarize): array
    {
        $out = [];

        foreach ($rows as $row) {
            $out[] = ['id' => (string) $row->id, 'label' => $label, 'summary' => $summarize($row)];
        }

        return $out;
    }

    /**
     * reasoningTrail() for every Layer-B entity, merged into one payload —
     * reasoningTrail() already de-duplicates nodes/edges within its own
     * call (GraphBuilder), so this only needs to merge ACROSS calls.
     *
     * @param  array<int, array{id: string, label: string, summary: string}>  $activity
     * @return array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, mixed>>}
     */
    private function relationshipsFor(string $tenantId, array $activity): array
    {
        $nodes = [];
        $edges = [];

        foreach ($activity as $item) {
            $trail = $this->graph->reasoningTrail($tenantId, $item['label'], $item['id']);

            foreach ($trail['nodes'] ?? [] as $node) {
                $nodes[$node['key']] = $node;
            }

            foreach ($trail['edges'] ?? [] as $edge) {
                $edges[$edge['id']] = $edge;
            }
        }

        return ['nodes' => array_values($nodes), 'edges' => array_values($edges)];
    }

    /**
     * What actually happened after the Decisions Layer B found — real
     * hpbrain_outcomes rows, joined by decision_id, never a generalisation
     * about what "usually" happens.
     *
     * PHASE 5 CONTEXT GRAPH — EXECUTION OUTCOMES, THE SAME WAY. An outcome
     * and an ESO execution are two different real things that can both
     * follow a decision (hpbrain_eso_executions.decision_id is a genuine FK,
     * same shape as hpbrain_outcomes.decision_id) — an outcome is what was
     * observed to result; an execution is the ESO run itself, which can fail
     * or roll back independently of whether an outcome was ever recorded.
     * Both are read, merged, and re-sorted by date, rather than picking one
     * and silently dropping the other.
     *
     * @param  array<int, array{id: string, label: string, summary: string}>  $activity
     * @return array<int, array{id: string, type: string, summary: string}>
     */
    private function historyFor(string $tenantId, array $activity): array
    {
        $decisionIds = array_values(array_unique(array_map(
            fn (array $item): string => $item['id'],
            array_filter($activity, fn (array $item): bool => $item['label'] === 'Decision'),
        )));

        if ($decisionIds === []) {
            return [];
        }

        $outcomes = DB::table('hpbrain_outcomes')
            ->where('tenant_id', $tenantId)
            ->whereIn('decision_id', $decisionIds)
            ->orderByDesc('created_date')
            ->limit(self::RECENT)
            ->get()
            ->map(fn ($outcome): array => [
                'id'      => (string) $outcome->id,
                'type'    => 'Outcome',
                'summary' => sprintf('Outcome: %s (confidence %s)', $outcome->result, $outcome->confidence),
                'at'      => (string) $outcome->created_date,
            ]);

        $executions = DB::table('hpbrain_eso_executions')
            ->where('tenant_id', $tenantId)
            ->whereIn('decision_id', $decisionIds)
            ->orderByDesc('created_date')
            ->limit(self::RECENT)
            ->get()
            ->map(fn ($execution): array => [
                'id'      => (string) $execution->id,
                'type'    => 'Execution',
                'summary' => $execution->status === 'failed' && $execution->error
                    ? sprintf('Execution failed: %s', mb_substr((string) $execution->error, 0, 200))
                    : sprintf('Execution %s', $execution->status),
                'at'      => (string) $execution->created_date,
            ]);

        return $outcomes->concat($executions)
            ->sortByDesc('at')
            ->take(self::RECENT)
            ->map(fn (array $item): array => ['id' => $item['id'], 'type' => $item['type'], 'summary' => $item['summary']])
            ->values()
            ->all();
    }
}
