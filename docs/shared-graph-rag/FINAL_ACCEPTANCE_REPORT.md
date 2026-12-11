# Final Acceptance Report

### Shared Evidence Contract for Graph RAG — K-12 LMS+PAL · G2G ERP · Enterprise Brain

## Independent verification findings (both resolved)

Two issues surfaced during independent verification, requested and run before this report was finalized. Neither remains open.

**1. A real correctness bug in the code.** `EvidenceOrchestrator::mapDocument()` trusted a document/memory-retrieval lookup by row id alone. Because `GraphVocabulary::LABEL_FAMILY` genuinely places `Learning` and `KnowledgeAsset` in the intelligence family, a `hpbrain_learnings`/`hpbrain_knowledge_assets` row that is *also* a graph node could be silently dropped by deduplication or mislabeled as `organizational_memory` with a false `retrievalMethod`, instead of surviving as its own, correctly-tagged `graph_fact` item. The fix — gating that lookup on the item's own `$originalType` actually being one of `RetrievalService`'s own type labels — is implemented, covered by 3 new permanent regression tests, and reconfirmed against fresh real-data verification (not synthetic, not production). Full detail: `IMPLEMENTATION_REPORT.md`, `TEST_RESULTS.md`.

**2. An unrelated environment issue in this shared machine, not in the code.** Re-running the full suite to confirm fix #1 produced unstable failure counts (14, then 64) on identical code — traced to this environment's `.env` having `GRAPH_DRIVER=neo4j`, set externally and mid-session (confirmed by file timestamp; never touched by this work), combined with `phpunit.xml` blanking Neo4j credentials but not the driver selection itself. This broke every graph-touching test, including ones with no relationship to this initiative, reproducible in total isolation — conclusive proof it was not fix #1. The approved remedy was a single test-configuration line, `<env name="GRAPH_DRIVER" value="mysql"/>` added to `phpunit.xml`'s existing override block. **No change was made to `.env`, Neo4j credentials, or any production configuration.** Full detail, including confirmation that Neo4j-opt-in tests still pass without reaching the real instance: `TEST_RESULTS.md`.

Nothing else in this report was affected by either finding — tenant isolation, citation validation, and backward compatibility were independently re-confirmed unchanged after both fixes.

## What existed before this initiative

Extensive, independently-built Knowledge Graph, Context Graph, and GraphRAG capability in all three products, audited in depth three times over before this initiative began (`docs/master-kg-audit/`, `next_lms_erp/docs/kg-cross-product-audit-2026-12/`, `next_lms_erp/docs/context-graph/`). The one confirmed gap across all three: no shared, cross-product layer — each product built its own GraphRAG/citation mechanism independently. See `PHASE_1_EXISTING_ARCHITECTURE_AUDIT.md`.

## What was reused

Every retrieval, graph, and document service named in `PHASE_2_SHARED_ARCHITECTURE_DESIGN.md` — `GraphRagContextBuilder`, `RetrievalService`, `GraphQueryPort`, `ContextGraphService`, `GroundedClaims`, `AiAuditLogger` (Enterprise Brain); the design for K-12 and G2G names their own equivalents (`GraphRagRetriever`, `ContentEmbeddingService`, `DocumentSearchService`, K-12's own `App\Domain\Governance\GroundedClaims`, G2G's `AskJudge`) for reuse once implemented. Zero new retrieval, indexing, or AI-provider code anywhere.

## What was newly implemented

Enterprise Brain only, this session: the shared Evidence Contract value objects, `EvidenceOrchestrator`, `EvidenceCitationBuilder`, and their wiring into `KnowledgeAskController` and `AiController::summarizeEvidence()`. See `IMPLEMENTATION_REPORT.md`.

## Which products are integrated

| Product | Status |
|---|---|
| Enterprise Brain | **IMPLEMENTED** |
| K-12 LMS+PAL | **DESIGNED, NOT IMPLEMENTED** |
| G2G ERP | **DESIGNED, NOT IMPLEMENTED** |

## Completion matrix against the original master prompt's success criteria

| Criterion | Status | Evidence |
|---|---|---|
| One common retrieval architecture available | **COMPLETE, as an in-process contract, not a network service** | `PHASE_2_SHARED_ARCHITECTURE_DESIGN.md` §1-2 — the network-API version was deliberately not built, per a decision already made in `next_lms_erp` and explicitly affirmed by the user for this initiative |
| All three products can integrate through adapters | **PARTIAL** | Enterprise Brain's adapter (`EvidenceOrchestrator`) is built; K-12's and G2G's are designed, not built |
| Existing Knowledge Graphs reused | **COMPLETE** | §2 above; zero new graph code |
| Existing document indexes/RAG reused | **COMPLETE** | §2 above |
| Context-aware retrieval works | **COMPLETE (Enterprise Brain)** | `EvidenceOrchestrator` composes `ContextGraphService` output when a subject is named, tested |
| Graph and document retrieval combined | **COMPLETE (Enterprise Brain)** | `GraphRagContextBuilder`'s existing merge, enriched by `EvidenceOrchestrator` |
| Tenant/institute/role/source permissions enforced | **PARTIAL** | Enterprise Brain: tenant scope enforced and tested (the only check that honestly applies today). K-12/G2G: designed to reuse existing institute/role/department checks, not yet implemented or tested |
| Evidence combined, ranked, deduplicated | **COMPLETE (Enterprise Brain), after a post-verification fix** | Identity-based dedup (`documentId`+`documentChunkId`, or node/relationship identity), tested — including the graph/document/memory overlap case that independent verification found broken and this initiative then fixed (see "Independent verification finding" above) |
| Every factual claim has traceable citations | **COMPLETE (Enterprise Brain)** | `EvidenceCitationBuilder`, tested against real and fabricated refs |
| Insufficient evidence handled correctly | **COMPLETE (Enterprise Brain, unchanged)** | `ok_no_evidence`/`no_context` paths preserved exactly |
| Retrieval/generation budgets enforced | **UNCHANGED, PRE-EXISTING** | Not a goal of this initiative; Enterprise Brain's existing turn/doc-count caps and quota checks are untouched |
| Real-data end-to-end validation for K-12, G2G, EB | **PARTIAL** | Enterprise Brain validated against seeded test fixtures (not production data, per correction #8). K-12/G2G not implemented, so not validated |
| Retrieval traces and API examples documented | **COMPLETE** | `RETRIEVAL_TRACE_EXAMPLES.md`, `API_EXAMPLES.md`, both with real, captured output |
| Existing functionality and regression tests intact | **COMPLETE** | Full suite, final confirmed run: 1400 passed, 0 failed, 1 pre-existing unrelated skip, 8593 assertions. See `TEST_RESULTS.md` |

## Technical verification status — distinct from formal acceptance

This report documents what has been **technically verified**: it does not itself grant, declare, or substitute for **formal project acceptance**. Those are two different things, and only the second authorizes moving forward.

**Technically verified, with evidence**: Enterprise Brain's Phase A code changes no database schema, preserve every existing response field, pass the full existing regression suite plus new targeted tests (including the graph/document/memory overlap case independent verification required before any such claim could be made), and the two intentional behavior changes (fabricated citations no longer silently pass as valid; a row that is both document/memory-indexed and graph-represented is no longer silently dropped or mislabeled) are exactly the fixes this initiative set out to make, each tested in both directions. See the completion matrix above and `TEST_RESULTS.md` for the underlying evidence.

**Not yet formally accepted.** Technical verification passing is necessary but not sufficient for acceptance — **final acceptance of Phase A requires the project owner's explicit approval**, given separately from this document. This report does not make that determination on its own.

**The initiative as a whole remains far short of complete** regardless of Phase A's status: two of three products have no code changes yet, Phase D's cross-product bridges remain dormant exactly as found, and the master prompt's literal "shared API" vision was deliberately not built in favor of the in-process pattern already decided in this codebase. The next concrete step, if continued, is Phase B (K-12) as its own, separately-reviewed PR in `next_lms_erp` — see `PHASE_2_SHARED_ARCHITECTURE_DESIGN.md` §7 for the exact scope — and that step, too, requires its own explicit go-ahead before starting.

## Remaining limitations (disclosed, not yet resolved)

- **Citation chip display has not been visually verified in a running frontend.** The `sources[].id` format change (from a bare row id to the internal `evidenceId`, e.g. `graph:Signal:sig-src-1`) was confirmed type-safe by reading `hp-enterprise-brain`'s consumer code, but not observed in an actual running UI.
- **`EvidenceOrchestrator` currently repeats two retrieval queries** (`RetrievalService::searchDocuments()`/`searchMemory()` are each called once inside `GraphRagContextBuilder::build()` and once again by the orchestrator itself, to recover provenance the first call's return shape discards) — a deliberate, documented tradeoff, not a regression, but its cost under real load has not been benchmarked.
- **The authorization trail currently confirms tenant scope only**, not row-level document ACL enforcement — because no row-level ACL exists anywhere in this schema today, not because a stronger check was skipped. `authorizationChecksPerformed` reports this honestly rather than implying a check that doesn't exist.
- **`RagEvidenceContract` is not formally implemented by `EvidenceOrchestrator`.** The interface exists per the cross-product design precedent, but nothing in this phase type-hints against it yet. No functional effect today.
- **The 15 unrelated ingestion-generated files** under `storage/app/ingestion/4/` are outside this initiative's scope — a pre-existing test-hygiene gap in an unrelated ingestion test, not created by or related to Phase A, left untouched.

## Remaining work

1. Phase B — K-12 `EvidenceOrchestrator` + reuse of K-12's own `GroundedClaims`, in `next_lms_erp`.
2. Phase C — G2G `EvidenceOrchestrator` + new `NarrativeGroundedClaims`, in `hp_erp`.
3. Phase D — cross-product bridges, separately approved, not gated on B/C.
4. Everything listed in `DEPENDENCY_GAPS.md`.
