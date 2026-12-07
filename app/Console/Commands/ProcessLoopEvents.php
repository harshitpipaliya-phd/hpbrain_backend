<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Events\LoopEvent;
use App\Domain\Learning\LearningService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Drains the transactional outbox. The other half of Module 4.
 *
 * Module 4 filled hpbrain_event_store and nothing emptied it: every event sat
 * at status='pending' forever, so the loop stopped at stage 10 and Invariant 8
 * ("the loop must always close") failed by omission. The dead-letter queue,
 * its retry counters and its UI have always assumed a consumer that had never
 * once run.
 *
 * DELIBERATELY A SCHEDULED COMMAND OVER A TABLE, not a queue driver. The events
 * are already durable and already transactional with their domain writes;
 * pushing them onto Redis would add a second store that can disagree with the
 * first, and the failure mode of "the queue lost it" is exactly what an outbox
 * exists to prevent.
 */
final class ProcessLoopEvents extends Command
{
    protected $signature = 'brain:process-events
        {--batch=100 : Events to claim in one pass}
        {--max-retries=3 : Attempts before an event is dead-lettered}
        {--stuck-minutes=15 : Reset events stuck in processing longer than this back to pending}
        {--once : Process one batch and exit (how the scheduler runs it)}
        {--tenant=* : Only process events for these tenant ids (repeatable; default all)}
        {--type=* : Only process these event types (repeatable; default all)}';

    protected $description = 'Process pending loop events from the transactional outbox.';

    private const CONSUMER = 'loop-consumer';

    public function handle(): int
    {
        $batch      = max(1, (int) $this->option('batch'));
        $maxRetries = max(1, (int) $this->option('max-retries'));

        /*
          SCOPING EXISTS BECAUSE THE QUEUE IS STRICTLY OLDEST-FIRST. Selection
          is ORDER BY created_at, and the backlog on this deployment reached
          26,197 events, so the one event with a live handler sat at position
          26,197 and could not be reached without processing everything ahead of
          it — an hour of round-trips against a shared database, almost all of
          it no-op status updates, to write one learning row.

          Both filters default to EMPTY, which means no filtering. The scheduled
          invocation (`brain:process-events --once`, routes/console.php) passes
          neither and is therefore completely unchanged: same query, same order,
          same behaviour. These narrow the SELECT and nothing else — the claim,
          the handlers, the retry and dead-letter paths never see them, so a
          scoped run cannot process an event differently from an unscoped one.
        */
        $tenants = array_values(array_filter((array) $this->option('tenant'), static fn ($t): bool => (string) $t !== ''));
        $types   = array_values(array_filter((array) $this->option('type'), static fn ($t): bool => (string) $t !== ''));

        // A MISTYPED TYPE MUST NOT LOOK LIKE AN EMPTY QUEUE. Without this,
        // `--type=OutcomeRecorded ` or a wrong case matches no rows and the
        // command reports "0 processed" — indistinguishable from "there was
        // nothing to do", which is the one answer an operator must not be
        // given wrongly about a backlog.
        $known = array_map(static fn (LoopEvent $e): string => $e->value, LoopEvent::cases());
        $unknown = array_values(array_diff($types, $known));

        if ($unknown !== []) {
            $this->error('Unknown event type(s): '.implode(', ', $unknown));
            $this->line('Known types: '.implode(', ', $known));

            return self::FAILURE;
        }

        if ($tenants !== [] || $types !== []) {
            $this->info(sprintf(
                'loop-consumer: scoped to tenant(s) [%s], type(s) [%s].',
                $tenants === [] ? 'all' : implode(', ', $tenants),
                $types === [] ? 'all' : implode(', ', $types),
            ));
        }

        $reaped = $this->reapStuck(max(1, (int) $this->option('stuck-minutes')), $tenants, $types);

        if ($reaped > 0) {
            $this->warn("loop-consumer: reset {$reaped} event(s) stuck in 'processing' back to pending.");
        }

        $processed = 0;
        $failed    = 0;

        // --once is the scheduled mode. Without it the command drains until a
        // pass finds nothing, which is what an operator wants after a backlog.
        do {
            $events = DB::table('hpbrain_event_store')
                ->where('status', 'pending')
                ->when($tenants !== [], fn ($q) => $q->whereIn('tenant_id', $tenants))
                ->when($types !== [], fn ($q) => $q->whereIn('type', $types))
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit($batch)
                ->get();

            foreach ($events as $event) {
                if (! $this->claim($event->id)) {
                    // Another worker took it between the SELECT and here.
                    continue;
                }

                // A poison event must never stop the batch. Every failure is
                // contained to the event that caused it, which is the whole
                // point of having a dead-letter queue.
                if ($this->process($event, $maxRetries)) {
                    $processed++;
                } else {
                    $failed++;
                }
            }
        } while (! $this->option('once') && $events->isNotEmpty());

        $this->info("loop-consumer: {$processed} processed, {$failed} failed.");

        return self::SUCCESS;
    }

    /**
     * Take exclusive ownership of one event.
     *
     * The claim IS the WHERE clause. `WHERE id = ? AND status = 'pending'`
     * makes the transition atomic at the row level: two workers issuing it
     * concurrently serialise on the row lock, and exactly one sees
     * status='pending' and gets an affected-row count of 1. The loser gets 0
     * and moves on. No advisory lock, no SELECT ... FOR UPDATE, no application
     * mutex — a read-then-write would have a window between them and this does
     * not.
     */
    private function claim(string $eventId): bool
    {
        return DB::table('hpbrain_event_store')
            ->where('id', $eventId)
            ->where('status', 'pending')
            ->update([
                'status'       => 'processing',
                'processed_at' => $this->now(),
            ]) === 1;
    }

    /**
     * Recover events whose worker died after claiming them. claim() stamps
     * processed_at, so a row still 'processing' past the timeout has no live
     * owner. Handlers are idempotent, so re-running one is safe.
     *
     * @param array<int, string> $tenants
     * @param array<int, string> $types
     */
    private function reapStuck(int $minutes, array $tenants, array $types): int
    {
        return DB::table('hpbrain_event_store')
            ->where('status', 'processing')
            ->where('processed_at', '<', now()->subMinutes($minutes)->format('Y-m-d H:i:s'))
            ->when($tenants !== [], fn ($q) => $q->whereIn('tenant_id', $tenants))
            ->when($types !== [], fn ($q) => $q->whereIn('type', $types))
            ->update([
                'status'         => 'pending',
                'failure_reason' => "reaped: stuck in processing over {$minutes} minute(s)",
            ]);
    }

    private function process(object $event, int $maxRetries): bool
    {
        try {
            $this->dispatch($event);

            DB::table('hpbrain_event_store')->where('id', $event->id)->update([
                'status'         => 'completed',
                'completed_at'   => $this->now(),
                'failure_reason' => null,
            ]);

            $this->advanceConsumerState($event->id);

            return true;
        } catch (Throwable $e) {
            $this->recordFailure($event, $e, $maxRetries);

            return false;
        }
    }

    /**
     * Route an event to its handler.
     *
     * NO HANDLER IS NOT A FAILURE. SessionStarted and SubjectSelected exist so
     * the audit trail can reconstruct a case; they correctly have no side
     * effect. Treating an unhandled type as an error would fill the DLQ with
     * perfectly healthy events and make a real poison message impossible to
     * spot among them.
     */
    private function dispatch(object $event): void
    {
        match ($event->type) {
            LoopEvent::OUTCOME_RECORDED->value => $this->handleOutcomeRecorded($event),
            LoopEvent::LEARNING_WRITTEN->value => $this->handleLearningWritten($event),
            default => null,
        };
    }

    /**
     * Stage (11): the outcome becomes a learning.
     *
     * Invariant 5 — write-back is mandatory. A loop that measures an outcome
     * and does not learn from it is a reporting tool; the learning row is what
     * makes the next signal be interpreted by a smarter organization.
     */
    private function handleOutcomeRecorded(object $event): void
    {
        $outcome = DB::table('hpbrain_outcomes')
            ->where('tenant_id', $event->tenant_id)
            ->where('id', $event->entity_id)
            ->first();

        if ($outcome === null) {
            // A genuine fault, not a no-op: the event says an outcome was
            // recorded and the row is not there. Throwing retries it and, if it
            // stays missing, dead-letters it for a human — silently skipping
            // would lose the learning and leave no trace that it was lost.
            throw new \RuntimeException(
                "OutcomeRecorded {$event->id} names outcome {$event->entity_id}, which does not exist in tenant {$event->tenant_id}."
            );
        }

        // Deterministic id derived from the outcome, so a replayed event
        // computes the same primary key rather than a fresh one. This is what
        // makes replay safe: the second attempt collides with itself instead of
        // writing a duplicate learning.
        $learningId = Uuid::uuid5(Uuid::NAMESPACE_URL, 'eb:learning:'.$outcome->id)->toString();

        $payload = $this->payloadOf($event);

        // Same policy as LearningService::isReusable (success AND the 0.50
        // confidence floor) — the two writers must not disagree.
        $reusable = (new LearningService())->isReusable(
            (string) $outcome->result,
            (float) $outcome->confidence,
        );

        // The learning row and its LearningWritten follow-on commit together.
        // Before, a crash between the two left a learning with no event, and
        // the replay's "already exists" early return then never emitted it, so
        // the Memory step was lost for good. Now a replay that finds the
        // learning still (idempotently) emits the follow-on.
        DB::transaction(function () use ($event, $outcome, $learningId, $payload, $reusable): void {
            $existing = DB::table('hpbrain_learnings')->where('id', $learningId)->first();

            if ($existing === null) {
                DB::table('hpbrain_learnings')->insert([
                    'id'           => $learningId,
                    'tenant_id'    => $event->tenant_id,
                    'outcome_id'   => $outcome->id,
                    'pattern'      => $this->patternFor($outcome),
                    'description'  => $outcome->feedback,
                    // NULL means the domain is unknown; such a learning grounds
                    // nothing (MemoryGrounding only matches a domain or '*').
                    'domain'       => $payload['domain'] ?? null,
                    'confidence'   => $outcome->confidence,
                    // ADR-005: only a confident success is offered back as a
                    // pattern to repeat; failures are written but not reused.
                    'reusable'     => $reusable ? 1 : 0,
                    'created_by'   => $event->actor_id,
                    'created_date' => $this->now(),
                ]);
            }
            // An existing learning is never rewritten on replay: it records
            // what was known at the time.

            $this->emitFollowOn(
                LoopEvent::LEARNING_WRITTEN,
                $event,
                'Learning',
                $learningId,
                [
                    'learningId' => $learningId,
                    'outcomeId'  => $outcome->id,
                    'domain'     => $existing->domain ?? ($payload['domain'] ?? null),
                    'reusable'   => $existing !== null ? (bool) $existing->reusable : $reusable,
                ],
            );
        });
    }

    /**
     * Stages (12–13): organizational memory absorbs the learning.
     *
     * MemoryUpdated is the event that closes the loop — the last link in the
     * chain that started with a signal.
     */
    private function handleLearningWritten(object $event): void
    {
        $payload = $this->payloadOf($event);

        $this->emitFollowOn(
            LoopEvent::MEMORY_UPDATED,
            $event,
            'Learning',
            $event->entity_id,
            [
                'learningId' => $event->entity_id,
                'outcomeId'  => $payload['outcomeId'] ?? null,
                'domain'     => $payload['domain'] ?? null,
            ],
        );
    }

    /**
     * A consumer-produced event.
     *
     * This duplicates EventPublisher's insert rather than calling it, on
     * purpose: publishInTransaction() opens its own transaction around a domain
     * write, and emit() is documented for events with no domain row. Neither
     * fits a consumer that is already inside a claimed-event lifecycle and must
     * carry a causation_id pointing at the event it is reacting to. The rules it
     * must obey are the same and are restated here so they cannot drift:
     *
     *   - `type` and `created_at`, never event_type / created_date
     *   - actor_id is NOT NULL; the consumer inherits the original actor rather
     *     than inventing a 'system' identity, so the audit trail still names
     *     the human the chain started from
     *   - idempotency_key is VARCHAR(36) UNIQUE, so the natural key is md5()'d
     *     to 32 characters — raw it would be truncated into collisions between
     *     unrelated events
     *   - a duplicate is SUCCESS: this event was already produced by an earlier
     *     pass over the same source event
     *
     * @param array<string, mixed> $payload
     */
    private function emitFollowOn(
        LoopEvent $event,
        object $source,
        string $entityType,
        string $entityId,
        array $payload,
    ): void {
        try {
            DB::table('hpbrain_event_store')->insert([
                'id'              => Uuid::uuid4()->toString(),
                'type'            => $event->value,
                'tenant_id'       => $source->tenant_id,
                'entity_type'     => $entityType,
                'entity_id'       => $entityId,
                'actor_id'        => $source->actor_id,
                'payload'         => json_encode($payload),
                'correlation_id'  => $source->correlation_id,
                'causation_id'    => $source->id,
                'idempotency_key' => md5("{$event->value}:{$source->tenant_id}:{$entityType}:{$entityId}"),
                'status'          => 'pending',
                'retry_count'     => 0,
                'created_at'      => $this->now(),
            ]);
        } catch (QueryException $e) {
            if (! $this->isDuplicateKey($e)) {
                throw $e;
            }
        }
    }

    /**
     * Below max-retries the event goes back to 'pending' and is NOT retried in
     * this pass. That delay is the point: a transient dependency failure needs
     * time to clear, and a tight retry loop turns one bad event into a denial
     * of service against the database it is already failing to reach.
     */
    private function recordFailure(object $event, Throwable $e, int $maxRetries): void
    {
        $attempts = (int) ($event->retry_count ?? 0) + 1;

        if ($attempts >= $maxRetries) {
            DB::table('hpbrain_dead_letter_queue')->insert([
                'id'            => Uuid::uuid4()->toString(),
                'event_id'      => $event->id,
                'consumer_name' => self::CONSUMER,
                'error_message' => $this->truncate($e->getMessage()),
                'error_stack'   => $this->truncate($e->getTraceAsString(), 5000),
                'retry_count'   => $attempts,
                'max_retries'   => $maxRetries,
                'created_at'    => $this->now(),
            ]);

            DB::table('hpbrain_event_store')->where('id', $event->id)->update([
                'status'         => 'failed',
                'retry_count'    => $attempts,
                'failure_reason' => $this->truncate($e->getMessage()),
                'last_retry_at'  => $this->now(),
            ]);

            $this->warn("dead-lettered {$event->type} {$event->id}: {$e->getMessage()}");

            return;
        }

        DB::table('hpbrain_event_store')->where('id', $event->id)->update([
            'status'         => 'pending',
            'retry_count'    => $attempts,
            'failure_reason' => $this->truncate($e->getMessage()),
            'last_retry_at'  => $this->now(),
        ]);
    }

    /**
     * hpbrain_consumer_state has a UNIQUE consumer_name, so this is an upsert
     * by name rather than by id. It records how far the consumer has read — the
     * question "is the loop draining?" is answered from here, not by counting
     * pending rows.
     */
    private function advanceConsumerState(string $eventId): void
    {
        $now = $this->now();

        $updated = DB::table('hpbrain_consumer_state')
            ->where('consumer_name', self::CONSUMER)
            ->update([
                'last_processed_event_id' => $eventId,
                'last_processed_at'       => $now,
                'status'                  => 'active',
                'updated_at'              => $now,
            ]);

        if ($updated === 0) {
            DB::table('hpbrain_consumer_state')->insert([
                'id'                      => Uuid::uuid4()->toString(),
                'consumer_name'           => self::CONSUMER,
                'last_processed_event_id' => $eventId,
                'last_processed_at'       => $now,
                'status'                  => 'active',
                'created_at'              => $now,
                'updated_at'              => $now,
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function payloadOf(object $event): array
    {
        $decoded = json_decode((string) ($event->payload ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The one-line statement of what happened, which is what a learning IS.
     * Kept mechanical rather than clever: an LLM-written summary here would be
     * unreproducible on replay and unattributable in the audit trail.
     */
    private function patternFor(object $outcome): string
    {
        return sprintf(
            'Decision %s produced a %s outcome.',
            (string) ($outcome->decision_id ?? 'unknown'),
            (string) $outcome->result
        );
    }

    private function truncate(string $value, int $length = 1000): string
    {
        return mb_substr($value, 0, $length);
    }

    private function now(): string
    {
        return now()->format('Y-m-d H:i:s');
    }

    /**
     * Production is MySQL; the suite is pinned to in-memory SQLite
     * (phpunit.xml). Both forms are matched, or the idempotency behaviour under
     * test would not be the behaviour that ships.
     */
    private function isDuplicateKey(QueryException $e): bool
    {
        $driverCode = $e->errorInfo[1] ?? null;

        if ($driverCode === 1062 || $driverCode === 19) {
            return true;
        }

        return str_contains($e->getMessage(), 'Duplicate entry')
            || str_contains($e->getMessage(), 'UNIQUE constraint failed');
    }
}
