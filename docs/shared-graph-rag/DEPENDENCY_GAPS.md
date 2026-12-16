# Dependency Gaps

Honest statuses only — nothing here is marked COMPLETE without code, test, or API evidence.

## Carried over from the existing audits (not addressed by this initiative)

| Gap | Product | Status | Why not addressed here |
|---|---|---|---|
| SQL→Neo4j sync scheduler disabled/unconfirmed | K-12, G2G, EB | **NOT ADDRESSED** | Operational fix tracked in the existing `docs/master-kg-audit/MASTER_KG_CG_IMPLEMENTATION_ROADMAP.md` Phase 0; out of scope for an evidence-contract initiative |
| Dual, uncoordinated Neo4j write pipelines | G2G | **NOT ADDRESSED** | Pre-existing architectural risk, tracked separately; this initiative reads through `GraphRagRetriever`/`DocumentSearchService`, not the write pipelines |
| ~82,000 unexplained nodes on the shared EB/G2G Neo4j instance | EB, G2G | **NOT ADDRESSED** | Requires the Neo4j instance's own operator; neither product's codebase can resolve it |
| Enterprise Brain's live KG read source is MySQL, not Neo4j | EB | **NOT ADDRESSED** | A deliberate v1 decision (ADR-008); this initiative's `EvidenceOrchestrator` reads through `GraphQueryPort`, so it would pick up a future flip to Neo4j automatically, without its own changes |

## New gaps this initiative's own audit surfaced

| Gap | Product | Status | Detail |
|---|---|---|---|
| Enterprise Brain's Layer B AI capabilities (8 of 10) silently ignore admin-configured provider/model | EB | **NOT ADDRESSED** | Pre-existing; `AiModuleRegistry`'s own docblock already names this. `EvidenceCitationBuilder` is generation-layer-agnostic by construction, so it is unaffected either way, but the underlying inconsistency remains |
| G2G's Competency/Mobility narrative endpoints have no grounding guardrail today | G2G | **DESIGNED, NOT IMPLEMENTED** | Addressed by the planned `NarrativeGroundedClaims` class (Phase C, not yet built) |
| G2G's primary end-user chatbot (`/api/ai/chat`) never touches any endpoint this initiative can reach | G2G | **NOT AVAILABLE, BY DESIGN** | It is a Next.js-only route with its own direct Gemini key; G2G's own code (`g2g-chat-engine.ts`) already defers integrating it as "a migration to make once this side is proven" — this initiative does not attempt that migration |
| K-12/G2G's own `GroundedClaims`/`AskJudge`-equivalent line-level behavior | K-12, G2G | **NOT INDEPENDENTLY VERIFIED** | Read via source, not exercised against a live test in this session (no write access exercised in those repos yet — Phases B/C are design-only) |
| Phase D cross-product bridges (EB's 73 unconfirmed identity proposals, G2G's never-executed `eb-crossref-sync`, K-12's blocked `G2GCompetencyGraphClient`) | all three | **BLOCKED / NOT EXECUTED** | Pre-existing, documented in the master audit; explicitly deferred — this initiative does not activate any of them |
| K-12 and G2G have no implementation of the Shared Evidence Contract itself to test against | K-12, G2G | **NOT IMPLEMENTED — REPOS OUT OF REACH** | Both products' own repos (`next_lms_erp`, `hp_erp`) are not present in this working tree, so "test one K-12 learning insight, one G2G competency query" (the master prompt's Phase 6 §5) cannot be exercised from here. Only Enterprise Brain's own organizational-query path is implemented and tested end to end — see `tests/Feature/EbOrganizationalQueryEndToEndTest.php`; K-12/G2G's equivalents remain design-only, per `PHASE_2_SHARED_ARCHITECTURE_DESIGN.md` and `API_EXAMPLES.md`'s own "K-12 / G2G: Not implemented" section |

## What is genuinely COMPLETE

- Enterprise Brain's shared Evidence Contract (`RagEvidenceItem`/`RagEvidenceContract`/`RagEvidenceResult`/`RagEvidenceConflict`), `EvidenceOrchestrator`, `EvidenceCitationBuilder`, and their wiring into `KnowledgeAskController` and `AiController::summarizeEvidence()` — implemented, tested, passing. See `IMPLEMENTATION_REPORT.md` and `TEST_RESULTS.md`.
- The Shared Context Graph (`App\Domain\SharedContext`) fail-closed authorization step in front of `EvidenceOrchestrator`/`KnowledgeAskController` — implemented, tested, passing. See `tests/Feature/SharedContext/` and `tests/Feature/KnowledgeAskSharedContextTest.php`.
- A lightweight role-category evidence gate (`EvidenceAccessGate`) and trim-and-answer retrieval/token/wall-clock budget enforcement (`EvidenceBudget`/`EvidenceBudgetEnforcer`), wired into `EvidenceOrchestrator` and `KnowledgeAskController`, with `RagEvidenceItem::graphPath` now populated for `graph_fact` items — implemented, tested, passing. See the extended `EvidenceOrchestratorTest.php`, `EvidenceBudgetEnforcerTest.php`, and `EbOrganizationalQueryEndToEndTest.php`.
