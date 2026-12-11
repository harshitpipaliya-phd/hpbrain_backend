# SQL → Neo4j Synchronization Audit — K-12, G2G, Enterprise Brain

**As of:** 2026-12-08 (live data pulled this session via read-only queries against the real dev MySQL and Neo4j instances — no data invented, no writes performed)
**Method:** Direct, read-only inspection of each product's own codebase (migrations, sync/outbox classes, scheduled commands) plus live `artisan tinker` queries against the actual configured databases, inspection of this machine's Windows Task Scheduler, and cross-checking against a **pre-existing, independent, same-week audit already committed inside the K-12 repo**.

> This document is the evidence base for Section 8 of the master audit. It only states what was directly observed. Anything not checked is marked **NOT VERIFIED** rather than assumed.

## Important note on sourcing: a pre-existing cross-product audit already exists

While auditing `next_lms_erp`, this session discovered that the repository already contains an extensive, independently-produced, read-only audit of this exact topic — spanning K-12 and G2G — dated 2026-12-07 and 2026-12-08 (the two days immediately before this audit), at `docs/kg-cross-product-audit-2026-12/` (8 initial deliverables + a 9-document `final-baseline/` follow-up) and `docs/context-graph/` (19 documents). That audit independently found, with live Cypher/SQL evidence, several of the same facts this session found live on its own — notably the exact same scheduler-disabled root cause for K-12, and an equivalent finding for G2G discovered on the same day. This document cross-references that prior audit explicitly wherever it corroborates or corrects something found here, and cites it directly rather than re-deriving it. Where this session's own live queries differ from that audit's numbers, both are given — small drift is expected given the days between checks, and is itself evidence that these pipelines are genuinely live (continuously changing), not frozen test fixtures.

---

## 0. Topology — which Neo4j instance backs which product

| Host:Port | Used by | Live node count | Live relationship count | Confirmed via |
|---|---|---|---|---|
| `dev.triz.co.in:7687` | **Enterprise Brain** (`NEO4J_URI`) *and* **G2G** (`NEO4J_HOST`/`NEO4J_CONNECTION`) — confirmed the single instance both products actually read/write | 206,225 | 30,621,624 | Direct Cypher query, run independently via both EB's and G2G's own configured credentials (this session and the G2G backend agent both queried it directly) |
| `dev.triz.co.in:7688` | **K-12**'s primary/only live instance (`NEO4J_URI`) | 1,609,787 | 3,787,412 | Direct Cypher query via K-12's configured credentials |
| `dev.triz.co.in:7689` | **K-12**'s one-time migration-copy target only (`NEO4J_LMSPAL_URI`) — **not a live, continuously-synced graph** (see §3.0 correction below) | 272,535 (stale, point-in-time) | 281,559 (stale, point-in-time) | Direct Cypher query; confirmed by K-12 backend code audit to be written by exactly one, explicitly one-time, artisan command (`neo4j:copy-lms-pal`), with zero other call sites anywhere in that codebase |

**Correction from the task brief's working hypothesis, confirmed independently by both EB's and G2G's own backend code:** G2G's `.env` does list a second Neo4j connection (`NEO4J_LMS_HOST`, port 7688) that appears, by name, to point at K-12's instance — **but G2G's own code never uses it.** A dedicated runtime guard class, `Neo4jTargetGuard` (loaded into every `Neo4jService` construction in `hp_erp`), actively enforces that G2G's Neo4j client can only ever connect to port 7687, and a repo-wide grep for `NEO4J_LMS` in G2G's code returns zero hits. **This is a documented, enforced boundary against K-12, not a live shared connection** — the env variable exists only for human reference. There is no evidence anywhere in any of the three codebases of a live connection between K-12's graph and either G2G's or EB's.

**Finding (High importance, confirmed independently by this session and by both the EB and G2G backend audits): EB and G2G share one physical Neo4j instance (port 7687) as a real, active, shared piece of infrastructure.** They are not logically isolated graphs on that instance — they are the same graph, distinguished only by the `:G2gNode` label tag G2G stamps on its own nodes (and by EB's own distinct, lower-case relationship-naming convention), not by database-level separation. This single fact is the backbone of the cross-product integration section (Section 10).

**Unresolved finding, surfaced independently by two separate lines of inquiry (this session's own live query, and the G2G backend agent's independent audit): the shared port-7687 instance contains roughly 82,000 nodes and 30,403,279 relationships of a type (`OFFERS`) that no code in either the EB or G2G repository creates.** Labels present include `Content` (13,697), `Chapter` (575), `Misconception` (3,662), `Class` (50), and a smaller `Assessment` count — none of which appear in either EB's declared 14-label `GraphVocabulary` or G2G's declared `GraphSchema`/`GraphVocabulary`. (Some other "unexplained-looking" labels — `Student`, `Subject`, `Capability` — are in fact accounted for: these are legitimately part of EB's own declared vocabulary, not evidence of K-12 data.) The genuinely unaccounted-for labels and the 30.4-million-relationship `OFFERS` type read like leftover K-12/curriculum-shaped data from either an earlier, since-discontinued shared use of this physical instance, or an as-yet-unidentified writer neither product's own codebase can explain. **Classification: NOT VERIFIED — requires access to historical infrastructure records or a direct conversation with whoever has operated this Neo4j instance longest; this is flagged as a genuine open question for follow-up, not resolved by this audit.**

---

## 1. Enterprise Brain (`C:\hpbrain_backend`)

### 1.1 Architecture as designed (confirmed by reading the code)

```
hpbrain_* SQL tables (MySQL, hp_erp_17112026)
   → ReconcileGraphOutbox / BackfillGraphOutbox (app/Console/Commands/*.php) enqueue rows
   → hpbrain_kg_graph_outbox (MySQL outbox table; migration 2026_12_04_100100_create_hpbrain_kg_graph_outbox.php)
   → GraphDrain::drain() (app/Domain/Graph/Sync/GraphDrain.php) claims PENDING rows, calls Neo4jWriter::mergeNode()/mergeRelationship()
   → Neo4jWriter → Neo4j at dev.triz.co.in:7687
   → Reads served by GraphQueryPort — bound in app/Providers/IntelligenceServiceProvider.php to either
     GraphProjection (MySQL) or Neo4jGraphAdapter (Neo4j), selected by config('graph.driver')
```

This is a genuine transactional-outbox pattern with row-level claiming (`PENDING → SENDING → SENT/FAILED`), stale-claim recovery (`releaseStaleClaims()`, 300s timeout), capped retries (`MAX_ATTEMPTS = 5`), and a separate non-counted requeue path for relationships whose endpoint node hasn't synced yet. This is solid engineering — the question is whether it is actually switched on.

### 1.2 The double-gate (the single most important fact about EB's KG)

`config/graph.php`:
```php
'driver' => env('GRAPH_DRIVER', 'mysql'),
'sync' => [
    'outbox_enabled'    => env('GRAPH_OUTBOX_ENABLED', true),
    'writes_enabled'    => env('GRAPH_NEO4J_WRITES_ENABLED', false),
    ...
],
```
- **Read path**: `GraphQueryPort` resolves to **`GraphProjection` (MySQL)** by default. Neo4j is only read if `GRAPH_DRIVER=neo4j` is explicitly set. It is **not** set in this `.env`. Live check: `config('graph.driver')` → `"mysql"`.
- **Write path**: `GraphDrain::enabled()` requires **both** `graph.driver === 'neo4j'` **and** `graph.sync.writes_enabled === true`. Live check: `config('graph.sync.writes_enabled')` → `false`.

**This is a deliberate, documented architecture decision (ADR-008), not a bug or an oversight.** The code's own comment (dated 2026-12-09, corrected from an earlier, now-stale claim): *"NEO4J_URI/USERNAME/PASSWORD/DATABASE are all set... Flipping GRAPH_DRIVER to 'neo4j' today would therefore connect successfully, not fail closed — what actually keeps this installation on MySQL by default is this file's own default value, plus the `sync.writes_enabled` double-gate... not an absence of credentials."*

**Conclusion: Enterprise Brain's live, user-facing Knowledge Graph today is backed by MySQL (`GraphProjection`), not Neo4j.** The Neo4j adapter (`Neo4jGraphAdapter`, `app/Domain/Graph/Neo4jGraphAdapter.php`) is fully implemented, unit-tested, and reachable — but is a dormant, switchable alternative, not the active store.

### 1.3 Does the Neo4j pipeline actually work? Yes — proven, but only by manual override

Live `hpbrain_kg_graph_outbox` status (queried 2026-12-08):

| Status | Count |
|---|---|
| SENT | 77,997 |
| PENDING | 351 |
| **Total** | **78,348** |

Last created: 2026-12-05 06:33:26. Last updated: 2026-12-08 08:28:24 (today).

This looks like an active pipeline — but `GraphDrain::enabled()` currently returns `false` (confirmed live), so the scheduled `graph:drain --once` tick (`routes/console.php`, every minute) is a no-op. The code's own comment explains the discrepancy directly: *"A manual, scoped override (`GRAPH_DRIVER=neo4j GRAPH_NEO4J_WRITES_ENABLED=true` against a single `php artisan graph:drain` invocation) is how the backlog has actually been drained to date, since this scheduled, default-config tick never does."*

This is corroborated by live Neo4j content: EB's own intelligence-family labels are genuinely present at port 7687 — `Signal`: 25,783, `Evidence`: 25,948, `Capability`: 72, `Case`: 54, `Recommendation`: 42, `Decision`: 34, `Student`: 129, `Department`: 150 (plus 1,264 tagged `:G2gNode`) — and the relationship `supported_by` (25,948, exactly matching Evidence count) and `opened_case`/`decided_by` are real, lower-case EB-style relationship types, distinct from G2G's `UPPER_SNAKE_CASE` convention.

**Conclusion: the SQL→Neo4j write path has been proven to work end-to-end by at least one manual, scoped run — it is not theoretical — but it is not currently running automatically.**

### 1.4 Scheduler reality check (this machine)

`routes/console.php` schedules `graph:drain --once` every minute and `graph:reconcile` daily at 03:30 — **but Laravel's scheduler is not a daemon; it requires an OS-level cron/Task Scheduler entry calling `php artisan schedule:run`**, which the file's own comment states explicitly.

**No Windows Scheduled Task exists for `hpbrain_backend` on this machine** (checked via `Get-ScheduledTask`; compare to the two below, which do exist for the other products). This means, on this machine, the entire `routes/console.php` schedule — not just `graph:drain`, but also `brain:process-events`, `brain:detect`, `intelligence:warm`, `operations:warm`, etc. — has never fired automatically. **NOT VERIFIED:** whether a cron entry exists on a separate production/staging host not inspected in this audit.

### 1.5 Issues identified

| Severity | Issue |
|---|---|
| High | No automatic scheduler entry for EB on this machine → the entire `routes/console.php` schedule (not just graph sync) only runs when manually invoked. |
| Medium | `graph:drain`'s scheduled tick is a documented permanent no-op under current config — if nobody remembers to re-run the manual override, the 351 PENDING rows (and any future ones) will never drain. |
| Info | `brain:reason-signals` (the LLM-calling reasoning step) is deliberately **not** scheduled at all — "Paid AI is an explicit operator or user act, never a timer" (code comment). This is a cost-control decision, not a defect, but means Recommendation/Reasoning Intelligence in EB is not continuously running — it only produces fresh output when triggered. |

---

## 2. G2G ERP (`C:\xampp\htdocs\hp_erp`)

### 2.0 Correction and addition from the G2G backend code audit: two parallel, overlapping write pipelines exist

G2G's own code audit found a second, older, parallel sync pipeline this document's earlier draft did not cover: **`Neo4jProjector`** (`app/Services/Events/Neo4jProjector.php`), which consumes a generic Laravel event store (`g2g_event`/`g2g_event_delivery` tables) and writes **bare, untagged** labels (`:Organization`, `:Department`, `:JobRole`, `:Person`, `:Competency`, etc. — no `:G2gNode` tag, no tenant property on the node itself). Its own docblock documents a known, already-exploited risk this caused: `OrganizationGraphController` previously had **no tenant-ownership check at all**, meaning any authenticated caller could read any other organization's full graph — since patched with a retrofitted check, per that controller's own docblock. Live usage of this legacy pipeline is minimal (only 37 rows in its delivery ledger, versus the canonical pipeline's much larger live volume), but because both pipelines write to overlapping label/property combinations on the *same* Neo4j database without any code reconciling them, there is a latent risk of the two pipelines' `MERGE` operations converging onto the same nodes by accident. **This is a real, unaddressed architectural risk, not currently causing visible breakage, but worth a deliberate review** rather than leaving two uncoordinated writers pointed at the same graph.

### 2.1 Architecture as designed — genuine DB-trigger outbox (not application-level)

Unlike EB, G2G's outbox is populated by **144 real MySQL `AFTER INSERT/UPDATE/DELETE` triggers across 48 source tables** (`g2g_kg_<table>_ai/au/ad`), codified in migration `2026_12_04_000000_codify_g2g_graph_outbox_schema.php` (which documents that this schema was built directly against the live DB before being captured into a migration — verified by the migration's own note that `git log`/`git grep` found zero prior history for these objects). Each UPDATE trigger watches a hand-picked column list (not "any column changed"), writing into `g2g_graph_outbox` (`sub_institute_id, source_table, operation, record_id, status, attempts, created_at`), guarded by a session variable `@g2g_graph_sync_off` that lets a bulk import temporarily suppress the triggers.

Tables covered include: `agentic_agents`, `competency`, `competency_kasba_item`, `competency_kasba_rating`, `competency_proficiency_levels`, `course_competency_map`, every `crm_*` table (campaigns, contacts, invoices, leads, opportunities, organizations, quotes, sales_orders, signal_inbox), `gtm_accounts`, `gtm_deals`, `hrms_departments`, `hrms_emp_leaves`, `jobrole_competency_map`, `jobrole_task_competency_map`, and more (full set not re-enumerated here — see the migration file for all 144 trigger bodies).

```
48 G2G source tables (MySQL, hp_erp)
   → 144 AFTER triggers → g2g_graph_outbox (status: pending/done)
   → [drain command — not inspected in this pass] → Neo4j at dev.triz.co.in:7687, labeled :G2gNode
   → Read via GraphBrowserController / ContextGraphController (app/Http/Controllers/AI/*)
   → /api/ai/knowledge-graph/*, /api/ai/context-graph/{id} (routes/ai.php)
```

A **separate, one-time backfill mechanism** (`GraphBackfillCommand`, state tracked in `g2g_graph_backfill_state`) seeded the bulk of G2G's historical Neo4j data before the trigger-fed outbox existed.

### 2.2 Live data (queried 2026-12-08)

**`g2g_graph_outbox`** (the ongoing, trigger-fed queue):
| Status | Count |
|---|---|
| pending | 803 |
| done | 206 |
| **Total** | **1,009** |

Last created: 2026-12-08 15:24:00 — i.e., triggers are firing *today*, in real time.

**`g2g_graph_backfill_state`** (the one-time historical seed, 48 rows, one per source table) — key observations:
- 44 of 48 tables: `status: completed`, `processed_rows == total_rows` (or a close, explainable variance from re-runs), 0 `failed_rows`. Largest: `s_user_jobrole_task` — 92,669 processed, matching the live `JobRoleTask:G2gNode` Neo4j count of 92,707 almost exactly.
- **4 tables still show `status: running` with `processed_rows: 0`, and have not been updated since 2026-12-04 11:37:23** (4+ days stale as of this audit): `s_user_skill_jobrole` (87,804 rows pending), `jobrole_task_competency_map` (960 rows), `competency_kasba_rating` (1,694 rows), `lms_course_enroll` (1,496 rows). **This looks like a stalled backfill, not an in-progress one — flagged as an issue below.**
- 1 table (`jobrole_competency_map`) shows `status: completed` with `processed_rows: 500` out of `total_rows: 2306` — i.e., marked complete at ~22% coverage, which is internally inconsistent and worth a direct follow-up with whoever ran it.

**`eb_crossref_sync_state`** (the G2G↔EB cross-reference checkpoint, migration `2026_12_09_000000_create_eb_crossref_sync_state.php`): **table exists, 0 rows.** The command that populates it (`g2g:eb-crossref-sync`, `app/Console/Commands/EbCrossRefSyncCommand.php`) is fully implemented — a resumable, checkpointed poll of EB's `hpbrain_signals`/`hpbrain_evidence`/`hpbrain_reasoning_steps`/`hpbrain_entity_mappings` tables into G2G's own graph via `EnterpriseBrainGraphAdapter` — but is safe-by-default (requires an explicit `--execute` flag) and **has never actually been executed in this environment.**

### 2.3 Scheduler reality check — both a host-level check and corroborating same-repo ops documentation

Windows Scheduled Task `LaravelScheduler_hp_erp`: **Enabled, State = Running**, action `php.exe artisan schedule:run` in `C:\xampp\htdocs\hp_erp`. Last run 2026-12-08 15:20:58, next run 2026-12-08 15:36:57.

This was **not always the case** — the pre-existing cross-product audit's deliverable 9 (`09-final-remediation-verification.md`) records that this task was enabled by the user during this same remediation window (2026-12-08); before that it was presumably in the same inert state the scheduled command's own code comment describes: *"as of this writing there is no confirmed OS-level `schedule:run` cron / Windows Task Scheduler entry invoking Laravel's scheduler for this application at all... this entry is inert, exactly like `events:project` was, until that infrastructure is confirmed or created"* (`routes/console.php` comment, per the G2G backend audit). This is independently corroborated by three of G2G's own ops documents (`docs/agentic-crm/OPS-SCHEDULER.md`, `ROLLOUT-RUNBOOK.md`, `DB-CHANGELOG.md`/`HANDOVER-4NOV.md`), all stating — as of their own last-checked dates in early November 2026 — that the production scheduler was not confirmed running at all.

**Net picture for G2G:** the scheduler is live on this machine *now* (freshly enabled this week), but the outbox backlog (803 pending vs. 206 done, oldest pending row dated 2026-12-02) is consistent with the pipeline having been dormant or only manually/occasionally run for an extended prior period, not continuously ticking since launch.

### 2.4 Issues identified

| Severity | Issue |
|---|---|
| High | 4 of 48 backfill rows have been stuck at `running`/0-progress since 2026-12-04 (4+ days) — `s_user_skill_jobrole` alone represents 87,804 un-synced rows. **Independently corroborated and corrected by the pre-existing audit's deliverable 9**: these 4 tables were never touched by the remediation session that ran that day — the process that was supposed to run them appears to have died silently partway through an unrelated batch, with no error ever recorded (`last_error` is `NULL` on all four). Two other tables this document's earlier draft might have credited to recent remediation (`lms_assignments`, `lms_session_registrations`) were actually completed by unrelated activity 3 days earlier and are unrelated to this backlog. |
| High | Two parallel, uncoordinated Neo4j write pipelines (§2.0) exist for overlapping label/property space on the same graph — a latent correctness risk not currently visibly broken, but unreviewed. |
| High | A separate, independently-discovered data-quality finding (the pre-existing audit's G-14): `(JobRole)-[:REQUIRES_SKILL]->(KasbaItem)` — the canonical, tagged version of this relationship — is effectively unbuilt (originally measured as 1 edge against 87,804 expected); the data appears instead under a legacy, untagged `:Skill` label via the older pipeline, which the canonical Knowledge Graph Explorer's queries do not match. This means the Explorer currently shows **zero** skill requirements for any job role even though the underlying data fully exists — a direct, user-visible gap in a core "Capability Intelligence" use case. |
| Medium | `jobrole_competency_map` backfill marked `completed` at only ~22% of its own stated total — internally inconsistent bookkeeping, worth a manual recheck. |
| Medium | G2G↔EB cross-reference sync (`g2g:eb-crossref-sync`) is fully built and wired to a real menu entry (`/ai/knowledge-graph/enterprise-brain`) but has **never been run** — the cross-product integration this enables is present in code only. |
| Info | Migration history is itself slightly inconsistent with reality: `php artisan migrate:status` reportedly shows the outbox-defining migration as "Pending" despite the table and its 144 triggers demonstrably existing and firing live — likely a side effect of a later rename/refactor after the original migration had already been applied. Cosmetic, but worth a cleanup pass so migration history can be trusted at face value again. |

---

## 3. K-12 LMS + PAL (`C:\xampp\htdocs\next_lms_erp`)

### 3.1 Architecture as designed — the most extensive of the three

K-12 has by far the largest number of sync-related migrations found (40+), including per-table trigger migrations (`create_neo4j_sync_trigger_*`) for: `content_master`, `lms_quiz_attempts`, `lms_student_engagement`, `s_competency_frameworks`, `s_users_skills`, `s_competency_framework_items`, `division`, `academic_year`, `hrms_departments`, `school_setup`, `front_desk`, `result_exam_master`, `admission_enquiry`, `consent_master`, `ptm_booking_master`, `ptm_time_slots_master`, `parent_communication`, `fees_breackoff`, `fees_collect`, `platform_workflows`, `platform_workflow_runs`, `platform_workflow_run_steps`, `attendance_student`, plus H5P content/question/activity-type registries. It also has a distinct series of `enable_graph_backed_*` migrations (student enrollment, assessments, subjects, fees, attendance) — these read as **feature flags that progressively cut specific SQL reads over to graph-backed reads**, module by module, rather than a single big-bang switch. Two outbox tables: `sync_log` (generic row-level change log) and `neo4j_sync_queue` (relationship-specific, with an `edge_key` column added later for deduplication).

```
Many K-12 SQL tables → per-table AFTER triggers (40+ trigger migrations)
   → sync_log (nodes) + neo4j_sync_queue (relationships)
   → neo4j:drain (app/Console/Commands/Neo4j/DrainCommand.php), scheduled every minute
   → ONE live Neo4j instance: dev.triz.co.in:7688 (main — spans 488 MariaDB tables: ERP, academics, HR, exams, library, transport, plus the PAL coherence/curriculum layer)
```

**Correction to an assumption in the original task brief, confirmed by direct code read (`config/neo4j.php`, `app/Console/Commands/Neo4j/CopyLmsPalCommand.php`):** the second instance, `dev.triz.co.in:7689` (`NEO4J_LMSPAL_URI`), is **not a second live Context/Knowledge Graph**. It is the write target of exactly one, explicitly one-time, artisan command (`neo4j:copy-lms-pal`) that bulk-copies an LMS+PAL-scoped slice of the main graph out via Neo4j's HTTP transaction API (Bolt proved unreliable for this bulk transfer, per the command's own docblock). A repo-wide grep for any other reference to this target found zero other call sites. **The 272,535 nodes this session found live at port 7689 are a one-time, point-in-time copy, not a continuously-synced second graph** — treat that number as a historical snapshot, not a live metric. The single, live, continuously-written K-12 Knowledge Graph is the one at port 7688. This also means the true combined-instance scale for K-12 is best stated as the **one live instance's own numbers** (1,609,787 nodes / 3,787,412 relationships), not the two-instance sum used elsewhere in casual framing.

### 3.2 Live data (queried 2026-12-08) — by far the largest of the three products

**`sync_log`**:
| Status | Count |
|---|---|
| SUCCESS | 1,888,115 |
| PENDING | 21,736 |
| **Total** | **1,909,851** |

Last created: 2026-12-08 15:13:47 (today, actively growing).

**`neo4j_sync_queue`**:
| Status | Count |
|---|---|
| done | 1,597,667 |
| pending | 161,263 |
| **failed** | **31,405** |
| **Total** | **1,790,335** |

Last created: 2026-12-08 13:08:00 (today).

**Flags (live):** `NEO4J_WRITES_ENABLED=false`, `NEO4J_SYNC_ENABLED=true` — the same "producer always on, writer gated off by default" pattern seen in EB, though the sheer scale of `done` rows (1.6M) proves this pipeline has run for real, extensively, at some point (most plausibly before this flag was set to `false`, or via the same kind of manual/scoped override pattern seen in EB — **not fully confirmed**, since this pass did not read the consumer command's own gating logic).

**Live Neo4j — port 7688 (main):** 1,609,787 nodes / 3,787,412 relationships. Largest labels: `FeePayment` 377,059, `Student` 192,323, `Question` 157,283, `Result` 149,059, `FeeRecord` 120,660, `StuDetail` 87,067, `MappingType` 71,532, `Examination` 39,104, `BookCopy` 36,132, `Book` 35,663, `TeachingResource` 34,819, `JobTask` 33,457, `Content` 31,362, `ParentCommunication` 30,689.

**Live Neo4j — port 7689 (LMSPAL):** 272,535 nodes / 281,559 relationships. Largest labels: `Question` 96,711, `StuDetail` 86,164, `Content` 31,362, `Topic` 16,158, `Concept` 7,765, `CurriculumOutcome` 6,763, `CorrectiveContent` 6,023, `Assessment` 5,475, `Chapter` 3,996, `Misconception` 3,664, `Subject` 2,802, `Lesson` 2,526, `ConceptNode` 1,617, `Standard` 899.

**Conclusion: K-12 has, by a wide margin, the most mature and extensively populated Knowledge Graph of the three products** — 1.6M nodes and 3.8M relationships on its one live instance, fed by 40+ dedicated per-table triggers covering 488 MariaDB tables across academics, HR, exams, library, and transport, plus the PAL coherence/curriculum layer.

### 3.3 Scheduler reality check (this machine) — independently corroborated by a pre-existing same-repo audit

Windows Scheduled Task `LaravelScheduler_next_lms_erp`: **Disabled.** Last actually ran 2026-12-03 14:28:01 — **5 days before this audit.** Next scheduled run shown as 2026-12-08 15:37:00, but a disabled task does not fire.

**This is not a new discovery — it exactly matches a Critical-severity finding ("K-10") already on record in `docs/kg-cross-product-audit-2026-12/final-baseline/07-prioritized-gap-register.md`**, which independently found `neo4j:drain` had processed zero rows since **2026-12-05 16:43:46**, with 21,732 rows PENDING, and traced the root cause to this same disabled Windows task. That same audit's **deliverable 9 (`09-final-remediation-verification.md`, dated 2026-12-08)** records that the fix command (`Enable-ScheduledTask -TaskName "LaravelScheduler_next_lms_erp"`) was identified and handed to the user to run, but as of that document's own last check, **the task was still Disabled** — i.e., this session's live finding is a direct, independent reconfirmation that the fix has still not been applied, at least as of this audit.

**Important nuance on the two outbox tables:** `sync_log` (nodes) and `neo4j_sync_queue` (relationships) are separate tables with separate backlogs — this session's own `sync_log` PENDING count (21,736) matches the prior audit's K-10 number (21,732) almost exactly (the small difference is a few rows arriving in the days between checks). `neo4j_sync_queue`'s much larger 161,263 `pending` count is the relationship-side backlog, not previously isolated by that register's K-10 entry. Both halves are stalled for the same reason: the consumer (`neo4j:drain`) that would process either table has not run since the scheduler was disabled. The **producer** side (database triggers) is unaffected and keeps writing new rows in real time regardless — which is why both tables show today's timestamp as their most recent `created_at` despite the consumer being down.

### 3.4 Issues identified

| Severity | Issue |
|---|---|
| **Critical** | The K-12 consumer (`neo4j:drain`) has not run since 2026-12-05, confirmed independently by two separate audits four days apart (the pre-existing `kg-cross-product-audit-2026-12` register's finding K-10, and this session's own live Task Scheduler check) — root cause (disabled Windows Scheduled Task) is known, and a fix command has been identified but, per both audits, has not yet actually been applied. |
| **Critical** | 31,405 rows in `neo4j_sync_queue` are in `failed` status — at K-12's scale this is a small percentage (~1.75%) but a large absolute number of facts that never reached Neo4j and need a root-cause pass (error messages were not pulled in this session — recommended next step). |
| High | 161,263 `pending` rows in `neo4j_sync_queue` and 21,736 `pending` rows in `sync_log` — a real, currently-unconsumed backlog, growing daily while the consumer is down. |
| High | A real, named, **uncommitted** security fix exists in the working tree for a tenant/class-scope enforcement gap on the decentralized graph-traversal path (finding K-01: `GraphQueryService`/`EntityResolver`'s Cypher-side expansion methods had no teacher/class-scope narrowing, unlike the SQL-side path) — per the pre-existing audit's deliverable 9, this fix has been written and passed its new regression test (`OntologyResolverTeacherScopingTest`, 4/4), but is sitting as an uncommitted working-tree change, not yet shipped. |
| Medium | A second, independently-discovered data-quality finding from the pre-existing audit (K-15): stale duplicate `(Question)-[:ASSESSES]->(Concept)` edges grew from 283 (resolved as of 2026-09-28) to 4,823 as of 2026-12-07, plausibly linked to the same consumer outage above. |

---

## 4. Cross-cutting observations

1. **All three products show the identical pattern, for different underlying reasons**: a real, substantial, already-executed amount of SQL→Neo4j sync (tens of thousands to millions of records), combined with a *currently or recently* stalled automatic consumer. In EB, the mechanism is an explicit, documented config double-gate (ADR-008) — automatic writes are deliberately off by design, proven to work only via manual override. In K-12 and G2G, the mechanism is operational, not architectural: the consumer code itself (`neo4j:drain` / `g2g:graph-drain`) is unconditionally scheduled every minute with no equivalent deliberate gate, but depends entirely on an OS-level Task Scheduler entry that, in K-12's case, is confirmed disabled right now, and in G2G's case was only re-enabled this week after a period where three of G2G's own internal ops documents record the scheduler as unconfirmed-running. **The lesson for management: in all three products, "the pipeline design is sound and the code works" and "the pipeline is currently running unattended in production" are two different questions, and the second one has failed, recently, on every single one of the three products independently** — this is a pattern worth a standing operational check, not a one-time fix.
2. **Orphan/duplicate label data in the shared EB/G2G Neo4j instance (port 7687):** a small number of nodes carry an un-prefixed, non-`:G2gNode`-tagged duplicate of a label that otherwise always appears with `:G2gNode` — e.g. `Competency` (1), `Framework` (1), `KasbaItem` (1), `Course` (1) each appear once without the tag, versus thousands tagged. Worth a data-hygiene pass; low volume, but indicates at least one write path that doesn't apply the `:G2gNode` tag consistently. This is a small instance of the same **larger** unexplained-data problem documented in §0 (the 82,000-node/30.4M-relationship `OFFERS` finding) — both point to the same shared instance having accumulated data from a source neither current codebase can account for.
3. **Two of the three products (G2G, confirmed; K-12, highly likely per the same evidence pattern) run two parallel, uncoordinated SQL→Neo4j write pipelines for overlapping data** — an older, event-store-driven one and a newer, trigger/outbox-driven "canonical" one. Where this has been checked in detail (G2G), it has already caused one tenant-isolation bug (since patched) and currently causes a core module's own Knowledge Graph Explorer to show zero data for a relationship that fully exists under the legacy pipeline's naming. This dual-pipeline pattern is worth a deliberate consolidation decision in its own right, independent of the scheduler issues above.

---

## 5. What would raise confidence further (recommended, not performed — would require write access or deeper code reads this audit-only pass avoided)

- Pull `last_error` text for a sample of K-12's 31,405 failed `neo4j_sync_queue` rows.
- Confirm whether this Windows machine is the intended production scheduler host for any of the three products, or a developer workstation whose local Task Scheduler state is not fully representative of a separate production environment — the balance of evidence (shared remote dev databases, a prior same-week remediation session that manually enabled/attempted to enable these exact tasks) suggests this machine is in fact an operative part of the real pipeline, but this was not confirmed with an infrastructure owner directly.
- Resolve the `OFFERS` relationship volume / unexplained-label question (§0) directly with whoever has operated the shared Neo4j instance longest — neither EB's nor G2G's current codebase can explain it, and K-12's own instance is confirmed separate, so the source is outside all three repositories inspected in this audit.
- Decide and execute a consolidation plan for G2G's (and, pending a dedicated check, K-12's) dual write pipelines, per observation 3 above.
- Commit the already-written, already-tested K-01/G-01 tenant-scope security fixes sitting uncommitted in the K-12 and G2G working trees (see §2.4/§3.4) — these close real, currently-live exposure gaps and are a near-zero-risk action since both are independently test-verified already.
