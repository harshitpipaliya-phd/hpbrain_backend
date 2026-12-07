# Event Processing Operations

## Current State

Events are written to `hpbrain_event_store` by producers. The event store, dead-letter queue, and consumer state tables exist. Consumers exist (`events:process`, `brain:process-events`) but must be scheduled or run by the operator; verify they are running before relying on the loop.

## Required Architecture

```
Event created
→ pending queue
→ consumer claims event (SELECT ... FOR UPDATE SKIP LOCKED)
→ process once (idempotent)
→ mark completed
→ retry transient failure (exponential backoff)
→ dead-letter repeated failure
→ operator can inspect and replay
```

## Tables

| Table | Purpose |
|---|---|
| `hpbrain_event_store` | Outbox / append-only log |
| `hpbrain_dead_letter_queue` | Messages that exhausted retries |
| `hpbrain_consumer_state` | Per-consumer position and health |

## Consumer Requirements

- **Idempotency**: Handlers keyed by `idempotency_key`. Duplicate delivery does not duplicate business actions.
- **Locking**: `SELECT ... FOR UPDATE SKIP LOCKED` to prevent multiple workers from claiming the same event.
- **Retry limit**: Maximum 3 retries before dead-letter.
- **Backoff**: Exponential backoff between retries.
- **Dead-letter queue**: Failed events moved to `hpbrain_dead_letter_queue`.
- **Replay**: Operator can replay a dead-lettered event, which creates a new event with a fresh `idempotency_key`.
- **Tenant-aware**: Each event carries `tenant_id`. Consumers must not process events outside their tenant scope.

## Implementation Plan

1. Create `ProcessOutboxEvent` queued job.
2. Create scheduled dispatcher that claims pending events.
3. Implement retry with backoff in the job.
4. Implement dead-lettering after max retries.
5. Implement replay command that creates a new event referencing the original.
6. Update `hpbrain_consumer_state` on each dispatch cycle.
7. Add metrics: events processed, failed, dead-lettered, replayed.

## Operational Commands

Verified against `php artisan list`. Only these exist:

```bash
# Process pending events from the outbox (batch default 50)
php artisan events:process --batch=50

# Loop-event processor: claims, retries (--max-retries, default 3),
# dead-letters, resets stuck events (--stuck-minutes); filter with --tenant / --type
php artisan brain:process-events --once

# SQL -> Neo4j graph outbox
php artisan graph:drain
php artisan graph:reconcile [--fix]
php artisan graph:backfill-outbox
```

The commands `events:retry`, `events:replay`, `events:dlq` and `events:dlq:clear`
that earlier versions of this document listed **do not exist**. Replay and
dead-letter inspection are not yet available as commands; inspect
`hpbrain_dead_letter_queue` directly (it has no `tenant_id`; join through
`event_id` to `hpbrain_event_store`).

## Monitoring

- Alert when `hpbrain_event_store` has more than 1000 pending events older than 5 minutes.
- Alert when dead-letter queue is non-empty.
- Dashboard: events processed per minute, failure rate, dead-letter count.

## Known Gap

Operator-facing replay and dead-letter commands are not implemented (see above), and the Implementation Plan list is a design sketch, not a description of what exists.
