# Knowledge Graph / Context Graph / RAG / Intelligence — Implementation Roadmap
### K-12 LMS+PAL · G2G ERP · Enterprise Brain

**Date:** 2026-12-08
**Basis:** every item below is derived directly from a finding documented in `MASTER_KG_CG_RAG_INTELLIGENCE_AUDIT.md` and `MASTER_KG_CG_SYNC_AUDIT.md`. Nothing here was executed by this audit — it is read-only, per the audit's own safety rules. Items marked **PENDING APPROVAL** require a human decision and/or write access this audit deliberately did not use.

---

## Phase 0 — Immediate (this week), operational, near-zero engineering risk

These are the highest-leverage items in this entire roadmap: in every case, the code is already correct; only an operational switch needs to be confirmed.

| # | Product | Action | Why it's safe | Owner needed |
|---|---|---|---|---|
| 1 | K-12 | Enable the Windows Scheduled Task `LaravelScheduler_next_lms_erp` (`Enable-ScheduledTask -TaskName "LaravelScheduler_next_lms_erp"`) | Confirmed disabled since before 2026-12-03 by two independent audits; the command itself only re-enables a pre-existing, previously-working task | Infrastructure/DevOps **PENDING APPROVAL** |
| 2 | K-12 | After enabling, verify `sync_log` and `neo4j_sync_queue` PENDING counts are shrinking (not just that the task "ran") | The task firing does not by itself prove the backlog is draining — confirm `DB::table('sync_log')->max('processed_at')` is advancing in real time | Whoever enables #1 |
| 3 | G2G | Confirm `LaravelScheduler_hp_erp` (recently re-enabled) stays enabled, and add a standing alert so a future silent disable is caught quickly | This exact failure mode (scheduler silently disabled) has now independently recurred on two of three products within one audit cycle | Infrastructure/DevOps |
| 4 | K-12, G2G | Commit and ship the already-written, already-tested tenant/class-scope security fixes (K-01 in K-12; G-01/G-10/G-11 in G2G) currently sitting uncommitted in both working trees | Both fixes passed fresh regression tests during this audit's own verification pass; this is a real, live scope-isolation gap being left open for no remaining reason | Engineering leads for both repos **PENDING APPROVAL** (code review/merge) |
| 5 | G2G | Re-run the 4 stuck backfill tables (`jobrole_competency_map`, `jobrole_task_competency_map`, `competency_kasba_rating`, `lms_course_enroll`) with active progress monitoring this time | The underlying tool (`g2g:graph-backfill`) is proven safe to re-run (MERGE-based, idempotent); the only failure mode found was an unmonitored process dying silently | Whoever owns G2G's graph backfill operations **PENDING APPROVAL** (executes a write) |
| 6 | G2G | Pull `last_error` samples for a batch of K-12's 31,405 `failed` `neo4j_sync_queue` rows and triage the root cause | Currently unexplained; needed before deciding whether these are retryable or need a data fix | Whoever has read access to the live K-12 database |

---

## Phase 1 — Short-term (next 2–4 weeks), data correctness and discoverability

| # | Product | Action | Why it matters | Dependency |
|---|---|---|---|---|
| 7 | G2G | Resolve the `:G2gNode`-tagging gap on the legacy `REQUIRES_SKILL` pipeline (87,804 rows under a legacy, untagged label the canonical Explorer's queries don't match) | A core "Capability Intelligence" use case (what skills does this job role need) currently shows **zero** results in the canonical Explorer despite the data existing | Decide: migrate the data to the canonical tag, or teach the Explorer's queries to also match the legacy label |
| 8 | G2G | Make a deliberate decision on the two parallel Neo4j write pipelines (legacy event-driven vs. canonical trigger/outbox) — consolidate, retire the legacy one, or formally document the coexistence rule | Currently an unreviewed latent-collision risk; has already caused one historical tenant-isolation bug | Engineering + architecture sign-off |
| 9 | K-12 | Re-run the stale-duplicate-edge cleanup for `(Question)-[:ASSESSES]->(Concept)` once Phase 0 item #1/#2 is confirmed resolved, and check whether the 17x growth (283→4,823) stops | Likely connected to the same consumer outage; worth confirming the link and the fix together | Depends on #1/#2 |
| 10 | Enterprise Brain | Assign an owner and a review cadence for the 73 pending cross-product identity match proposals | Currently zero confirmed; the entire K-12 leg of the cross-product Person Profile feature is inert until this queue is worked | A named human reviewer with context on both HR/student records |
| 11 | Enterprise Brain | Improve discoverability of the cross-product Person Profile screen: add a search/autocomplete entry point (replacing the current raw-numeric-ID text box), and reconsider its admin-only role gating once #10 has real confirmed data to show | Currently a real, working feature that in practice almost nobody will ever find or use | Depends on #10 for the data to be worth surfacing more broadly |
| 12 | G2G | Decide whether to build the "Knowledge & RAG" standalone capability (currently a menu entry leading to a blank description page) or remove it from the capability menu until it's ready | An advertised capability that does nothing when opened is a worse user experience than not advertising it yet | Product decision, not an engineering blocker |

---

## Phase 2 — Medium-term (1–3 months), cross-product integration

This is the single largest body of remaining work identified across all three products, and the one area every product's own internal documentation already describes as not yet done.

| # | Scope | Action | Current state |
|---|---|---|---|
| 13 | G2G ↔ Enterprise Brain | Execute the already-built `g2g:eb-crossref-sync --execute` for the first time, under supervision, and verify the resulting cross-reference nodes appear correctly in G2G's graph | Code, checkpoint table, and a real, rights-gated menu entry all exist; the checkpoint table has zero rows — this has never actually been run **PENDING APPROVAL** (executes a write) |
| 14 | Cross-product data governance | Investigate the ~82,000 nodes / 30.4 million `OFFERS` relationships on the shared EB/G2G Neo4j instance that neither product's current codebase creates | Requires access to historical infrastructure records, or a conversation with whoever has operated this Neo4j instance the longest — this cannot be resolved from either application's own repository |
| 15 | Enterprise Brain | Decide on a path and timeline to flip `GRAPH_DRIVER` from MySQL to Neo4j as the active read source, now that the Neo4j adapter and sync pipeline are both proven to work | A deliberate, staged decision (ADR-008 names this "out of v1," not "never") — recommend a plan with a defined trigger condition (e.g., scale, feature need) rather than leaving it indefinitely dormant |
| 16 | All three | Design the actual shared write/query contract that would let one product's graph contribute to or read from another's — today, each product has built its own real GraphRAG/recommendation engine independently (explicitly as parity builds, not shared code), with no shared layer | This is genuinely unstarted design work, not a remediation of something broken — budget it as a new initiative |

---

## Phase 3 — Longer-term / strategic

| # | Theme | Recommendation |
|---|---|---|
| 17 | Predictive intelligence | None of the three products currently has a genuinely forward-looking forecasting model (all "predictive"-labeled capabilities found are backward-looking trend/risk scoring). If true forecasting is a business priority, this is new model-building work, not a fix to something already built. |
| 18 | Agentic intelligence | None of the three products has built autonomous, LLM-driven multi-step agency — every "agent" capability found is either rule-based automation or a single, governed, human-approved tool call. If genuinely autonomous agentic AI is a strategic goal, scope it as new work, and decide deliberately how much autonomy to grant (Enterprise Brain's own `RecommendVerb` governance model — cost-gating, evidence-grounding, human approval before any consequential action — is a strong template to extend rather than start from scratch). |
| 19 | Vector search | None of the three products uses a vector database; all "semantic" retrieval today is either graph traversal or plain-cosine-similarity over a JSON column (Enterprise Brain) or FULLTEXT search (G2G). This is a deliberate, stated architectural choice at this stage, not an oversight — revisit only if retrieval quality at scale becomes a measured problem. |
| 20 | Operational monitoring | Given that the exact same failure mode (a disabled/unconfirmed scheduler silently halting graph sync) was found independently on all three products within one week, recommend a standing, automated alert (e.g., "oldest PENDING outbox row older than N minutes") on all three products — Enterprise Brain's own depth+age alerting closure (already built, scheduled every 5 minutes) is a good template to replicate on the other two. |

---

## How to read "PENDING APPROVAL" in this document

Every item marked **PENDING APPROVAL** is something this audit identified and recommends, but deliberately did not execute, per its own read-only, audit-only scope. Each needs an explicit human decision before any action is taken — this roadmap is the proposal, not the authorization.
