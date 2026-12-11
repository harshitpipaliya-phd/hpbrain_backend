# Security and Permission Validation

## 1. What is verified, with evidence

| Check | Enterprise Brain (implemented) | K-12 (designed) | G2G (designed) |
|---|---|---|---|
| Identity resolved server-side only, never from client input | **YES** — `$tenantId` is the route-bound tenant from existing middleware; `EvidenceOrchestrator::build()` takes no client-supplied tenant/role parameter at all | Carried through unchanged from `AiConfigurationResolver`'s existing server-side resolution | Carried through unchanged from `AiContextHydrator`'s existing server-side resolution |
| Tenant isolation | **YES, tested** — `EvidenceOrchestratorTest::test_tenant_b_evidence_never_appears_in_tenant_a_result` seeds two tenants' signals and asserts tenant B's row is absent from tenant A's result | Not yet implemented; design requires reusing K-01's `restrictedStudentIds` fix | Not yet implemented; design requires reusing `DocumentSearchService`'s existing `tenantId` parameter |
| Role/teacher-class/student scope | N/A for Enterprise Brain today (no such role hierarchy exists in this product's own evidence sources) | **Designed, not implemented** — orchestrator must pass the teacher's authorized student-id set to the underlying graph expansion exactly as K-01 already computes it, never bypassing it | N/A (G2G's evidence sources are organization/department-scoped, not teacher/student) |
| Document/organization-level source permissions | **YES, honest** — `hpbrain_knowledge_assets` has no row-level ACL column; `authorizationChecksPerformed` reports exactly `['tenant_scope']` for every document/memory item, never a richer claim | **Designed, not implemented** — must reuse K-12's existing institute/sub-institute scoping | **Designed, not implemented** — orchestrator must pass the real caller's `callerId`/`departmentId` to `DocumentSearchService::search()`, never omitting them to broaden results |
| Every authorization check performed is recorded on the evidence item itself | **YES, tested** — `EvidenceOrchestratorTest::test_every_item_carries_an_honest_authorization_trail` asserts `authorizationChecksPerformed` is non-empty and `tenant_scope` is always present | Designed: expected list includes `institute_scope`, `sub_institute_scope`, `teacher_class_restriction` when applicable | Designed: expected list includes `organization_scope`, `department_acl` when applicable |
| A tenant-only check is never represented as complete validation | **YES, by construction** — `permissionValidationStatus` is derived directly from `authorizationChecksPerformed`; the contract's own documentation states the two must always agree | Same contract, same rule, once implemented | Same contract, same rule, once implemented |

## 2. What this explicitly does not claim

- **Cross-tenant isolation beyond what each product's own underlying services already enforce.** `EvidenceOrchestrator` adds no new authorization logic of its own on Enterprise Brain — it relies entirely on `RetrievalService`/`GraphQueryPort` already filtering by `tenantId`. If either of those had a tenant-isolation bug, this layer would inherit it; it was not independently re-verified beyond the existing codebase's own tenant-scoping (which the pre-existing `docs/master-kg-audit/` audit already examined in depth, finding Enterprise Brain's query layer consistently tenant-scoped).
- **A document-level or row-level ACL for Enterprise Brain's knowledge assets.** None exists in the schema today. `authorizationChecksPerformed = ['tenant_scope']` is the honest ceiling, not a placeholder for a richer check that was simply not implemented.
- **Any new permission mechanism for K-12 or G2G.** Phases B/C are designed to *reuse* each product's own existing, already-audited permission mechanisms (K-01's fix, `DocumentSearchService`'s existing parameters) — not to add new ones. Neither phase is implemented yet, so no claim of "verified" is made for either product beyond the design review itself.

## 3. Fabrication safeguards (citations)

- `EvidenceCitationBuilder::validate()` wraps `GroundedClaims::fromResponse()` — a citation naming an id not in the grounding set is dropped, never substituted with "cite everything." Tested end-to-end: `KnowledgeAskSourcesTest::test_a_fabricated_citation_is_dropped_not_substituted`, `AiEvidenceCitationTest::test_a_citation_naming_only_fabricated_ids_is_undetermined_not_decided`, `AiEvidenceCitationTest::test_a_mix_of_real_and_fabricated_ids_is_undetermined_not_partially_cited`.
- The model-facing context block and the citation-validation grounding set use the identical id space (`RagEvidenceItem::evidenceId`), closing a real gap that would otherwise exist if the model were shown one id format and validated against another.

## 4. Conflict preservation (no evidence silently discarded)

`EvidenceOrchestrator::detectConflicts()`'s conservative rule (same subject + same dimension + no version/timestamp explanation) means two genuinely different, non-duplicate items are never collapsed into one by the dedup step (identity is `(documentId, documentChunkId)` or the item's own node/relationship-derived `evidenceId`, never a coarser key) — tested in `EvidenceOrchestratorTest`'s five `detectConflicts()` cases, covering true conflicts, version/timestamp-explained differences, different subjects, and untagged items.
