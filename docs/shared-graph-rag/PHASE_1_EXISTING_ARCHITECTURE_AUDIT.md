# Phase 1 — Existing Architecture Audit

### K-12 LMS+PAL · G2G ERP · Enterprise Brain

**Status of this document: COMPLETE, by consolidation.** This is not a fresh ground-up audit. A fresh audit was not needed: an extremely thorough one already existed, dated two days before this initiative started, independently corroborated across three separate audit efforts. This document consolidates and cites that existing work, and adds the one real gap it left — the AI Provider Control Layer, across all three products — audited fresh in this session.

---

## 1. What already existed, and where

| Audit | Location | Scope | Date |
|---|---|---|---|
| Master KG/CG/RAG audit | `hpbrain_backend/docs/master-kg-audit/` (7 files: `MASTER_KG_CG_RAG_INTELLIGENCE_AUDIT.md`, `MASTER_KG_CG_SYNC_AUDIT.md`, `MASTER_KG_CG_MODULE_MATRIX.xlsx`, `MASTER_KG_CG_SENIOR_MANAGEMENT_REPORT.md`, `MASTER_KG_CG_IMPLEMENTATION_ROADMAP.md`, plus two `.docx` deliverables) | Centralized/decentralized KG, Context Graph, RAG/GraphRAG, Graph Intelligence, SQL→Neo4j sync, cross-product integration — all three products, with live Neo4j/MySQL data verification | 2026-12-08 |
| K-12/G2G cross-product audit | `next_lms_erp/docs/kg-cross-product-audit-2026-12/` (17 files, including a `final-baseline/` sub-series of 9) | Independent, two-day audit of the same KG/sync topic for K-12 and G2G, with its own gap register (G-01..G-14, K-01..K-15) | 2026-12-07/08 |
| K-12 Context Graph initiative | `next_lms_erp/docs/context-graph/` (18 files) | Context Graph implementation across all three products, including the explicit architectural decision this plan follows (§3 below) | 2026-12-07/08 |
| G2G's own KG architecture doc | `hp_erp/docs/knowledge-graph-architecture-and-model.md` + `knowledge-graph-eb-*` ops docs | G2G's KG schema, and the one real EB→G2G cross-reference bridge that exists | — |
| K-12's EB integration feasibility study | `lms_k12/docs/enterprise-brain/INTEGRATION_AUDIT.md` | A *different* proposal (porting EB's domain model natively into K-12) — superseded by this initiative's direction, never executed | 2026-09-09 |

These are read in full in this session and are treated as primary sources. Nothing in them is restated at length here; only what is load-bearing for this initiative's design is pulled forward in §2-4.

## 2. Headline findings carried forward from the existing audits

1. **All three products have substantial, real, independently-built Knowledge Graph, Context Graph, and GraphRAG capability.** This is not an "AI-washed" product — the Cypher/SQL is real, tenant scoping is enforced, and every GraphRAG pipeline found separates retrieval from generation and fails honestly rather than hallucinating.
2. **No vector database exists anywhere in any of the three products.** K-12 and G2G's retrieval is pure graph traversal + SQL (K-12) or FULLTEXT (G2G); Enterprise Brain's retrieval is JSON-column cosine similarity (no vector store), an explicit v1 architecture decision in all three, not an oversight.
3. **The SQL→Neo4j sync pipeline's code is sound in all three products; its automatic execution was found stopped or never-confirmed-running on all three, independently, within the same audit week.** (K-12: scheduler disabled since 2026-12-05; G2G: scheduler re-enabled only that week; EB: no scheduled task exists on this machine at all, by design — ADR-008.) This is an operational gap, not an architectural one, and is **out of scope for this initiative** (tracked separately in the existing roadmap's Phase 0).
4. **The one genuine, confirmed gap across all three products is the "shared across products" layer.** Each product's own internal documentation says this plainly. This is the gap this initiative's Phase 2 design (see `PHASE_2_SHARED_ARCHITECTURE_DESIGN.md`) addresses.
5. **~82,000 nodes / 30.4M relationships on the shared EB/G2G Neo4j instance are unexplained by either product's current codebase.** Flagged by the existing audit as an open question for whoever operates that Neo4j instance — out of scope for this initiative.

## 3. The decision this initiative follows, found already made

`next_lms_erp/docs/context-graph/CONTEXT_LAYER_DESIGN.md` and `SHARED_CONTEXT_MODEL.md` (read in full) state explicitly:

> "No new cross-product network service is proposed — the master prompt's own rule against that is honored by construction: each product implements the contract in-process, in its own codebase, over its own existing services... no network boundary, no shared package across repos."

This was already built once, for Context Graph (`ContextAssemblyContract::assemble()`). This initiative extends the same pattern to the broader Evidence Contract (graph facts + document chunks + citations), rather than building the network API a generic master prompt might otherwise suggest. See `PHASE_2_SHARED_ARCHITECTURE_DESIGN.md` for the full reasoning and the resulting design.

## 4. AI Provider Control Layer — the one gap not covered by the existing audits (fresh, this session)

The existing audits covered KG/CG/RAG in depth but did not separately audit the AI provider abstraction, model routing, prompt management, token/timeout/retry handling, or citation mechanisms, for any of the three products. That gap is closed here.

### 4.1 Enterprise Brain

- **Two parallel provider abstractions coexist**: Layer A (`AiGateway`, `app/Domain/Ai/*`, providers for anthropic/gemini/deepseek/null, logs to `hpbrain_ai_executions`) and Layer B (`AiModelClient`/`AiConfigurationResolver`, `app/Domain/AiIntelligence/*`, 7 providers via `ProviderCatalog`, per-tenant/per-capability/per-module overrides, logs to `hpbrain_ai_usage_events`). Active default: DeepSeek (`deepseek-v4-flash`).
- Of 10 "capabilities" Layer B's admin UI lets you configure, only 2 (`conversational_ai`, `evaluation_ai`) are actually wired to honor that configuration at runtime — the other 8 still run through Layer A regardless of what's saved in the admin screen.
- No streaming anywhere, deliberately. No real token-counting library; budgets are turn-count/doc-count caps. Timeouts exist per provider (30-45s default); no retry/backoff for AI calls specifically.
- **Three different citation mechanisms existed before this initiative**: `KnowledgeAskController::sources()` (listed everything retrieved), `AiController::summarizeEvidence()` (intersected claimed refs against supplied ones, but fell back to "cite everything" on a bad intersection — the one real bug), and the already-strict, previously-unused-for-this-purpose `GroundedClaims`. Phase A of this initiative (see implementation report) unifies these onto `GroundedClaims` via a new `EvidenceCitationBuilder`.

### 4.2 K-12 LMS+PAL

- **One formal abstraction plus an unquantified legacy bypass**: `ModelClient` interface (4 provider clients) resolved via `AiModelClientFactory`/`AiConfigurationResolver`. But 15+ services (`Homework\GeminiClient`, `DeepSeekAssessmentService`, `ClaudeQuestionClient`, etc.) call a provider directly, bypassing this entirely. Active default: Gemini.
- **Real retry/backoff and a real circuit breaker exist here, unlike the other two products**: `config/ai_queue.php`'s exponential backoff plus `ProviderGovernor`.
- **Real SSE streaming is implemented and wired end-to-end** — `ModelClient::stream()`, genuine chunked parsing, `AskController::stream()`, a documented pure-proxy Next.js route.
- **K-12 already has its own strict grounding guardrail**: `App\Domain\Governance\GroundedClaims` — functionally equivalent to, arguably more complete than, Enterprise Brain's class of the same name (it additionally checks `sub_institute_id` scope and a `verified` flag, and excludes generated evidence from citability). This is the mechanism this initiative's Phase B reuses — no new citation code for K-12.

### 4.3 G2G ERP

- **Two abstraction layers, the newer explicitly built to replace the older — but the older is still the dominant live path.** Legacy `App\Services\DeepSeekService` (real token accounting, live vendor-balance-floor guard) is still directly injected into 20+ controllers including `CompetencyGapController`, `DevelopmentPlanController`, `MobilityJobController`, `SkillDevelopmentController`.
- **Real pre-call token-quota enforcement exists** (`AiUsageMeter::guard()`) — stronger than EB's caps, but only on the `AiModelClient` path; the legacy path has no equivalent.
- **No streaming** (matching EB, by explicit design). **No circuit breaker** (unlike K-12) — retry is credential-rotation-based, not time-delayed backoff.
- **`AskJudge`/`AskVerdict` is G2G's own strict grounding guardrail** — same philosophy as `GroundedClaims` — but scoped *only* to the CRM "Ask" chat feature. The Competency/Mobility narrative endpoints this initiative's Phase C touches have **no equivalent guardrail today** — a confirmed, real gap, addressed by a new, narrowly-scoped `NarrativeGroundedClaims` class in Phase C (see design doc §3).
- **Two separate, concurrently-live chat surfaces on the frontend**: the primary end-user chatbot (`/api/ai/chat`, Next.js-only, its own direct Gemini key, never touches Laravel) and the admin "AI Stack" console (calls Laravel). Only the latter, plus the named narrative controllers, is in scope for Phase C — the primary chatbot is a documented dependency gap (see `DEPENDENCY_GAPS.md`), not silently covered.

### 4.4 Cross-cutting

Every product keeps its own `ai_audit_logs`/`hpbrain_ai_audit_logs` table with a confirmed-identical column set. G2G's own usage-table migration docblock records that an earlier attempt to read Enterprise Brain's `hpbrain_ai_executions` from G2G produced a false "zero spend" report, and that G2G's layer now meters into a table it owns — independent, first-hand corroboration (from a different engineering team, found in their own code) for this initiative's own no-shared-table, no-network-service design.

## 5. What this audit explicitly does not re-litigate

Per the existing audits' own roadmap, these are tracked separately and are **not** addressed by this initiative:

- Re-enabling the K-12/G2G SQL→Neo4j schedulers (operational fix, Phase 0 of the existing roadmap).
- Resolving G2G's dual Neo4j write-pipeline conflict (`Neo4jProjector` vs `G2gGraphProjector`).
- Investigating the unexplained ~82,000 nodes on the shared EB/G2G Neo4j instance.
- Flipping Enterprise Brain's `GRAPH_DRIVER` from MySQL to Neo4j as the live read source.
- Building predictive/forecasting intelligence (confirmed absent in all three; not requested by this initiative).
