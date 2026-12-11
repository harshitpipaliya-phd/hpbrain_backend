# Phase 2 — Shared Architecture Design

### K-12 LMS+PAL · G2G ERP · Enterprise Brain

**Status: COMPLETE (design). Implementation status per phase is tracked in `IMPLEMENTATION_REPORT.md`.**

## 1. The decision this design follows

The master prompt that initiated this work proposed a literal shared network endpoint (`POST /api/shared-graph-rag/retrieve`) called by all three products. That conflicts with a decision already made and committed to the K-12 repo: `next_lms_erp/docs/context-graph/CONTEXT_LAYER_DESIGN.md` and `SHARED_CONTEXT_MODEL.md` state explicitly that no new cross-product network service should be built — each product implements a shared *contract* in-process, in its own codebase, over its own existing services, with no shared package and no network boundary. That pattern was already proven once, for Context Graph (`ContextAssemblyContract::assemble()`).

This design extends that same pattern to the broader **Evidence Contract** the master prompt's Phase 6 describes: a standardized shape for graph facts and document chunks, produced by each product's own existing retrieval services, feeding each product's own existing AI generation layer for grounded, cited, honestly-failing answers.

**Nothing in this design proposes a new Neo4j store, a new vector DB, a new document pipeline, or a new network API.** Every new class wraps and reuses services that already exist.

## 2. The shared Evidence Contract

A plain PHP value-object contract, hand-copied into each of the three Laravel backends — same field shape, zero shared dependency, zero network boundary:

```php
final class RagEvidenceItem
{
    public function __construct(
        public readonly string $evidenceId,
        public readonly string $evidenceType,       // graph_fact | document_chunk | organizational_memory | context_graph_layer | decision_evidence
        public readonly string $productId,
        public readonly string $tenantId,
        public readonly string $sourceType,
        public readonly ?string $sourceId = null,
        public readonly ?string $sourceReference = null,
        public readonly ?string $sourceVersion = null,
        public readonly ?string $sourceTimestamp = null,
        public readonly array $graphNodeIds = [],
        public readonly array $graphRelationshipIds = [],
        public readonly ?array $graphPath = null,
        public readonly ?string $documentId = null,
        public readonly ?string $documentChunkId = null,
        public readonly ?string $documentReference = null,
        public readonly string $evidenceContent = '',
        public readonly float $relevanceScore = 0.0,
        public readonly string $retrievalMethod = '',
        public readonly string $permissionValidationStatus = 'tenant_scope_checked',
        public readonly array $authorizationChecksPerformed = ['tenant_scope'],
        public readonly array $provenanceMetadata = [],
    ) {}
}
```

Every field an evidence item cannot truthfully populate is `null` — never a plausible-looking default. `authorizationChecksPerformed` is the literal list of permission checks that ran for that item; `permissionValidationStatus` is a short summary of the same list and must never claim more than the list shows — a tenant-only check must never read as "fully validated."

**Naming**: deliberately not called `EvidenceItem` — K-12 already has a differently-shaped class with that exact name (`App\Domain\AI\Evidence\EvidenceItem`, agentic Signal/Case/Recommendation observations). `RagEvidenceItem`/`RagEvidenceContract` mark this as the Phase 6 grounding/citation contract specifically.

**Identity for dedup and conflict detection is part of the contract**: document evidence identifies by `(documentId, documentChunkId)` together, never `documentId` alone; everything else identifies by its own `evidenceId`, itself derived from the specific graph node/relationship or source row — never a generic per-query bucket.

Companion types: `RagEvidenceContract` (the interface each product implements: `retrieve(array $scope, string $query, array $hints = []): RagEvidenceResult|Rejected`), `RagEvidenceResult` (`items`, `conflicts`, `retrievalTraceId`), `RagEvidenceConflict`, `Rejected` (reused verbatim from the Context Layer precedent — a refusal carries only a reason).

## 3. Per-product Evidence Orchestrator

One new, thin class per repo. Zero new retrieval code — every fact added comes from calling each product's own existing retrieval services a second time.

- **Enterprise Brain** (`app/Domain/GraphRag/EvidenceOrchestrator.php`, **implemented**): sits beside `GraphRagContextBuilder` (not inside it — that class's `{id,type,content,score}` shape is load-bearing for 12 narrative controllers and was not changed). Calls `GraphRagContextBuilder::build()` once for the authoritative, already-deduped list, then enriches each surviving item with richer provenance by calling `RetrievalService::searchDocuments()/searchMemory()`, `GraphQueryPort::search()/reasoningTrail()`, and `ContextGraphService::build()` directly — the same existing calls, a second time, never a new query. Authorization: the only check this installation can honestly make today is tenant scope (`hpbrain_knowledge_assets` has no row-level ACL column), recorded as `authorizationChecksPerformed = ['tenant_scope']` — honestly short, never implying more.
- **K-12** (design complete, not yet implemented): composes `GraphRagRetriever::contextFor()` (graph) + `ContentEmbeddingService::searchChunks()` (document chunks) only — `EvidenceStore`/`ai_evidence` is explicitly never read (those rows are agentic observations, not grounding evidence). Must pass through the teacher's authorized student-id set exactly as the existing K-01 fix computes it (`restrictedStudentIds`), never bypassing it.
- **G2G** (design complete, not yet implemented): composes `GraphRagRetriever::contextFor()` (Competency) + `DocumentSearchService::search()` + `RecommendationRepository::explain()`'s evidence array. `DocumentSearchService::search()` already requires `tenantId`/`callerId`/`departmentId` — the orchestrator must pass the real caller's values for all three, never omitting `departmentId` to get a broader result.

All three use the same dedup identity rule (§2), so the *policy* is consistent even though the code is not shared.

## 4. Citation unification

Replaces inconsistent, weaker mechanisms with one path per product, built on each product's own strongest existing guardrail — never a new philosophy invented from scratch.

- **Enterprise Brain (implemented)**: `EvidenceCitationBuilder` wraps the already-existing, already-strict `GroundedClaims::fromResponse()` — claimed refs are reshaped into the one-claim JSON array it already validates (strict JSON-or-nothing, drop any id not supplied, drop an uncited claim), so no validation rule is duplicated. `KnowledgeAskController::sources()` and `AiController::summarizeEvidence()`'s inline intersect-with-fallback are both replaced by a call to it, removing the one real bug (the "cite everything" fallback on an all-fabricated claim). Generation-layer-agnostic by construction.
- **K-12 (design complete)**: reuse only. K-12 already has `App\Domain\Governance\GroundedClaims`, wired through `GovernanceValidator` into `ExplainVerb`/`RecommendVerb`. No new citation class — only `EvidenceOrchestrator`'s merged grounding-id set (now including document-chunk ids) needs to reach this existing validator.
- **G2G (design complete)**: one new, narrowly-scoped class, `NarrativeGroundedClaims`, generalizing G2G's own existing `AskJudge`/`AskVerdict` rule (a citation is kept only if it names a `{type,id}` pair actually shown to the model) for the Competency/Mobility narrative endpoints, which currently have no equivalent guardrail at all. G2G's primary end-user chatbot (`/api/ai/chat`) is explicitly out of scope — it never calls any endpoint this initiative touches.

## 5. Conflicting evidence

`RagEvidenceConflict` (`conflictId`, `subjectKey`, `conflictingEvidenceIds`, `conflictDimension`, `values` keyed by evidence id — raw, never merged or averaged — `detectedBy`).

**Detection rule, conservative by design** — a conflict is only emitted when ALL of: (1) same subject identity (never a loose string match), (2) same named semantic dimension, (3) no legitimate temporal/version explanation for the difference (a timestamp or version difference is tagged `temporal_sequence` and is never a conflict), (4) values genuinely differ after (1)-(3). Items about different subjects are never compared. When uncertain, no conflict is emitted — both items are still preserved via the identity-based dedup rule, so nothing is lost either way.

**Implemented and unit-tested** on Enterprise Brain (`EvidenceOrchestrator::detectConflicts()`), against synthetic fixtures — not live data, per the testing constraint in §8. Live Enterprise Brain retrieval cannot structurally produce a conflict today (`GraphRagContextBuilder` already dedupes by `(type,id)` before this class ever sees the data), so the method exists, is correct, and is ready for the day a retrieval path genuinely can produce disagreeing evidence (e.g. two document chunks asserting different values for the same fact).

## 6. Retrieval tracing

All three products already have a column-identical `AiAuditLogger` → `ai_audit_logs`/`hpbrain_ai_audit_logs` table (Enterprise Brain's own docblock says it was ported from G2G's). Each orchestrator writes one `evidence.retrieved` row per request; after generation, one `evidence.cited` row correlated by `retrievalTraceId`, naming which ids were kept vs. dropped as fabricated. No new table anywhere — `payload` is already free-form JSON in all three. **Implemented on Enterprise Brain**; see `RETRIEVAL_TRACE_EXAMPLES.md`.

## 7. Sequencing and status

| Phase | Scope | Status |
|---|---|---|
| A — Enterprise Brain | Contract classes, `EvidenceOrchestrator`, `EvidenceCitationBuilder`, rewired `KnowledgeAskController` + `AiController::summarizeEvidence()`, audit events, tests | **COMPLETE** — see `IMPLEMENTATION_REPORT.md` and `TEST_RESULTS.md` |
| B — K-12 | Same contract shape, K-12's own orchestrator, reuse of K-12's existing `GroundedClaims` | **DESIGNED, NOT IMPLEMENTED** |
| C — G2G | Same contract shape, G2G's own orchestrator, new `NarrativeGroundedClaims` | **DESIGNED, NOT IMPLEMENTED** |
| D — Cross-product bridges (deferred) | Wire the already-existing-but-dormant bridges (EB's `CrossProductIdentityResolver`/Person Profile; G2G's `g2g:eb-crossref-sync --execute`; K-12's blocked `G2GCompetencyGraphClient`) — build nothing new | **NOT STARTED — requires its own, separate approval** |

Phases A-C make each product internally consistent only; **they create no cross-product retrieval capability**. The only place cross-product data could ever flow is Phase D, which does not gate A-C and is not addressed by this design beyond naming the existing bridges that already exist for it.

## 8. Constraints carried through every phase

- No replacement of existing KG/Context Graph/RAG/document-indexing/AI-provider/sync architecture — every new class wraps and calls existing services.
- No destructive migration or data modification — no schema changes are needed anywhere in this design.
- Authorization: every applicable existing permission mechanism (tenant, institute/sub-institute, role, teacher/class or student scope, organization/department) must be invoked before an item enters a result, with exactly which checks ran recorded on the item — never representing a tenant-only check as complete validation.
- Testing: conflicting-evidence and permission-boundary tests run against isolated test fixtures/factories only, never live or production business records.
- Backward compatibility: every existing response field, for every endpoint touched, is preserved; new fields (`conflicts`, `retrievalTraceId`, richer citation-based `sources`) are additive only.
