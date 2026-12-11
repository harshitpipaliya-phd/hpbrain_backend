# Pipeline gaps investigation (read-only, from source)

Scope: static reading of the repo on branch `harshit`. No database was queried, no artisan or phpunit was run, and `.env` was not read. Every runtime claim below is therefore PROVEN (from code) or HYPOTHESIS (needs a read-only query to settle). Nothing here was applied.

---

## 1. Completed import jobs with huge row counts, but `hpbrain_operational_records` empty

### Write paths that touch `hpbrain_operational_records` (PROVEN, by grep of `app/`)

| Path | File:line | Write verb | Counter source |
|---|---|---|---|
| API dataset commit (sync or queued) | `app/Domain/Ingestion/IngestionService.php:1091` (`commitDataset`) | `insertOrIgnore` | `$success += count($fresh)` at `:1094`, the rows OFFERED, not the rows the DB affected |
| `fibervalley:activate-longformat` | `app/Console/Commands/ActivateFiberValleyLongFormat.php:560` | `insertOrIgnore` | `$created` incremented when a row is buffered (`:521-535`); written to the job at `:410-414` |
| `brain:import` (WorkbookImporter + OperationalRecordLoader) | `app/Services/Import/Loaders/OperationalRecordLoader.php:177` | plain `insert` (buffer of 2000, `:49`) | `created` is counted when the row is BUFFERED (`:138`); the real insert happens later in `flush()` |
| School importers | `ImportSchoolAcademicErp.php:366,564`, `ImportSchoolFeeWorkspace.php:496` | `INSERT IGNORE` / `insertOrIgnore` | not traced in depth |
| `SeedV1AcademySchool` | `SeedV1AcademySchool.php:1388-1815` | `upsert` | not traced in depth |
| Connector / Drive sync | `ConnectorSyncService`, `DriveService` | via `IngestionService::commit` | same as the first row |

Deletes of the table, in `app/`, `database/` and `routes/`:
- `ImportEngine::rollbackImport` (`app/Services/ImportEngine.php:260-275`) deletes `hpbrain_{entityType}` by id. For a dataset job the manifest key is `operational_records` (`IngestionService.php:1138`). It sets status to `rolled_back` and does not clear `processed_rows`.
- `TenantPurgeService::purge` (`app/Domain/Tenancy/TenantPurgeService.php:217-247`) plus `TenantOwnedTables` (schema-discovered, so it includes this table). It is called by `fibervalley:activate-longformat --replace-old` (`ActivateFiberValleyLongFormat.php:92`). It also deletes `hpbrain_import_jobs` for that tenant, so a purge empties the records AND the job rows together.
- The migration `down()` (`2026_08_04_000300_operational_records.php:95`) drops the table.
- No `truncate` and no other `delete` targets this table. `RepairOccurredAtCommand` (`:256`) and `BackfillRecordDepartments` only `UPDATE`.

### Finding 1a: most import jobs never write this table at all. PROVEN.
- The UI upload path registers the source as `source_type = 'csv_upload'` (`IngestionController.php:229`).
- `IngestionService::commit` diverts to `commitDataset` only when `hpbrain_data_sources` has a row with `source_type='dataset'` AND `is_active=1` for that `source_key` (`IngestionService.php:158-162`, `datasetSource` `:831-851`).
- Otherwise the generic path (`:317-335`) writes `hpbrain_signals`, `hpbrain_evidence`, `hpbrain_event_store` and `hpbrain_kg_graph_outbox`. It never writes `hpbrain_operational_records`.
- Only `dataset:configure` (`ConfigureDatasetCommand.php:87`) creates a `dataset` source.
- The generic path counts real affected rows (`:355`). A "completed, N rows" job from a `csv_upload` source is therefore real signals and zero operational records. **This alone explains "completed job, empty table".**
- Read-only evidence to settle it for a given job: `SELECT source_id, import_type, entity_type, rollback_data FROM hpbrain_import_jobs WHERE id=?` (the manifest key is `signals`, not `operational_records`). Then `SELECT source_type,is_active FROM hpbrain_data_sources WHERE source_key=?`. Then `SELECT COUNT(*) FROM hpbrain_signals WHERE tenant_id=? AND ...`.

### Finding 1b: counters can exceed rows written. PROVEN in code, magnitude UNKNOWN.
1. `commitDataset` adds `count($fresh)` to `success_count` whatever `insertOrIgnore` actually affected (`:1091-1094`). The generic path does not make this mistake.
   - The unique key `(tenant_id, dataset, natural_key)` is `utf8mb4_unicode_ci` (migration `:62-85`). Keys that differ only by case, accent or trailing space are distinct in PHP (`$seenKeys` is case-sensitive, `:891`) but collide in the DB. They are silently ignored and still counted as success.
   - Any other condition that `INSERT IGNORE` downgrades to a warning is counted too.
   - This inflates counts. It cannot by itself yield an empty table when the keys are valid and unique.
2. `OperationalRecordLoader` and `ActivateFiberValleyLongFormat` count a row as "created" when it is buffered, before it is inserted. `WorkbookImporter` runs `flush()` in a `finally` (`WorkbookImporter.php:204-209`) and only then writes the job row (`:213`). If `flush()` throws there, the exception propagates and the job stays `processing` with `processed_rows` at its last value (0 for this importer). That is a stuck job, not a "completed" one.
3. `commitDataset` chunk failures go to `$errors`, not `$success` (`:1100-1111`). The final status is `failed` only if `success===0`. With some successes it ends `completed_with_errors`.
4. No dry-run increments job counters. `WorkbookImporter` creates NO job row in dry-run (`:118`), and `brain:import --dry-run` skips the tenant check.
5. Transactions: `commitDataset` has no wrapping transaction (it writes per chunk), so a rollback cannot silently discard counted rows. The generic path wraps each chunk in a transaction and subtracts failed chunks from the counts (`:300-370`).

### Finding 1c: other explanations. HYPOTHESIS, each needs a read-only query.
- **Wrong tenant or dataset in the query.** Rows exist under another `tenant_id`; the Fiber Valley tenants 7 and 1000018 differ per memory notes. Check: `SELECT tenant_id,dataset,COUNT(*) FROM hpbrain_operational_records GROUP BY 1,2`, plus `SELECT tenant_id,import_type,entity_type,status,SUM(success_count) FROM hpbrain_import_jobs GROUP BY 1,2,3,4`.
- **Rollback after the fact.** Look for jobs with `status='rolled_back'` and an `error_report` containing `rolled_back_at`.
- **Purge.** `hpbrain_audit_logs` or the purge audit (`TenantPurgeService.php:259` `recordAudit`) for the tenant. Note a purge also removes the job rows, so a surviving "completed" job with no records points away from purge.
- **Job rows written by the stub** (see Q2). A job with all counters = `total_rows` and no `source_id`/`source_ref` and no log rows is stub-shaped.
- **Dataset or table name mismatch**, for example the dataset registered under another `config.dataset`. `IngestionService.php:869` takes `$config['dataset'] ?? sourceKey`.

**Verdict 1: PROVEN** that generic (csv_upload) imports legitimately leave this table empty, and that `commitDataset`/FV/WorkbookImporter counters can overstate inserts. **HYPOTHESIS** for which cause applies to the observed data.
**Operator decision needed:** approve running the read-only SELECTs above against the proof database (`hp_erp_17112026` per memory). No code change is needed to answer the question. Separately, a code decision: count `insertOrIgnore`'s return value in `commitDataset`, which would change reported numbers.

---

## 2. `ImportEngine::processImport`

**What it does (PROVEN, `app/Services/ImportEngine.php:177-224`).**
1. `find('platform', $jobId)`. The repository scopes by `tenant_id` (`BaseRepository::scoped`), so the lookup only matches jobs whose `tenant_id` is literally `'platform'`. For every real tenant it returns `['status'=>'error','message'=>'Job not found']` with HTTP 200 (`ImportController.php:110-115`).
2. For a matching job it sets `processing`, then loops `total_rows` times doing only `UPDATE processed_rows = i+1` and `$results['success']++`. It reads no file or rows, runs no validation and does no insert. It then sets `completed` with `success_count = total_rows` and `completed_date`.
3. This is the defect `IngestionService`'s own header (`:15-24`) and `tests/Feature/IngestionTest.php:21` describe.

**Callers (PROVEN):**
- Route `POST imports/{tenantId}/{id}/process` (`routes/api.php:950`) goes to `ImportController::process` (`:110`).
- The frontend does not call `/process`. `web/src/api/imports.ts` has no process call, and `ImportCenter.tsx` calls `/import/{tenant}/start`, `/preview` and `/active`, which are singular paths absent from `routes/api.php` (grep). ImportCenter is also not referenced by any router import (UNKNOWN; only the file itself matches).
- No job or test calls it. `tests/Feature/IngestionTest.php` mentions it only in a comment.
- `startImport` (`POST imports`, `:158-181`) creates a `pending` job with `total_rows=count(rows)` and counters 0. Nothing then advances that job except this stub.

**Live dependency:** none that is wired. The real flow is `POST ingestion/upload` (preview, status `previewed`) then `POST ingestion/{tenant}/{job}/commit` (sync up to 5000 rows, otherwise `queued` plus `CommitIngestionJob`); CLI paths are `dataset:ingest`, `brain:import` and `fibervalley:activate-longformat`.

**Missing if it were meant to work:** reading the job's source (it has `source_ref` only for ingestion-created jobs; `startImport` stores no rows or source); a field map; a per-row write target; counting rows actually affected; chunking and error logging via `hpbrain_import_logs`; a rollback manifest (`rollback_data.created_ids`, which `rollbackImport` consumes); a failed/with-errors terminal status. The correct move is to delegate to `IngestionService::commit`, or retire the route.

**Verdict 2: PROVEN.** Whether any historic job rows were stub-written is HYPOTHESIS. The check is `SELECT ... FROM hpbrain_import_jobs WHERE tenant_id='platform'` or jobs with counters equal to `total_rows`, no `source_ref` and zero `hpbrain_import_logs` rows.
**Operator decision needed:** approve (a) removing or hard-failing the `/process` route, or (b) rewiring it to the real commit. Both are code changes.

---

## 3. Event store status vs consumer cursor

**How status is set (PROVEN).**
- Producers insert with `status='pending'` (`IngestionService.php:614`; migration default `000500_events.php:40`).
- The only scheduled consumer is `brain:process-events --once`, every minute (`routes/console.php:~26-30`; class `ProcessLoopEvents`). It selects `status='pending'` oldest-first (`:102-109`), claims atomically to `processing` (`:143-153`), dispatches and then writes `status='completed'` (`:181-185`), THEN calls `advanceConsumerState` (`:187`, `:420-445`).
- Unhandled types (including `ObservationMade`, which ingestion emits) are no-ops but still get `completed` (`dispatch`, `:196-205`, "no handler is not a failure").
- Failure: retry sets back to `pending` with `retry_count++` (`:405-412`); at `max-retries` (3) it becomes `failed` plus a DLQ row (`:379-402`). A reaper resets `processing` older than 15 minutes to `pending` (`:160-175`).
- `hpbrain_consumer_state.last_processed_event_id` is written ONLY in `advanceConsumerState`, after a successful `completed` update. Nothing else updates the cursor (grep).
- `events:process` / `EventConsumer` is the legacy path, deliberately unscheduled (`routes/console.php`, "events:process legacy consumer"). It writes `updated_at` to `hpbrain_event_store` and `tenant_id,event_type,error` to the DLQ. Neither column exists in the migration schemas (`000500_events.php:28-50`, DLQ `:55-66`), so it would error. That is PROVEN from the schemas, assuming no later migration adds them (grep found none).

**Is "25,530 pending, cursor at 2026-12-11" expected?** No, by code: the cursor only moves after a row is flipped to `completed`, so a cursor timestamp of 2026-12-11 implies at least one event was completed on that date. A table with literally zero `completed` rows contradicts the code unless:
- (a) the completed rows were deleted or archived (no code prunes the table; grep `event_store` shows no delete), or
- (b) the audit's "all pending" was imprecise, for example a count restricted to one type or tenant, or
- (c) the cursor was set another way (manual SQL), or
- (d) the audit read a different database or replica than the writer used.

Prior backlog was 26,197 (`ProcessLoopEvents.php:41`), now 25,530, which is consistent with ~667 completions since and therefore with (b). **HYPOTHESIS, leaning (b).**

Settling reads: `SELECT status,COUNT(*),MAX(completed_at) FROM hpbrain_event_store GROUP BY status`; `SELECT * FROM hpbrain_event_store WHERE id=(SELECT last_processed_event_id FROM hpbrain_consumer_state WHERE consumer_name='loop-consumer')`; `SELECT type,status,COUNT(*) ... GROUP BY 1,2`; and confirm the scheduler is running (Q4). If the scheduler never runs, the manual runs recorded the cursor.

**Verdict 3:** mechanism PROVEN; observed state is **HYPOTHESIS / unexplained by code alone**. Pending rows are expected ONLY for ingestion-emitted `ObservationMade` events when the scheduler is not running; with it running they should flip to `completed` at 100 per minute (one batch per tick).
**Operator decision:** approve read-only SELECTs above; approve a scheduler/cron check; approve running `brain:process-events` (a write, not performed here) if draining is wanted. Draining 25,530 at one 100-row batch per minute (`--once`) takes ~4.3 hours; an unscoped manual run without `--once` drains faster.

---

## 4. Graph outbox and the queue worker

**Flags (PROVEN, `config/graph.php`).**
- `driver` (`GRAPH_DRIVER`, default `mysql`).
- `sync.outbox_enabled` (`GRAPH_OUTBOX_ENABLED`, default true).
- `sync.writes_enabled` (`GRAPH_NEO4J_WRITES_ENABLED`, default false).
- `drain_limit` (750).
- `reconcile_enabled`.

**Outbox write conditions.**
- `GraphOutbox::enqueue` (`app/Domain/Graph/Sync/GraphOutbox.php:189-235`) does not read `outbox_enabled` at all. The only reader of that flag is `DataCoverageService.php:809`, which merely reports it. The flag is cosmetic; the outbox fills unconditionally (it only skips if the table is missing). PROVEN by grep.
- Bulk ingestion writes outbox rows directly (`IngestionService.php:331-335`).

**Drain skip conditions.**
- `graph:drain --once` is scheduled every minute (`routes/console.php`, `graph:drain --once`).
- `GraphDrain::drain` returns `skipped=disabled` unless `config('graph.driver')==='neo4j'` AND `graph.sync.writes_enabled` is true (`GraphDrain.php:63-67`, `enabled()` `:142-146`).
- `graph_unavailable` and `error` are further skips (`:84-107`).
- With `.env.example` defaults (`GRAPH_DRIVER=mysql`, writes false) the scheduled drain is a permanent no-op, so the outbox grows and stays `PENDING`. This is documented intent (`routes/console.php`; ADR-008). PROVEN.

**Concrete operator change to enable Neo4j sync (NOT applied).**
1. Set `GRAPH_DRIVER=neo4j` and `GRAPH_NEO4J_WRITES_ENABLED=true`, with valid `NEO4J_URI/USERNAME/PASSWORD/DATABASE`.
2. Clear the config cache.
3. Make sure the scheduler runs (cron or Task Scheduler for `schedule:run`).
4. Caution: `driver=neo4j` also switches graph READS (`config/graph.php` docblock) to Neo4j.
- Per `routes/console.php` and `config/graph.php`, the backlog has so far been drained by a manual per-invocation env override, not by configuration.
- Credentials in `.env` were not inspected. `config/graph.php` states they are populated for `dev.triz.co.in:7687`, the same host G2G uses, so this needs an explicit decision.

**Queue worker.**
- Jobs that need a worker: `CommitIngestionJob` (queued commits over 5000 rows, `IngestionController.php:495-515`), `RunDatabaseSyncJob` (`DatabaseConnectorController.php:258`) and `RunDriveSyncJob` (`GoogleDriveController.php:130`). `QUEUE_CONNECTION` defaults to `database` (`config/queue.php`, `.env.example`), and there is no `sync` fallback.
- `routes/console.php` schedules no `queue:work`. It states that the scheduler needs a host cron entry.
- `docs/DEPLOYMENT.md:52` is a bare checklist item "`php artisan queue:work` supervised (systemd / supervisor)", with no unit or supervisor file in the repo. `docs/OPERATIONS-RUNBOOK.md` documents the `schedule:run` cron (`:72-81`) and never mentions `queue:work` or a worker.
- `config/queue.php` `retry_after` is `QUEUE_RETRY_AFTER` (default 2000s), which is currently an UNCOMMITTED working-tree change (previously 90s); queued commits with `$timeout=1200` were being re-released while running under the old value.
- Without a worker, a large commit stays `queued` forever (Q5).

**Verdict 4: PROVEN** (config and code). The actual worker or cron state on the server is **UNKNOWN**; it needs host access (`ps`, `crontab -l`, `systemctl`, the `jobs` and `failed_jobs` table counts via read-only SELECT).
**Operator decisions needed:** (1) whether to enable Neo4j drain; (2) to provision and supervise `queue:work`; (3) to provision the `schedule:run` cron; (4) whether to commit the `retry_after` change.

---

## 5. Stuck imports

**State transitions (PROVEN).**
- `previewed`: set by `IngestionService::preview` (`:86`) on `POST ingestion/upload`. It moves on only when a client calls `POST ingestion/{tenant}/{job}/commit` (`IngestionController.php:434-`). A previewed job never advances on its own. A `previewed` job that is never committed lives forever, which is by design (an abandoned preview).
- `queued`: set in `commit()` when rows exceed 5000 (`IngestionController.php:495-499`), before the dispatch. `CommitIngestionJob::handle` moves it to `processing` (`CommitIngestionJob.php:73`) when a worker picks it up. With no worker it stays `queued` forever.
- `processing`: set at the start of `commit`/`commitDataset`, `CommitIngestionJob::handle`, and by CLI importers (`ActivateFiberValleyLongFormat.php:313`, `ImportSchoolAcademicErp.php:294`, `ImportSchoolFeeWorkspace.php:274`, `WorkbookImporter.php:123`). It ends at `completed`, `completed_with_errors` or `failed`.
  - A worker killed or timed out is handled by `failed()` (`CommitIngestionJob.php:116-124`), but only if the queue machinery gets to call it. A hard kill of the CLI or PHP process leaves `processing`. `IngestionService`'s own comment at `IngestDatasetFileCommand.php:22` describes jobs found stuck at 308,000 of 388,401 rows.
- `pending`: set by `ImportEngine::startImport`; nothing advances it except the broken `/process` stub (Q2).
- If the queue job's insert/dispatch itself fails after the `queued` update (`IngestionController.php:495-505`), the job is left `queued` with no queue row. There is no compensation (UNKNOWN whether this has happened).

**Timeout or reaper: none for import jobs (PROVEN).**
- `ProcessLoopEvents::reapStuck` reaps only `hpbrain_event_store` rows (`:160-175`). `GraphDrain::releaseStaleClaims` reaps only the outbox.
- No code or schedule touches `hpbrain_import_jobs.status` for age (grep of `app/Console` and `routes/console.php` is empty). `DataCoverageService.php:111` merely reports `queued`/`processing` as in-flight.
- Laravel's `failed_jobs` and `retry_after` apply to queue rows, not to the `hpbrain_import_jobs` status.

**Verdict 5: PROVEN.**
**Operator decisions needed:** whether to add an age-based reaper (a new scheduled command that marks jobs stale as `failed` with an explanatory `error_report`); a one-off cleanup of existing stuck rows is a data write that needs explicit approval. The read-only census is `SELECT status,COUNT(*),MIN(updated_date) FROM hpbrain_import_jobs GROUP BY status`, and compare `queued` rows against `jobs`/`failed_jobs`.

---

## Summary of approvals required (none performed)
1. Read-only SELECTs against the proof DB for Q1, Q3 and Q5 (listed per section).
2. Code decisions: fix `commitDataset` success counting, retire or rewire `/process`, add a stuck-job reaper, commit `retry_after`.
3. Ops decisions: Neo4j enable (two env flags plus a read-path caveat), supervised `queue:work`, `schedule:run` cron.

---

## Read-only evidence from the configured database (2026-12-11)

Target: the database the local app is configured for (`hp_erp_17112026` on a remote shared MariaDB, MariaDB 10.11). `APP_ENV=local` does not make it local, and it is not independently confirmed to be the database behind brain.scholarclone.com, so treat it as live. All queries ran in a session with `SET SESSION TRANSACTION READ ONLY`; any write would have been rejected by the server. No HTTP request was made: `DataCoverageService::forTenant()` was invoked in-process, so authentication, the HTTP layer and the frontend were NOT exercised.

### Event store (resolves question 3 in part)
- `hpbrain_event_store`: 156 events `completed`, 26,221 `pending`. The earlier statement "every row is pending" was wrong.
- The cursor event in `hpbrain_consumer_state` is `completed` (processed 2026-12-11 05:18:31), so the cursor and the status field agree. The consumer has run today.
- Pending by type: 25,730 `ObservationMade`, 477 `SessionStarted`, 8 `LearningGrounded`, 5 `SubjectSelected`, 1 `ExecutionStarted`. Newest pending event: 2026-12-11 07:01. Completed events are only the older, mostly non-observation ones.
- PROVEN: a large backlog of unprocessed `ObservationMade` events exists and the consumer is alive. HYPOTHESIS (not settled): the consumer's batch (100 per `--once` run) is too small or too infrequent for the ingest rate, or `ObservationMade` has no handler. Reading `EventConsumer` handler registration settles it.

### Brain Storage stage
- `hpbrain_import_jobs.entity_type = 'signal'` imports are stored as signals/evidence, not operational records. The first version of the Data Coverage "Brain Storage" stage ignored that and reported tenants with signal imports as Broken. It now judges signal imports against stored signals. Fixed in `DataCoverageService::stageStorage` with tests.
- Remaining PROVEN gaps (record/dataset-type jobs report processed rows while `hpbrain_operational_records` holds 0 rows for the tenant): 1000000 (24,000 `school_fee`), 1000010 (334,000, failed `dataset` job), 1000018 (9,363,911 `operational_record`), 1000098 (19,680 `operational_record`), 7 (290,323 across complaint, field_attendance, helpdesk_*, work_order, person).
- UNKNOWN: whether these rows were purged, written elsewhere, or never inserted (the counter-overstates paths in `IngestionService::commitDataset` and the loaders are candidate causes). Settling it needs the purge/audit-log SELECTs listed above.

### Per-organization pipeline result (real data, in-process)
| Org | Source | Connection | Mapping | Import | Storage | Intelligence | Graph |
|---|---|---|---|---|---|---|---|
| 7 Fiber Valley | ok | not configured | ok | attention | broken | ok | attention (20 pending) |
| 1000000 Sunrise | ok | attention (stale) | ok | attention | broken | attention (loop stops after cases) | attention (11,064 pending) |
| 1000010 Lions | ok | attention (stale) | ok | broken (1 failed job) | broken | ok | ok |
| 1000018 Fiber Valley | ok | attention (stale) | ok | broken (1 failed job) | broken | ok | attention (6 pending) |
| 1000098 V1 Academy | ok | attention | ok | ok | broken | ok | attention (460 pending) |
| 1000011 xyz | ok | not configured | ok | not configured | not configured | not configured | ok |

Pending outbox counts match the earlier raw audit exactly. Graph writes are disabled (`neo4jWrites: disabled`), so pending rows are not being drained.

## Follow-up source review (Codex, 2026-12-11)

### `ImportEngine::processImport`

The source review confirmed the stub described above and found no frontend caller. The only caller was `POST imports/{tenantId}/{id}/process`. There is no persisted row source, mapping, or safe target contract for jobs created by `startImport`, so wiring it to `IngestionService::commit` would invent semantics. The route now returns HTTP 410 (`import_processing_unavailable`) without looking up or modifying a job, and the stub method was removed. A feature test verifies a job stays unchanged. This is a confirmed code fix; historic stub-written jobs remain unknown because no verified database was queried.

### Dataset insert counters

`commitDataset` previously incremented `success_count` by the number of fresh candidates offered to `insertOrIgnore`, not the affected-row count. A concurrent unique-key collision could therefore inflate success and add a row to the rollback manifest that this job did not create. It now records the database affected-row count and collects only IDs attributed to this job for the rollback manifest. No data was re-imported. Existing dataset import regression tests remain the appropriate local verification.

### Verification boundary

The live reference `https://brain.scholarclone.com/` could not be fetched with the available web client. No local HTTP listener was found, and no authenticated live API session was available. The remote shared MariaDB described above is not independently identified as the live site's database; no additional database connection or query was made. Therefore HTTP/API, frontend rendering against live responses, live tenant isolation, and actual server pipeline values remain unverified. Prior in-process figures in this file are evidence only about the previously queried remote database, not a live-site verification.

The browser automation and screenshot facilities required for viewports, themes, and rendered states were not available in this session. Static source checks confirm shared reduced-motion rules and focus-visible styles exist, but they do not establish visual quality, contrast, or keyboard behavior on each requested screen.
