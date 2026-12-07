<?php

declare(strict_types=1);

namespace App\Domain\Signals;

use App\Domain\Events\EventPublisher;
use App\Domain\Events\LoopEvent;
use App\Domain\Graph\Sync\GraphOutbox;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Writes signals for rules that RuleEvaluator cannot express as a row.
 *
 * WHY THIS EXISTS RATHER THAN SEVEN MORE hpbrain_signal_rules ROWS.
 * RuleEvaluator answers one shape of question: "which rows of an entity match
 * this predicate, and are there more than N of them". That covers every ERP
 * rule it replaced. The operational rules ask a different shape:
 *
 *   - what SHARE of closed complaints have no root cause (a ratio, not a count);
 *   - which zone carries a disproportionate share against an even split
 *     (a GROUP BY compared to a value derived from the grouping itself);
 *   - which subscribers appear four or more times in one month (GROUP BY
 *     ... HAVING, where the affected unit is the group, not the row);
 *   - what fraction of offered help-desk calls were dropped (a ratio between
 *     two columns of the same row).
 *
 * None of those is a predicate over rows, and a `severity` that depends on the
 * ratio cannot be a static column. Expressing them as rows would mean teaching
 * the rule table aggregates, grouping and derived thresholds — a redesign of a
 * core engine, not a port. So the rules stay as code and only their WRITE path
 * is unified here.
 *
 * WHAT IS UNIFIED. Everything that matters downstream:
 *   - the signal carries a real `rule_key`, so scheduled re-detection REFRESHES
 *     an open signal instead of stacking a duplicate every run;
 *   - the signal row is written BEFORE its evidence, so hpbrain_evidence's
 *     foreign key to hpbrain_signals is satisfied on MySQL and MariaDB;
 *   - the same OBSERVATION_MADE event is published in the same transaction.
 *
 * That last pair is why recordEvidence() buffers. The rules call it before
 * raise(), as the deleted SignalGenerator allowed; here the content is held and
 * inserted after the signal exists, so the call sites did not have to change
 * and the ordering bug cannot come back.
 */
final class OperationalSignalWriter
{
    private const ACTOR = 'system';

    /** @var array<string, array<string, mixed>> */
    private array $pending = [];

    public function __construct(
        private readonly EventPublisher $events,
        private readonly SignalSubject $subject,
        private readonly GraphOutbox $outbox,
    ) {
    }

    /**
     * Who these signals are about.
     *
     * NO universal entity and NO affected-id list is passed, and that is a
     * statement about the rules rather than an omission. Every rule in
     * OperationalSignalRules is an aggregate — a SHARE of closed complaints, a
     * zone's proportion of the total, a ratio between two columns of a
     * help-desk row. The affected unit is the group, not a row, and the subject
     * of "68% of closed tickets record no root cause" is the operation itself.
     * So SignalSubject answers with the organization and leaves
     * related_entity_* null, which is the true shape of these findings.
     *
     * @return array{org_id: string|null, related_entity_type: string|null, related_entity_id: string|null}
     */
    private function subjectFor(string $tenantId): array
    {
        return $this->subject->columnsFor($tenantId);
    }

    /**
     * Hold evidence content and reserve its id.
     *
     * Nothing is written until raise() has created the signal to attach it to.
     *
     * @param  array<string, mixed>  $content
     */
    public function recordEvidence(string $tenantId, array $content): string
    {
        $evidenceId = Uuid::uuid4()->toString();
        $this->pending[$evidenceId] = $content;

        return $evidenceId;
    }

    /**
     * Raise a signal, or refresh the open one this rule already raised.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $evidenceIds
     * @return array{created: bool, refreshed?: bool, signalId?: string, reason?: string}
     */
    public function raise(string $tenantId, array $data, array $evidenceIds = []): array
    {
        $ruleKey = (string) ($data['metadata']['rule'] ?? '');

        // Same rule, same tenant, still open: this is the ongoing problem, not a
        // new observation. Matching RuleEvaluator, resolved and dismissed
        // signals are NOT matched — a problem that came back is real news.
        $open = $ruleKey !== '' ? $this->openSignalFor($tenantId, $ruleKey) : null;

        $subject = $this->subjectFor($tenantId);

        if ($open !== null) {
            $this->refreshSignal($tenantId, $open, $data['metadata'], $subject);
            $this->discard($evidenceIds);

            return ['created' => false, 'refreshed' => true, 'signalId' => (string) $open->id];
        }

        $signalId = Uuid::uuid4()->toString();
        $rows = $this->take($evidenceIds);

        $this->events->publishInTransaction(
            LoopEvent::OBSERVATION_MADE,
            $tenantId,
            'Signal',
            self::ACTOR,
            [
                'signalId'       => $signalId,
                'source'         => $data['source'],
                'classification' => $data['classification'],
                'priority'       => $data['priority'],
                'severity'       => $data['severity'],
                'evidenceIds'    => array_keys($rows),
            ],
            function () use ($signalId, $tenantId, $data, $ruleKey, $rows, $subject) {
                DB::table('hpbrain_signals')->insert($subject + [
                    'id'             => $signalId,
                    'tenant_id'      => $tenantId,
                    'source'         => $data['source'],
                    'classification' => $data['classification'],
                    'rule_key'       => $ruleKey !== '' ? $ruleKey : null,
                    'priority'       => $data['priority'],
                    'severity'       => $data['severity'],
                    'confidence'     => $data['confidence'],
                    'metadata'       => json_encode($data['metadata']),
                    'status'         => 'new',
                    'created_by'     => self::ACTOR,
                    'created_date'   => now()->format('Y-m-d H:i:s'),
                ]);

                // Phase 1 KG/CG: this writer inserts hpbrain_signals directly
                // rather than through SignalRepository (it is the dominant,
                // rule-derived write path for Signal + Evidence — see class
                // docblock), so the graph fact is enqueued here instead.
                $this->outbox->node($tenantId, 'Signal', $signalId, [
                    'source'         => $data['source'],
                    'classification' => $data['classification'],
                    'priority'       => $data['priority'],
                    'severity'       => $data['severity'],
                    'status'         => 'new',
                ]);

                foreach ($rows as $evidenceId => $content) {
                    $this->insertEvidence($tenantId, $signalId, (string) $evidenceId, $content);
                }

                return ['entityId' => $signalId, 'result' => true];
            },
            correlationId: $signalId,
        );

        return ['created' => true, 'signalId' => $signalId];
    }

    /**
     * The unresolved signal this rule already raised, if there is one.
     *
     * Reads the real rule_key column rather than a JSON path, because
     * JSON_UNQUOTE exists on MySQL and MariaDB and not on the SQLite the suite
     * runs against.
     */
    private function openSignalFor(string $tenantId, string $ruleKey): ?object
    {
        return DB::table('hpbrain_signals')
            ->where('tenant_id', $tenantId)
            ->whereNotIn('status', ['resolved', 'dismissed'])
            ->where('rule_key', $ruleKey)
            ->orderByDesc('created_date')
            ->first();
    }

    /**
     * Bring an open signal's figures up to date without raising another.
     *
     * created_date is left alone: how long a problem has been open is the most
     * useful fact about it.
     *
     * The subject is rewritten on every refresh, which is also what backfills
     * the signals raised before it was recorded at all.
     *
     * @param  array<string, mixed>  $metadata
     * @param  array{org_id: string|null, related_entity_type: string|null, related_entity_id: string|null}  $subject
     */
    private function refreshSignal(string $tenantId, object $signal, array $metadata, array $subject): void
    {
        $previous = json_decode((string) $signal->metadata, true);
        $previous = is_array($previous) ? $previous : [];

        DB::table('hpbrain_signals')
            ->where('tenant_id', $tenantId)
            ->where('id', $signal->id)
            ->update($subject + [
                'metadata'     => json_encode(array_merge($previous, $metadata, [
                    'firstCount' => $previous['firstCount'] ?? ($previous['affectedCount'] ?? null),
                    'lastSeenAt' => now()->format('Y-m-d H:i:s'),
                ])),
                'updated_date' => now()->format('Y-m-d H:i:s'),
            ]);
    }

    /** @param array<string, mixed> $content */
    private function insertEvidence(
        string $tenantId,
        string $signalId,
        string $evidenceId,
        array $content,
    ): void {
        $contentJson = json_encode($content);
        $provenanceJson = json_encode([
            'source'     => $content['source'] ?? 'import',
            'ts'         => now()->format('Y-m-d\TH:i:s\Z'),
            'confidence' => 1.0,
        ]);

        DB::table('hpbrain_evidence')->insert([
            'id'            => $evidenceId,
            'tenant_id'     => $tenantId,
            'signal_id'     => $signalId,
            'source'        => $content['source'] ?? 'import',
            'evidence_type' => 'observation',
            'content'       => $contentJson,
            'provenance'    => $provenanceJson,
            'confidence'    => 1.0,
            'hash'          => hash('sha256', $contentJson.'|'.$provenanceJson),
            'status'        => 'active',
            'created_by'    => self::ACTOR,
            'created_date'  => now()->format('Y-m-d H:i:s'),
        ]);

        // Phase 1 KG/CG: same reason as the signal insert above — this
        // writer bypasses EvidenceRepository.
        $this->outbox->node($tenantId, 'Evidence', $evidenceId, [
            'source'        => $content['source'] ?? 'import',
            'evidence_type' => 'observation',
            'status'        => 'active',
        ]);
        $this->outbox->relationship($tenantId, 'supported_by', 'Signal', $signalId, 'Evidence', $evidenceId);
    }

    /**
     * Claim the buffered content for these ids.
     *
     * @param  array<int, string>  $evidenceIds
     * @return array<string, array<string, mixed>>
     */
    private function take(array $evidenceIds): array
    {
        $rows = [];

        foreach ($evidenceIds as $id) {
            if (isset($this->pending[$id])) {
                $rows[$id] = $this->pending[$id];
                unset($this->pending[$id]);
            }
        }

        return $rows;
    }

    /**
     * Drop buffered content for a signal that was refreshed rather than raised.
     *
     * Without this the buffer would grow for the lifetime of the process, and
     * a later rule could flush another rule's abandoned evidence.
     *
     * @param  array<int, string>  $evidenceIds
     */
    private function discard(array $evidenceIds): void
    {
        foreach ($evidenceIds as $id) {
            unset($this->pending[$id]);
        }
    }
}
