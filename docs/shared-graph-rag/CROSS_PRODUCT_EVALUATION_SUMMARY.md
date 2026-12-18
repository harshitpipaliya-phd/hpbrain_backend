# Cross-Product Evaluation & Integration Summary

Ties together the "Evaluation & Integration" layer built on top of all three products' own, independently-built
Shared Evidence Contract implementations: **EB** (`hpbrain_backend`, this repo), **K-12** (`next_lms_erp` /
"LMS+PAL", `C:\xampp\htdocs\next_lms_erp`), and **G2G** (`hp_erp` / "G2G ERP", `C:\xampp\htdocs\hp_erp`). Each
product's own `docs/shared-graph-rag/EVALUATION_INTEGRATION_REPORT.md` is the authoritative per-product
account; this document summarizes and reconciles across all three, and does not repeat their detail.

No code in any product's existing retrieval/evidence/graph pipeline was modified by this workstream — every
addition is new, additive files (a versioned eval dataset, a scoring service + `graphrag:evaluate` command, a
`graphrag:benchmark` command, new `tests/Feature/GraphRag/EvidenceSecurityTest.php` files gated as
`critical-security`, and CI wiring).

## 1. Scorecard

| | EB | K-12 | G2G |
|---|---|---|---|
| Evidence Contract test suite | pre-existing, green | pre-existing, 28/28 → **33/33** | pre-existing, 33/33 → **40/40** |
| New `critical-security` tests | 4 | 4 | 4 (+2 attributed existing) |
| `critical-security` group result | included in full suite | 8/8 | 14/14 |
| `graphrag:evaluate` dataset size / result | 11 cases, 100% on all 3 dimensions | 10 cases, all passing | 10 cases, avg 1.00 on all 3 dimensions |
| `graphrag:benchmark` | ran successfully | ran successfully | ran successfully |
| CI before this workstream | existing (`phpunit` job) | **none** | **none** |
| CI after | + `critical-security` step | **new workflow**, MySQL 8.0 service container | **new workflow**, SQLite |
| Full regression suite | 1560 passed, 1 pre-existing skip, 0 failed | 33/33 GraphRag + unaffected regressions | 40/40 GraphRag, 26/26 adjacent regressions |

## 2. API shape reconciliation — the one real inconsistency across products

| | Endpoint | Controller |
|---|---|---|
| **EB** | `POST /api/v1/knowledge/{tenantId}/ask` | `KnowledgeAskController` |
| **K-12** | `POST /api/ai/evidence/ask` | `EvidenceRagController` |
| **G2G** | `POST /api/ai/evidence/ask` | `EvidenceRagController` |

EB's path (`/knowledge/{tenantId}/ask`, tenant in the URL) predates this initiative and was not renamed to
match the other two, which were built fresh as `/evidence/ask` (tenant resolved server-side from the token,
never in the URL). This is a real, user-visible naming/shape inconsistency for anyone integrating against more
than one product — **flagged here, not fixed**: renaming EB's route is a breaking change to its existing API
consumers and out of scope for this workstream. Response envelope also differs slightly: K-12/G2G wrap in
`{success, data: {...}}`; EB returns the object directly (no `success`/`data` wrapper). Recommendation: any
future client consuming more than one product's evidence endpoint needs a per-product adapter until/unless a
deliberate API-unification effort is chartered — this is not something to paper over silently.

## 3. Security posture — what's now proven, identically, across all three

All three now have real, passing coverage (not just design docs) for:
- **Injection resistance**: SQL-injection-shaped and prompt-injection-shaped query strings cause no SQL error
  and produce no surviving fabricated citation, in all three.
- **Stale-context freedom**: a caller's second request, with changed role/scope claims, is proven (not just
  assumed) to reflect the *current* claims, not anything cached from the first — because none of the three
  products cache authorization anywhere today. This is an empirical proof against present behavior, not a
  guarantee against a caching layer that doesn't exist yet; if any product adds caching later, re-run these
  tests and never cache `role`/`roleCategory`/`authorizationScope` itself (the rule every product's own
  `SECURITY_AND_PERMISSION_VALIDATION.md`/`SHARED_CONTEXT_CONTRACT_V1.md` already states).
- **Read-only behavior**: an `ask` call writes nothing except its own audit trail, in all three.

What remains explicitly out of scope everywhere (consistent across all three products' own
`DEPENDENCY_GAPS.md` and this workstream): full LLM-level injection defense against a *real* model (all
testing here used deterministic fake providers); cross-tenant/cross-product evidence combination (each
product's contract is hand-copied and in-process, no shared network boundary); row-level ACLs beyond
tenant/document/role-category scope where none exist in a product's schema today.

## 4. Consolidated, prioritized backlog

Carried forward from each product's own `DEPENDENCY_GAPS.md` plus what this workstream newly found. Ranked by
severity; items already resolved during this workstream are marked so, not silently dropped.

### Resolved during this workstream (documentation corrections, not code changes)
- **G2G**: `JobRoleGraphController::show`'s tenant-check gap — confirmed **already fixed** (commit `b3dd0bdea`,
  predates this workstream); no longer a live gap.
- **G2G**: `departmentId` wiring from `EvidenceRagController::ask()` — confirmed **already wired**
  (`DEPENDENCY_GAPS.md`'s claim that it wasn't was stale); corrected in place with a strikethrough + live test
  proving it, not silently deleted.

### High — worth the team's attention soon
- **K-12**: `php artisan test` is shadowed by a pre-existing, unrelated `app/Console/Commands/TestFunction.php`
  registering its own `test` artisan command with no `--filter` support. Every verification in this workstream
  used `vendor/bin/phpunit` directly; any developer or CI step that assumes `php artisan test --filter=X`
  works in this repo (as EB's and the written convention elsewhere assume) will silently run the wrong thing.
  Rename or remove the shadowing command.
- **K-12**: `GraphQueryService`'s own, separate, pre-existing K-01 gap (`restrictedStudentIds` not enforced in
  `expandIncomingViaGraph()`/`expandViaGraph()`) — a different code path from the one this workstream's
  Evidence Contract calls, already self-documented in that class, not touched or newly discovered here, still
  unresolved.
- **K-12**: new CI workflow (MySQL 8.0 service container + migrate) was authored to spec but **never run
  against a real GitHub Actions runner** in this environment — unlike EB's and G2G's CI additions, this one's
  mechanics (cold-container migrate timing, connection readiness) are unverified in practice. Verify on first
  real push.

### Medium
- **EB**: a pre-existing, unrelated test timing flake —
  `EvidenceOrchestratorTest::test_a_tiny_item_budget_trims_the_result_and_flags_truncation` can flip into the
  "degraded" branch under machine load (wall-clock retrieval budget, 4000ms default, genuinely exceeded, not a
  logic bug). Passes reliably in isolation. Consider a test-environment-only budget override to remove the
  flakiness, or accept it as a known CI-environment sensitivity.
- **EB**: `EvidenceOrchestrator` still does not implement the `RagEvidenceContract` interface (type-safety gap
  only, no functional effect) — pre-existing, disclosed in `FINAL_ACCEPTANCE_REPORT.md` before this workstream.
- **EB**: conflict detection (`detectConflicts()`) cannot structurally fire on live data — nothing in EB's live
  retrieval paths populates `subjectKey`/`dimension`/`value`. Pre-existing, unit-tested only against synthetic
  fixtures.
- **G2G**: no semantic/vector document search (`document_library` has no embedding column; keyword/FULLTEXT
  only) — pre-existing, deliberate, not revisited by this workstream.
- **K-12**: keyword-only `DocumentSearchService` alternative to the embedding-backed `ContentEmbeddingService`
  not wired into `EvidenceOrchestrator` — a deliberate choice (real relevance scores), not an oversight.

### Lower priority / carried over, unrelated to this workstream
- **EB**: SQL→Neo4j sync scheduler status unconfirmed; ~82,000 unexplained nodes on the shared EB/G2G Neo4j
  instance; 8/10 of EB's Layer B AI capabilities still ignore admin-configured provider/model. All pre-existing,
  tracked in `docs/master-kg-audit/MASTER_KG_CG_IMPLEMENTATION_ROADMAP.md`, out of this workstream's scope.
- **All three**: no live AI-provider round trip was ever exercised by any test in this workstream (deterministic
  fake providers only, by design — a real network call in an automated test would be non-deterministic and
  costly). If a "does the real model actually behave" check is wanted, it needs a deliberately separate,
  manually-triggered smoke test against a real provider, not folded into this suite.
- **All three**: cross-product (K-12 ↔ G2G ↔ EB) evidence combination in one answer remains not implemented,
  by design — each product's contract is hand-copied and in-process, consistent with
  `docs/context-graph/CONTEXT_LAYER_DESIGN.md`'s own precedent of no shared package/network boundary.

## 5. What this workstream does NOT claim

- No real AI/LLM provider was ever called by any new test or command across all three products.
- Acceptance thresholds in each `EVALUATION_BASELINE.md` are **proposed defaults, not team-agreed** — they
  need sign-off before being treated as a release gate.
- Benchmark numbers (`BENCHMARK_RESULTS.md` in each product) are point-in-time, from this development
  environment's data volume — not representative of production load, and not wired as a CI pass/fail gate.
- K-12's new CI workflow is unverified against a real runner (see backlog above).
- This summary does not re-verify every one of the per-product reports' individual claims line by line; it
  reconciles their headline results and corrects the two stale `DEPENDENCY_GAPS.md` rows found above.
