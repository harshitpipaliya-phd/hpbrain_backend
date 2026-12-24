<?php

declare(strict_types=1);

namespace App\Domain\Graph\Sync;

use App\Domain\Graph\GraphUnavailableException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The consumer half of hpbrain_kg_graph_outbox — graph:drain's engine, the
 * Neo4j analogue of ProcessLoopEvents for hpbrain_event_store.
 *
 * DOUBLE-GATED, AND SAFE TO SCHEDULE TODAY. Unless BOTH
 * config('graph.driver') === 'neo4j' AND config('graph.sync.writes_enabled')
 * are true, drain() returns immediately having touched nothing — no
 * Neo4jWriter is even constructed. This is why routes/console.php can
 * schedule `graph:drain --once` every minute starting now, before any real
 * Neo4j credentials exist: it is a documented no-op until both flags and
 * NEO4J_URI are set.
 *
 * NODES BEFORE RELATIONSHIPS, WITHIN ONE PASS. A relationship's MERGE
 * depends on both endpoints already existing as nodes (Neo4jWriter::
 * mergeRelationship() returns false otherwise, left for a later pass) — the
 * one correctness requirement unique to this consumer that
 * ProcessLoopEvents, which has no such dependency between event rows, never
 * had to solve.
 *
 * CLAIM IS THE WHERE CLAUSE, same invariant ProcessLoopEvents::claim() already
 * states for hpbrain_event_store: `WHERE id = ? AND status = 'PENDING'`
 * updated to 'SENDING' is atomic at the row level, so two overlapping drain
 * runs (should withoutOverlapping() ever fail to prevent one) serialize on
 * the row lock rather than double-sending the same fact.
 *
 * A GRAPH OUTAGE IS NOT A BAD ROW. GraphUnavailableException during a batch
 * means the environment, not the fact, is wrong — every row this pass
 * claimed is released back to PENDING with attempts unchanged, so an outage
 * costs a delay, never a wasted retry against a row that was never actually
 * attempted.
 *
 * A DROPPED CONNECTION MID-CLAIM IS NOT RECOVERABLE BY THIS CALL ALONE —
 * THAT IS WHY releaseStaleClaims() EXISTS. Observed in production logs
 * (storage/logs/drain_full.out, drain_full2.out): a transient MySQL network
 * blip during claim()'s own UPDATE, or a fault inside the Neo4j driver's
 * connection-cleanup destructor while unwinding from one, can escape this
 * class as a raw QueryException/Error rather than GraphUnavailableException
 * — and the broad catch below's own release() attempt needs the SAME
 * connection that may have just failed, so it is best-effort, not
 * guaranteed. releaseStaleClaims() is the actual guarantee: it runs at the
 * top of every enabled call, before anything new is claimed, and resets any
 * row still SENDING after STALE_CLAIM_SECONDS regardless of why the process
 * that claimed it never finished — including a crash this class had no
 * chance to catch at all. This replaces an ad hoc, uncommitted operational
 * script (storage/logs/drain_loop.sh) that did the same reset by hand,
 * every iteration, after this exact failure mode was hit twice.
 */
final class GraphDrain
{
    private const MAX_ATTEMPTS = 5;

    /**
     * A far higher ceiling than MAX_ATTEMPTS, used only by requeue() below — a row waiting on
     * its endpoint to drain within the SAME backlog (requeue()'s original, still-valid reason
     * for existing) resolves within a cycle or two and never gets close to this; a row whose
     * endpoint will NEVER be written (confirmed live, 2026-12-23: 823 rows referencing the
     * Organization/Department/Person/Student family, which has no write pipeline at all) was
     * previously invisible forever — PENDING→PENDING with attempts stuck at 0, last_error
     * permanently 'endpoint not found', never reaching FAILED where monitoring would notice.
     */
    private const MAX_MISSING_ENDPOINT_ATTEMPTS = 500;

    /** A claim older than this with no SENT/FAILED/PENDING resolution is presumed abandoned by a dead process, not a slow one. */
    private const STALE_CLAIM_SECONDS = 300;

    public function drain(int $limit = 750): array
    {
        if (! $this->enabled()) {
            Log::info('graph_drain_skipped', ['reason' => 'disabled']);

            return ['skipped' => 'disabled'];
        }

        $claimed = [];

        try {
            $this->releaseStaleClaims();

            $writer = new Neo4jWriter();
            $nodeResult = $this->drainKind('node', $limit, $writer, $claimed);
            $relResult = $this->drainKind('relationship', $limit, $writer, $claimed);

            return [
                'sent'     => $nodeResult['sent'] + $relResult['sent'],
                'failed'   => $nodeResult['failed'] + $relResult['failed'],
                'requeued' => $nodeResult['requeued'] + $relResult['requeued'],
            ];
        } catch (GraphUnavailableException $e) {
            $this->safelyRelease($claimed);

            Log::warning('graph_drain_unavailable', ['error' => $e->getMessage(), 'released' => count($claimed)]);

            return ['skipped' => 'graph_unavailable', 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            // Not a graph outage and not a bad row — a MySQL/network fault in
            // the claim or scan queries themselves (or anything else this
            // class did not anticipate). Never let this escape and crash the
            // whole `graph:drain` process: see this class's own docblock for
            // why release() here is best-effort and releaseStaleClaims() on a
            // later tick is the real backstop.
            $this->safelyRelease($claimed);

            Log::error('graph_drain_failed', ['error' => $e->getMessage(), 'released_attempted' => count($claimed)]);

            return ['skipped' => 'error', 'error' => $e->getMessage()];
        }
    }

    /**
     * Self-healing backstop for a claim abandoned mid-drain. Runs first on
     * every enabled call, before this pass claims anything new, so a row
     * stuck SENDING by a process that died (killed, fatal error, lost DB
     * connection) is picked back up within one scheduled tick of whatever
     * broke — with no operator intervention and no separate script.
     */
    private function releaseStaleClaims(): void
    {
        DB::table('hpbrain_kg_graph_outbox')
            ->where('status', 'SENDING')
            ->where('updated_date', '<', $this->secondsAgo(self::STALE_CLAIM_SECONDS))
            ->update(['status' => 'PENDING', 'updated_date' => $this->now()]);
    }

    /**
     * release(), but swallows its own failure instead of letting a second
     * exception replace the one already being handled. The connection
     * release() needs may be the very one that just broke; if so,
     * releaseStaleClaims() on a later call is what actually recovers these
     * rows, not this attempt.
     *
     * @param  array<int, string>  $claimed
     */
    private function safelyRelease(array $claimed): void
    {
        try {
            $this->release($claimed);
        } catch (Throwable $e) {
            Log::error('graph_drain_release_failed', ['error' => $e->getMessage(), 'ids' => $claimed]);
        }
    }

    private function enabled(): bool
    {
        return (string) config('graph.driver', 'mysql') === 'neo4j'
            && (bool) config('graph.sync.writes_enabled', false);
    }

    /**
     * @param  array<int, string>  $claimed  rows claimed so far this call,
     *         appended to as this method claims more — shared across both
     *         drainKind() calls so a mid-pass outage releases everything,
     *         not just the kind being drained when it happened.
     * @return array{sent: int, failed: int, requeued: int}
     */
    private function drainKind(string $kind, int $limit, Neo4jWriter $writer, array &$claimed): array
    {
        $sent = 0;
        $failed = 0;
        $requeued = 0;

        $rows = DB::table('hpbrain_kg_graph_outbox')
            ->where('kind', $kind)
            ->where('status', 'PENDING')
            ->orderBy('created_date')
            ->limit($limit)
            ->get();

        foreach ($rows as $row) {
            if (! $this->claim($row->id)) {
                // Another drain run took it between the SELECT and here.
                continue;
            }

            $claimed[] = $row->id;

            $properties = json_decode((string) $row->properties, true) ?? [];

            try {
                $ok = $kind === 'node'
                    ? $writer->mergeNode($row->tenant_id, (string) $row->label, (string) $row->entity_id, $properties)
                    : $writer->mergeRelationship(
                        $row->tenant_id,
                        (string) $row->rel_type,
                        (string) $row->from_label,
                        (string) $row->from_id,
                        (string) $row->to_label,
                        (string) $row->to_id,
                        $properties,
                    );
            } catch (GraphUnavailableException $e) {
                throw $e;
            } catch (Throwable $e) {
                $this->failOrRequeue($row, $e->getMessage());
                $failed++;

                continue;
            }

            if ($ok) {
                DB::table('hpbrain_kg_graph_outbox')->where('id', $row->id)->update([
                    'status'       => 'SENT',
                    'updated_date' => $this->now(),
                ]);
                $sent++;
            } else {
                // Relationship endpoint not synced yet — not a failure, a
                // later pass (this one or the next scheduled tick) will
                // find it once the node side has been drained. Does NOT
                // share failOrRequeue()/attempts with genuine errors: with a
                // backlog larger than one batch, a relationship can otherwise
                // exhaust MAX_ATTEMPTS purely from batch ordering — before
                // its own endpoint ever gets a chance to drain — and a
                // perfectly valid fact goes permanently FAILED for a reason
                // that was never actually wrong.
                $this->requeue($row);
                $requeued++;
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'requeued' => $requeued];
    }

    private function claim(string $id): bool
    {
        return DB::table('hpbrain_kg_graph_outbox')
            ->where('id', $id)
            ->where('status', 'PENDING')
            ->update(['status' => 'SENDING', 'updated_date' => $this->now()]) === 1;
    }

    private function failOrRequeue(object $row, string $reason): void
    {
        $attempts = (int) $row->attempts + 1;

        DB::table('hpbrain_kg_graph_outbox')->where('id', $row->id)->update([
            'status'       => $attempts >= self::MAX_ATTEMPTS ? 'FAILED' : 'PENDING',
            'attempts'     => $attempts,
            'last_error'   => mb_substr($reason, 0, 1000),
            'updated_date' => $this->now(),
        ]);
    }

    /** Missing-endpoint requeue — counts toward MAX_MISSING_ENDPOINT_ATTEMPTS, not MAX_ATTEMPTS. */
    private function requeue(object $row): void
    {
        $attempts = (int) $row->attempts + 1;

        DB::table('hpbrain_kg_graph_outbox')->where('id', $row->id)->update([
            'status'       => $attempts >= self::MAX_MISSING_ENDPOINT_ATTEMPTS ? 'FAILED' : 'PENDING',
            'attempts'     => $attempts,
            'last_error'   => 'endpoint not found',
            'updated_date' => $this->now(),
        ]);
    }

    /** @param array<int, string> $ids */
    private function release(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        DB::table('hpbrain_kg_graph_outbox')
            ->whereIn('id', $ids)
            ->where('status', 'SENDING')
            ->update(['status' => 'PENDING', 'updated_date' => $this->now()]);
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    private function secondsAgo(int $seconds): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify("-{$seconds} seconds")
            ->format('Y-m-d H:i:s');
    }
}
