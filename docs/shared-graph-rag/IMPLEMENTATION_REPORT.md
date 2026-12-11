# Implementation Report

## Phase A — Enterprise Brain: COMPLETE (after one post-verification fix)

An independent verification pass (see `FINAL_ACCEPTANCE_REPORT.md` §"Independent verification finding") found a real misclassification bug in `EvidenceOrchestrator::mapDocument()` before this phase was accepted. The bug is fixed, covered by three new regression tests, and this document reflects the corrected implementation. Nothing below was true of the first, unverified version of this code — it is only true now, after the fix.

### Files changed

**New files** (`app/Domain/GraphRag/`):

- `Rejected.php` — the refusal value object, following `ContextAssemblyContract`'s precedent.
- `RagEvidenceItem.php` — the shared Evidence Contract's core value object.
- `RagEvidenceConflict.php` — a preserved, never-merged disagreement between two items.
- `RagEvidenceResult.php` — `items` + `conflicts` + `retrievalTraceId`.
- `RagEvidenceContract.php` — the interface each product implements separately, in its own repo.
- `EvidenceOrchestrator.php` — maps `GraphRagContextBuilder`'s existing output into `RagEvidenceItem[]`, with authorization tagging, identity-based dedup, and `EvidenceOrchestrator::detectConflicts()` (correction #4's rule, unit-tested on synthetic fixtures). **Post-verification fix**: `mapDocument()`'s `$retrievalIndex` lookup is now gated on `$originalType` being one of `RETRIEVAL_SERVICE_TYPES` (`document`/`memory`/`mental_model`/`eso_definition`), not just on the row id being present in that index. Without this, a row that is *also* a graph node under `GraphVocabulary::LABEL_FAMILY`'s intelligence family (confirmed real for `Learning` and `KnowledgeAsset` specifically) could be silently dropped by dedup or mislabeled as `organizational_memory` with a false `retrievalMethod`, instead of correctly surviving as its own, separate `graph_fact` item.
- `EvidenceCitationBuilder.php` — wraps `GroundedClaims::fromResponse()`; the one shared citation path.

**New test files**:

- `tests/Feature/EvidenceOrchestratorTest.php` — 12 tests: tenant isolation, authorization-trail honesty, audit-row writing, empty-result handling, 5 cases of the conflict-detection rule, and **3 new regression tests added for the fix above**: a knowledge asset found via both document search and graph traversal stays correctly classified as both `document_chunk` and `graph_fact`; a learning found via both memory search and graph traversal stays correctly classified as both `organizational_memory` and `graph_fact`; and a combined graph+document+memory query produces exactly 5 correctly-typed items with zero loss and zero id collision.
- `tests/Feature/AiEvidenceCitationTest.php` — 4 tests: fabricated-only citation → UNDETERMINED, real citation → DECIDED, empty citation list → DECIDED (cites everything, unchanged), mixed real+fabricated → UNDETERMINED (GroundedClaims drops the whole claim, never cherry-picks).

**Modified files**:

- `app/Http/Controllers/Api/KnowledgeAskController.php` — now resolves `EvidenceOrchestrator`/`EvidenceCitationBuilder` instead of `GraphRagContextBuilder` directly; `sources` reflects validated citations, not everything retrieved; new additive `conflicts`/`retrievalTraceId` response fields. `documentsFound`, and every existing `answerStatus` branch, unchanged.
- `app/Http/Controllers/Api/AiController.php` — `summarizeEvidence()` now validates citations through `EvidenceCitationBuilder` instead of an inline intersect-with-fallback; the one real bug (silently substituting "cite everything" when every claimed ref was fabricated) is fixed. An explicitly empty `evidenceRefs` list is still read as "cites everything supplied" — unchanged, since this endpoint's grounding set is always exactly one signal's own evidence rows.
- `tests/Feature/KnowledgeAskSourcesTest.php` — the fake `AiProvider` now echoes back every id it was shown (preserving the pre-existing "cites everything a model honestly cites" intent); 2 new tests added for the fabricated-citation behavior change and the new `conflicts`/`retrievalTraceId` fields.

### What was reused, not rebuilt

- `GraphRagContextBuilder::build()` — unchanged, still the one authoritative source for which documents survive, in what order, with what score. 12 existing narrative controllers (`BuildsGraphRagNarrative`) continue to call it directly and are untouched.
- `GroundedClaims::fromResponse()` — unchanged; `EvidenceCitationBuilder` reshapes a flat ref list into the one-claim JSON array this class already validates, duplicating none of its logic.
- `RetrievalService`, `GraphQueryPort`, `ContextGraphService` — unchanged; called an additional time by `EvidenceOrchestrator` to recover provenance `GraphRagContextBuilder`'s own return shape discards, never queried differently.
- `AiAuditLogger` / `hpbrain_ai_audit_logs` — unchanged schema; two new event types (`evidence.retrieved`, `evidence.cited`) written through the existing class.

### What was NOT built

The literal `POST /api/shared-graph-rag/retrieve` network endpoint, any new vector DB, any new Neo4j write path, any schema migration. See `PHASE_2_SHARED_ARCHITECTURE_DESIGN.md` §1 and §8 for why, and `DEPENDENCY_GAPS.md` for everything explicitly out of scope.

## Phase B — K-12: DESIGNED, NOT IMPLEMENTED

Design complete (`PHASE_2_SHARED_ARCHITECTURE_DESIGN.md` §3-4). No code written in `next_lms_erp`. Requires its own approval and its own PR in that repo before implementation.

## Phase C — G2G: DESIGNED, NOT IMPLEMENTED

Design complete (`PHASE_2_SHARED_ARCHITECTURE_DESIGN.md` §3-4), including the one new class Phase C would need (`NarrativeGroundedClaims`). No code written in `hp_erp`. Requires its own approval and its own PR in that repo before implementation.

## Phase D — Cross-product bridges: NOT STARTED

Explicitly deferred per the approved plan. Requires separate approval before any dormant bridge is activated or any never-before-executed sync command is run.
