# Enterprise Brain — Knowledge Graph Engine Verification (live re-check)

**Date:** 2026-12-25
**Scope:** Enterprise Brain only (`hpbrain_backend` + `hp-enterprise-brain`). Not K-12, not G2G.
**Method:** Live, read-only verification — real Cypher/SQL queries against the actual dev databases, real PHPUnit test runs (not inferred counts), and live code tracing. No code, config, or data was changed. This supersedes the 2026-12-24 `Neo4j_Knowledge_Graph_Program_Report.docx` and re-confirms/corrects the 2026-12-08 `docs/master-kg-audit/*` audit where things have changed since.

---

## Headline verdict (read this first)

1. **The single biggest open risk from the 2026-12-08 audit is resolved, but it surfaced a real, live bug instead.** EB's Neo4j connection (`.env` `NEO4J_URI=bolt://dev.triz.co.in:7689`, `GRAPH_DRIVER=neo4j`, `GRAPH_NEO4J_WRITES_ENABLED=true` — both gates now open, a change since Dec 8) is **not** pointed at K-12's stale migration dump as the old audit worried — port 7687 (the old shared instance) is now unreachable entirely, and 7689 holds genuine, live, multi-tenant EB data (`Evidence`, `Signal`, `Case`, `Recommendation`, `Decision`, `Hypothesis`, etc., tenant IDs including EB's real tenant `1000010`, sourced from real ERP tables).
2. **But only the "intelligence family" of EB's graph vocabulary ever got synced to Neo4j — zero `Person`, `Department`, or `Organization` nodes exist there.** Since `GRAPH_DRIVER=neo4j` is the live, active read driver, **Engine 1 (Shared Context Graph)'s entity-grounded path is broken for every tenant right now** — any real user who opens AI Assistant and clicks a Person/Organization/Department search result gets a `not_found` rejection. This was proven live (not inferred): overriding the driver to `mysql` for the same tenant/person returns a fully correct result. The code is right; the data behind the active driver is incomplete.
3. **None of this is visible to the test suite.** `phpunit.xml` forces `GRAPH_DRIVER=mysql` for the entire run, so there is zero automated coverage of the Neo4j-backed path — the gap is only visible by hand, which is how this check found it.
4. **Engine 2's "never tested against a real AI" framing is accurate and goes further than the status report said**: of its 8 narrative/briefing endpoints, 5 have **zero real calls, ever** (per the live `hpbrain_ai_executions` ledger) — including 3 endpoints with a live, clickable screen today (Executive Dashboard, Organizational Knowledge, Decision Analytics). `AI_PROVIDER=deepseek` is genuinely configured with a real key, but `phpunit.xml` forces `AI_PROVIDER=""` for every test, so there is no automated protection on the real-call path either.
5. **Good news on two previously-flagged "zero rows, ever" gaps — both are now resolved by real, organic activity today**: Engine 5's `relationship_recommendations` table has 2 real rows from a genuine K-12 cross-product call; Engine 6's governance persistence bug (`GraphGovernanceRepositoryInterface` never bound) is fixed, committed, merged to `main`, and independently re-proven live — though it has zero real production rows yet and zero committed regression test that would catch the bug coming back.
6. **Sync is healthy in throughput (0 failed, 79,394 sent) but still not running unattended.** Both of EB's own Windows Scheduled Tasks exist but are **Disabled**; today's activity came from a manual run. 363 relationship rows (`has_capability`/`filed_under`/`authored_by`) have been stuck `PENDING` since 2026-12-05 — plausibly the same structural gap behind finding #2 above.

---

## Phase 0 — Neo4j target, in detail

| Port | Role (per Dec-8 audit) | Live now | Evidence |
|---|---|---|---|
| 7687 | EB/G2G shared live instance | **Unreachable** (TCP refused) | `Test-NetConnection` fails; Laudis client throws `Cannot connect to any server` |
| 7688 | K-12's own live instance | Live, growing | 1,630,236 nodes now vs. 1,609,787 on Dec 8 |
| 7689 | K-12's one-time stale migration dump (Dec 8) | **Now holds real EB data** | 52,670 nodes: `Evidence`(25,953), `Signal`(25,786), `Capability`, `Case`, `Recommendation`, `Decision`, `Hypothesis`, `CapabilityProficiency`, `ImportJob`, `EsoExecution`, `Learning`, `Outcome`, `EsoDefinition`, `Risk`, `KnowledgeAsset`, `Policy`, `CapabilityTask`, `Student`(1), `Role`(1). Zero K-12 labels (`Question`/`StuDetail`/`Content`/`Topic`/etc.), zero `G2gNode` tags. Real tenant IDs on `Evidence` nodes incl. `1000010` (EB's live tenant), `source: erp.hrms_departments` |

**Zero `Organization` or `Department` labeled nodes exist at 7689** despite both being in EB's declared 14-label `GraphVocabulary`. This is the direct cause of finding #2 above.

---

## Sync pipeline — live health

- `hpbrain_kg_graph_outbox`: **79,394 SENT, 363 PENDING, 0 FAILED.**
- All 363 PENDING rows are relationships only: `has_capability` (351), `filed_under` (6), `authored_by` (6) — oldest since **2026-12-05** (20 days).
- Most recent `created_date`/`updated_date`: today (04:34 / 06:54) — someone ran the drain manually again today; it is not running on a schedule.
- Windows Scheduled Tasks found: `HPBrain_Laravel_Scheduler`, `LaravelScheduler_hpbrain_backend` — both exist, **both Disabled**. (G2G's and K-12's scheduler tasks are also currently Disabled — a regression from Dec 8, when they were at least partially enabled; out of scope here but worth knowing.)
- Fresh `graph:quality-evaluate` run (today): `sync.outbox_failed_rate=0`, `sync.outbox_missing_endpoint_rate=0`, `sync.live_drain_health=NOT_MEASURABLE` (can only be measured once the *scheduled*, not manual, process is confirmed running). No regressions vs. baseline.

---

## Per-engine findings (real test runs, this session)

| # | Engine | Tests run just now | Frontend wiring | Data authenticity |
|---|---|---|---|---|
| 1 | Shared Context Graph | **92/92 passed** (472 assertions) | Sidebar → Knowledge → AI Assistant; only path calling it | Sparse path: real. **Entity-grounded path (Person/Org/Department): broken live** — zero matching Neo4j nodes under the active driver |
| 2 | Shared Graph RAG | **41/41 passed** (210 assertions) across all 8 narrative endpoints | 4 of 8 endpoints wired (Executive Dashboard, Decision Analytics, Organizational Knowledge, Memory detail); `operational_graph_briefing`, `capability_graph_narrative`, `entity_intelligence_narrative`, `workspace_graph_narrative` have **no frontend caller** | 5 of 8 endpoints have **zero real AI calls ever** (incl. 3 live screens); 1 has a single dev tinker-check row; 2 (no frontend) have real manual-verification calls only. Every test runs with `AI_PROVIDER=""` forced — no automated coverage of a real call anywhere |
| 3 | Evaluation & Integration | `graphrag:evaluate`/`graphrag:benchmark`: **2/2 passed**. `graph-health:evaluate`, `graph:enrich-evaluate`, `graph:quality-evaluate` command wrapper: **zero tests found** | None by design — confirmed, zero hits in frontend | N/A — CLI-only, deterministic harnesses by design |
| 4 | KG Enrichment Engine | **35/35 passed** (145 assertions) | Sidebar → Knowledge → Enrichment Review, real approve/reject | 3 real live rows (`auto_accepted`, confidence 0.72–0.89) from genuine cross-product verification traffic today; human-review queue correctly empty (no sub-threshold candidate has occurred yet) |
| 5 | Relationship Discovery & Analytics | **33 passed, 2 skipped** (environment-gated live-Neo4j tests, not failures) | Sidebar → Knowledge → Relationship Discovery | **Previously "zero rows, ever" — now resolved**: 2 real rows today, genuine K-12 cross-product `common_neighbor` discovery, both still `PENDING_APPROVAL` (nobody has approved/rejected a real one yet) |
| 6 | KG Health Monitoring | **13/13 passed** (68 assertions) | Sidebar → Knowledge → Health Monitoring | DI binding fix (`GraphGovernanceRepositoryInterface` → `EloquentGraphGovernanceRepository`) confirmed **committed, merged to `main`** (`10ba9fe`, ancestor of `origin/main`), and independently **re-proven live** via a fresh container-resolution simulation reproducing the exact original bug shape. **Zero real production proposal rows yet**; **no committed test exercises the container binding** — a regression here would currently go uncaught |
| 7 | Graph Reasoning + Findings (half 1) | **34/34 passed** (154 assertions) | Sidebar group "Intelligence Loop" → Graph Reasoning, Findings — genuinely the best-wired engine, no URL needed | 7 real findings for tenant `1000010`, **all HYPOTHESIS** — zero VALIDATED_FACT, zero PREDICTION produced on real data yet. Classification logic is correct; only one of three branches is exercised in practice |
| 7 | Seven-verb foundation / "Unified Inference Engine" (half 2) | COACH: **26/26 passed**; EXPLAIN/ASSESS/EVALUATE/RECOMMEND: tests pass but have no caller | **COACH is live-wired** via `ConversationController`→AI Assistant chat (a correction to the "zero production caller" framing). EXPLAIN/ASSESS/EVALUATE/RECOMMEND genuinely have zero frontend callers (`reasoning-engine.ts` is dead end-to-end). SIMULATE/EXECUTE don't exist as classes (EXECUTE deliberately dark in v1; SIMULATE simply unbuilt) | COACH: real, live. The other 4 verbs: backend-only, unproven in production |
| 8 | Graph Intelligence Evaluation | **12/12 passed** (43 assertions) | None by design — confirmed | Baseline file is git-committed and matches HEAD; isolation/contract suite 28/28 (100%) passing; numbers sanity-checked directly against live tables |

---

## List A — Properly done (implemented, tested with real numbers, wired, running on real data)

- Engine 1's sparse/identity-only Context Graph path (92/92 tests; real live verification).
- Engine 2's evidence-retrieval and honest-refusal contract (`narrateFromDocuments`) — correctly refuses to fabricate when ungrounded; that contract itself is sound and tested.
- Engine 3's `graphrag:evaluate`/`graphrag:benchmark` — tested, passing, correctly CLI-only.
- Engine 4 — Enrichment Engine: full pipeline, real live quarantine rows, cross-product bridge, sidebar-wired (35/35 tests).
- Engine 5 — Relationship Discovery & Analytics: real live recommendation rows from genuine K-12 activity, sidebar-wired (33/33 + 2 environment-gated skips).
- Engine 6 — Health Monitoring: governance persistence fix is real, committed, merged, independently re-proven live (13/13 tests).
- Engine 7 — Graph Reasoning + Findings: best-wired engine in EB, real findings on real tenant data (34/34 tests).
- Engine 7 — COACH verb: live-wired through AI Assistant chat (26/26 tests) — a genuine, previously-unrecognized working piece of the seven-verb foundation.
- Engine 8 — Quality Evaluation: committed baseline, 28/28 isolation cases, numbers cross-checked against live tables (12/12 tests).
- The sync outbox mechanism itself (claim/stale-recovery/retry pattern): 0 failed, 79,394 sent — proven at scale.
- Phase 0's core risk: EB's Neo4j target is genuine, live, multi-tenant EB data — not a foreign stale dump.

## List B — Remaining / incomplete (real, named gaps)

1. **Engine 1 — entity-grounded Context Graph is broken live**: zero `Person`/`Department`/`Organization` nodes under the active `GRAPH_DRIVER=neo4j`. Every AI Assistant user who clicks such a search result gets `not_found` today.
2. **Engine 2 — 5 of 8 narrative endpoints have never produced a real AI-backed answer**, including 3 with a live screen today (`executive_graph_briefing`, `organization_graph_briefing`, `risk_graph_narrative` have exactly 1/0/0 real calls respectively — see table above for the full breakdown). No CI coverage of the real-call path exists at all (`AI_PROVIDER=""` forced in tests).
3. **Engine 2 — `operational_graph_briefing` has no frontend caller**, directly contradicting a code comment (`moduleGraphScope.ts`) that claims Operations/Command Center already reads it.
4. **Engine 3 — 3 of 5 evaluation CLI commands have zero test coverage** (`graph-health:evaluate`, `graph:enrich-evaluate`, the `graph:quality-evaluate` console wrapper) — could silently break with no one noticing.
5. **Engine 5 — both live recommendation rows are still `PENDING_APPROVAL`**: the approve/reject path is tested but has never been exercised by a real decision yet.
6. **Engine 6 — no committed regression test actually exercises the container-level DI binding** that was just fixed; a future refactor could silently reintroduce the original bug with nothing catching it. Also zero real production proposal rows yet, and no GET route to list/restore proposals (frontend tracks them client-side only, per its own docblock — lost on reload).
7. **Engine 7 — only HYPOTHESIS has ever been produced on real data**; VALIDATED_FACT and PREDICTION are implemented but unproven in practice for the live tenant.
8. **Sync — both EB Windows Scheduled Tasks exist but are Disabled**; the 363-row relationship backlog has been stuck since 2026-12-05 with no automatic drain.

## List C — Correctly absent, not needed (deliberate design, confirmed)

- Engine 3 (Evaluation & Integration) — no frontend screen anywhere; CLI/CI tool by design, confirmed via exhaustive grep.
- Engine 8 (Graph Intelligence Evaluation) — no frontend screen anywhere; ops/CLI tool by design, confirmed.
- Engine 7's EXECUTE verb — deliberately gated dark for v1 (`Verb::isDark()`), a documented decision, not a gap.

## List D — Missing and needed (real gaps worth adding)

1. **A real Neo4j sync path for the `Person`/`Department`/`Organization` family** — this directly unblocks Engine 1's entity-grounded Context Graph. Until it exists, the safer interim fix is reverting `GRAPH_DRIVER` to `mysql` (proven correct for this same data) rather than leaving the live Neo4j path silently broken.
2. **A container-resolved regression test for Engine 6's governance DI binding**, so this specific class of bug (binding silently removed) is caught automatically rather than requiring another manual audit to notice.
3. **A GET endpoint (+ frontend wiring) to list/restore Engine 6's health proposals**, so a proposal survives a page reload instead of living only in client-side state.
4. **Test coverage for Engine 3's 3 untested CLI commands** (`graph-health:evaluate`, `graph:enrich-evaluate`, `graph:quality-evaluate`).
5. **Either wire up or deliberately retire** Engine 2's 3 frontend-orphaned narrative endpoints (`capability_graph_narrative`, `entity_intelligence_narrative`, `workspace_graph_narrative`) and Engine 7's 4 frontend-orphaned verbs (EXPLAIN/ASSESS/EVALUATE/RECOMMEND) plus the dead `reasoning-engine.ts` client file — leaving them in limbo risks future confusion about what's actually live.
6. **At least one automated test that exercises Engine 2's real-call path** (even against a cheap/mocked-but-realistic provider response) — today the entire suite forces `AI_PROVIDER=""`, so a break in the DeepSeek integration itself would be invisible until a human manually hits an endpoint.
7. **An enabled, monitored scheduled task for `hpbrain_backend`'s own sync pipeline** (both existing tasks are currently Disabled) — plus an age/backlog alert on the outbox (oldest-PENDING-row-age), as the 2026-12-08 roadmap doc already recommended.
8. **Correct the false `moduleGraphScope.ts` comment** claiming Operations/Command Center already reads `operational_graph_briefing` — either make it true or fix the comment.

---

## Carried-forward open items (out of scope for this EB-only pass, noted for completeness)

- The ~82,000 unexplained nodes / 30.4M `OFFERS` relationships previously found on the old shared port-7687 instance are now moot for EB specifically since that instance is unreachable — but the underlying question (where did that data come from) was never resolved and may still matter for G2G.
- G2G's and K-12's own scheduled tasks are also currently Disabled — not investigated further here since it's outside EB's scope, but flagged since it changed since Dec 8.

All numbers above came from live queries and test runs executed on 2026-12-25, not from static reading or prior reports.
