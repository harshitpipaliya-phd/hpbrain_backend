<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

/**
 * Scheduled work.
 *
 * REQUIRES A HOST CRON ENTRY. Laravel's scheduler is not a daemon — it runs
 * when something invokes it. Without the line below on the server, this file is
 * inert and the outbox never drains, which is indistinguishable from the bug
 * Module 5 fixed:
 *
 *     * * * * * cd /path/to/hp-enterprise-brain && php artisan schedule:run >> /dev/null 2>&1
 *
 * On Windows, the equivalent is a Task Scheduler entry running the same command
 * every minute.
 *
 * EVERY `->runInBackground()` BELOW IS GUARDED WITH `->tap(fn ($e) => windows_os() || $e->runInBackground())`
 * INSTEAD OF A BARE CALL. Illuminate\Console\Scheduling\CommandBuilder's Windows branch wraps a background
 * event as `start /b cmd /v:on /c "(... & schedule:finish ...)"`, and on this host the started process
 * inherits the scheduler's own output pipe handle, so schedule:run's wait on that pipe never returns.
 * Confirmed live on 2026-12-23: graph:drain sat as "Running ... in background" for 10+ minutes and
 * blocked every later tick (schedule:run runs due entries in sequence within one process). Every entry
 * below already tolerates running inline — it has its own withoutOverlapping() — so background mode is
 * simply skipped on Windows; Linux keeps the real background run.
 */

// --once so the command processes one batch and exits, leaving the pacing to
// the scheduler. Without it a backlog would keep one invocation running for
// minutes and withoutOverlapping would suppress every tick behind it.
//
// withoutOverlapping guards against a slow batch and the next tick colliding;
// it is belt-and-braces rather than the real protection, which is the
// conditional claim in ProcessLoopEvents::claim().
//
// runInBackground so a slow consumer cannot delay other scheduled work.
Schedule::command('brain:process-events --once')
    ->everyMinute()
    ->withoutOverlapping()
    ->tap(fn ($e) => windows_os() || $e->runInBackground());

// Daily metric snapshot. Idempotent within a day, so a retried run overwrites
// rather than double-counting — see SnapshotWriter for why that cannot be left
// to the unique index when dimension_key is nullable.
//
// Early morning UTC: it reads yesterday's settled state rather than racing the
// working day it is meant to describe.
Schedule::command('brain:snapshot')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->tap(fn ($e) => windows_os() || $e->runInBackground());

// Detection. Until this existed the rules had one caller — an HTTP endpoint —
// so a signal was raised only when somebody happened to open a screen. A Brain
// that notices problems only while being watched has no history, and every
// trend derived from it is flat for want of data rather than for want of change.
//
// Hourly, not daily: detection is a handful of counting queries, and WHEN
// problems arrive is itself a finding. Ten minutes past the hour keeps it clear
// of the top-of-hour crowd.
Schedule::command('brain:detect')
    ->hourlyAt(10)
    ->withoutOverlapping()
    ->tap(fn ($e) => windows_os() || $e->runInBackground());

// The two DATABASE-ONLY steps between detection and reasoning. Until these were
// scheduled, signals piled up with no case and no stated cause unless a person
// remembered to run the commands, so the loop stalled silently after detection.
//
// Both are idempotent (a signal that already has a case / a case that already has
// a non-rejected hypothesis is skipped), tenant-scoped, bounded by --limit, and
// free of any model call: they only write 'new' cases and 'proposed' hypotheses
// for a human to review. Nothing here approves, executes or spends.
//
// :15 and :20 — after brain:detect at :10 whose signals they consume, in order
// (a hypothesis hangs off a case), and before intelligence:warm at :25 so the
// warm computes over settled input.
Schedule::command('brain:open-cases')
    ->hourlyAt(15)
    ->withoutOverlapping()
    ->tap(fn ($e) => windows_os() || $e->runInBackground());

Schedule::command('brain:propose-hypotheses')
    ->hourlyAt(20)
    ->withoutOverlapping()
    ->tap(fn ($e) => windows_os() || $e->runInBackground());

// DELIBERATELY NOT SCHEDULED, and pinned by tests/Feature/SchedulerDefinitionTest:
//   brain:reason-signals       buys a provider call per signal on EVERY run (a second
//                              run spends again on the same signals). Paid AI is an
//                              explicit operator or user act, never a timer.
//   brain:compute-eso-efficacy appends a new efficacy row on every run.
//   brain:dedupe-signals       destructive under --apply; a deliberate operator act.
//   events:process             legacy consumer that completes loop events unhandled.

// Intelligence warming. The engine caches against a data fingerprint, so this
// is a no-op for every organization whose records have not changed — but when
// they have, the recomputation is a multi-minute scan and somebody has to pay
// for it. Before this, that somebody was whichever reader opened a screen first
// after an import.
//
// Twenty-five past the hour: after brain:detect at :10, whose signals are part
// of what the fingerprint covers, so the warm computes over settled input
// rather than racing detection and being invalidated by it minutes later.
//
// withoutOverlapping because a warm of a large tenant can outlast the hour, and
// runInBackground so it never delays the scheduler's other work.
Schedule::command('intelligence:warm')
    ->hourlyAt(25)
    ->withoutOverlapping()
    ->tap(fn ($e) => windows_os() || $e->runInBackground());

// Derived operational intelligence, on the same principle and for the same
// reason: the aggregates are cached against a fingerprint of the records, so
// this is a no-op for an organization whose imports have not changed, and a
// multi-minute set of scans for one whose have.
//
// Forty past the hour, after intelligence:warm at :25 rather than beside it.
// Both walk hpbrain_operational_records, and running them together on the same
// tenant means two large scans competing for the same I/O and both finishing
// later than either would alone — measured on the live database, where a
// concurrent scan and bulk update turned a sixty-second aggregate into one that
// exceeded the client's timeout.
Schedule::command('operations:warm')
    ->hourlyAt(40)
    ->withoutOverlapping()
    ->tap(fn ($e) => windows_os() || $e->runInBackground());

// Phase 1 KG/CG — the graph outbox's drain and reconcile, same --once /
// withoutOverlapping / runInBackground shape as brain:process-events above.
// SAFE TO RUN FROM TODAY: GraphDrain::drain() is a documented no-op unless
// graph.driver=neo4j AND graph.sync.writes_enabled are both set
// (config/graph.php). CORRECTED (2026-12-09): Neo4j credentials ARE
// provisioned in this installation's .env (NEO4J_URI et al., see
// config/graph.php's own corrected comment) — what keeps this tick a no-op
// is the double-gate's default values, not an absence of credentials. A
// manual, scoped override (GRAPH_DRIVER=neo4j GRAPH_NEO4J_WRITES_ENABLED=true
// against a single `php artisan graph:drain` invocation) is how the backlog
// has actually been drained to date, since this scheduled, default-config
// tick never does.

Schedule::command('graph:drain --once')
    ->everyMinute()
    ->withoutOverlapping()
    ->tap(fn ($e) => windows_os() || $e->runInBackground());

// Reconcile's own backlog report runs even with Neo4j inactive (it is the
// outbox's health check); its MySQL/Neo4j diff is itself gated the same way
// drain is. Daily, not hourly — it is a full per-tenant, per-label scan, not
// a bounded batch.
Schedule::command('graph:reconcile')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->tap(fn ($e) => windows_os() || $e->runInBackground());


// SQL Database Connector — recurring syncs for connections whose mapping is
// approved AND whose owner switched scheduling on. Queues one RunDatabaseSyncJob
// per due connection; an in-flight run blocks a second (see DbSyncRunRepository).
Schedule::command('dbconnector:sync-due')
    ->hourly()
    ->withoutOverlapping()
    ->tap(fn ($e) => windows_os() || $e->runInBackground());

// OUTBOX HEALTH ALERT — added 2026-12-28 after LaravelScheduler_hpbrain_backend
// sat Disabled for ~67 hours with nothing noticing: every existing health
// signal (this included, before today) only ever logged. Deliberately no
// ->runInBackground()/->tap() here at all — it's a fast read-only check, so
// there is nothing for the Windows pipe-inheritance freeze documented above
// to ever block on, by construction rather than by the Windows-only guard
// every other entry here needs.
Schedule::command('graph:outbox-health-alert')
    ->everyFiveMinutes()
    ->withoutOverlapping();
