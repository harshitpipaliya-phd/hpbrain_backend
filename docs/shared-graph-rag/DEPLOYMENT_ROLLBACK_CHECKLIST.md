# Deployment / Rollback Checklist — EB (Enterprise Brain)

Covers this workstream's additions only (the Evaluation & Integration layer). The underlying Shared Evidence
Contract it evaluates was already deployed/committed separately (see `docs/shared-graph-rag/TEST_RESULTS.md`).

## Before merging

- [ ] `vendor/bin/phpunit` (full suite) green — last known: 1560 passed, 1 pre-existing skip, 0 failed.
- [ ] `vendor/bin/phpunit --group critical-security` green on its own (the named CI gate).
- [ ] `php artisan graphrag:evaluate {tenantId}` runs clean against a seeded tenant; check
  `docs/shared-graph-rag/EVALUATION_BASELINE.md` for the last captured scores before assuming they still hold.
- [ ] No changes to `app/Domain/GraphRag/{EvidenceOrchestrator,RagEvidenceItem,RagEvidenceResult,
  RagEvidenceConflict,EvidenceAccessGate,EvidenceBudget*,EvidenceCitationBuilder}.php` — this workstream is
  purely additive; a diff touching those files was not part of this plan and should be reviewed separately.

## Config to verify in the target environment

- `GRAPH_RAG_MAX_EVIDENCE_ITEMS`, `GRAPH_RAG_MAX_EVIDENCE_TOKENS`, `GRAPH_RAG_MAX_RETRIEVAL_MS`,
  `GRAPH_RAG_MAX_ROUND_TRIP_MS`, `GRAPH_RAG_DEGRADED_EVIDENCE_ITEMS` (`config/graph_rag.php` /
  `.env.example`) — defaults are safe; nothing new to set unless tuning off the benchmark numbers in
  `BENCHMARK_RESULTS.md`.
- No new environment variables were introduced by the Evaluation & Integration layer itself (the commands and
  tests read the same config the existing Evidence Contract already reads).

## Rollback

- No database migrations were added by this workstream — every addition is PHP classes, a console command, a
  CI workflow step, and markdown docs. Rollback is a plain `git revert` of the relevant commit(s); nothing to
  run in reverse against the database.
- If reverting, also revert the second `critical-security` step added to `.github/workflows/backend.yml` —
  otherwise CI will fail looking for a test group that no longer exists.

## Known, disclosed limitations (don't treat as blockers, but don't forget them either)

- `EvidenceOrchestratorTest::test_a_tiny_item_budget_trims_the_result_and_flags_truncation` can flake under
  machine load (pre-existing wall-clock timing sensitivity, not caused by this workstream). If it fails in CI,
  re-run before treating it as a real regression.
- Acceptance thresholds in `EVALUATION_BASELINE.md` are proposed, not yet team-agreed — don't cite them as a
  release gate until someone signs off.
- Benchmark numbers are from this dev machine, not production load.
