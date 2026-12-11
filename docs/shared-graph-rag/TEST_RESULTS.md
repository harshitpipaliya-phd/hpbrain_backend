# Test Results

## Independent verification found a real bug — see below before trusting anything above this line in isolation

An independent verification pass, run before Phase A was accepted, found that `EvidenceOrchestrator::mapDocument()` could silently drop or misclassify evidence for any row that is *also* a graph node under an intelligence-family label (confirmed real for `Learning` and `KnowledgeAsset`). The numbers below are **post-fix**, including the regression tests added specifically to catch a recurrence. See `IMPLEMENTATION_REPORT.md` for the exact code change.

## New tests added (Phase A — Enterprise Brain)

```
PASS  Tests\Feature\EvidenceOrchestratorTest
✓ tenant b evidence never appears in tenant a result
✓ every item carries an honest authorization trail
✓ a retrieval trace id is returned and an audit row is written
✓ a query matching nothing returns an empty result not an error
✓ a knowledge asset matched by both document search and graph traversal is classified as both   [added post-verification]
✓ a learning matched by both memory search and graph traversal is classified as both             [added post-verification]
✓ graph document and memory evidence together are all retrieved with no item lost or misclassified [added post-verification]
✓ same subject same dimension different value is a conflict
✓ same subject different timestamp is history not a conflict
✓ same subject different version is history not a conflict
✓ different subjects are never compared even with identical dimension and value
✓ items with no subject or dimension tagged are never flagged
Tests: 12 passed (54 assertions)

PASS  Tests\Feature\AiEvidenceCitationTest
✓ a citation naming only fabricated ids is undetermined not decided
✓ a citation naming the real evidence id is decided
✓ an empty evidence refs list still cites everything supplied
✓ a mix of real and fabricated ids is undetermined not partially cited
Tests: 4 passed
```

## Existing tests updated, now passing with the new behavior

```
PASS  Tests\Feature\KnowledgeAskSourcesTest
✓ the ok response carries one source per document found
✓ every source excerpt is capped at about 160 characters
✓ ok no evidence still returns an empty sources array
✓ ai not configured response still has no sources key
✓ a fabricated citation is dropped not substituted
✓ the ok response carries a retrieval trace id and an empty conflicts list
Tests: 6 passed
```

## Existing tests, unmodified, confirmed still passing (regression)

```
PASS  Tests\Feature\KnowledgeAskGraphGroundingTest   (3 passed)
PASS  Tests\Feature\PaidAiAuthorizationTest          (13 passed) — including the exact
      scenario (empty evidenceRefs from a fake Anthropic response) that would have
      broken under a naive "remove the fallback entirely" fix
PASS  Tests\Feature\GoldenIntelligenceFlowTest       (3 passed)
```

**Focused suite total, re-run fresh after the fix**: 41 passed (350 assertions).

## A second issue found during verification: the test environment, not the code

While re-running the full suite to confirm the `EvidenceOrchestrator` fix, the result was unstable across runs (14 failed, then 64 failed, on identical code) — investigated and root-caused before trusting any number below.

**Root cause**: this environment's `.env` has `GRAPH_DRIVER=neo4j` (set externally, mid-session, by something outside this work — confirmed by `.env`'s file-modification timestamp, which postdated the first two clean full-suite runs; this session never read or wrote `.env`). `phpunit.xml` already blanked `NEO4J_URI`/`NEO4J_USERNAME`/`NEO4J_PASSWORD` to stop tests reaching the real shared Neo4j instance, but it never explicitly pinned `GRAPH_DRIVER` itself back to the intended test default. With the driver selecting `Neo4jGraphAdapter` and its credentials blanked, every test touching the graph layer — including files with no relationship whatsoever to `EvidenceOrchestrator` (e.g. `CapabilityGraphNarrativeTest`, `GraphReasoningTrailTest`) — failed closed with `GraphUnavailableException` (HTTP 503), reproducible even in total isolation. This was confirmed to be unrelated to the fix before anything else was concluded.

**Approved fix, test-configuration only**: one line added to `phpunit.xml`'s existing `<env>` block, alongside the pre-existing `NEO4J_*` overrides:

```xml
<env name="GRAPH_DRIVER" value="mysql"/>
```

- `.env`, `.env.example`, Neo4j credentials, application code, and production configuration were **not modified**.
- Tests that explicitly opt into the Neo4j driver at runtime (`GraphDrainAndReconcileTest`'s `config(['graph.driver' => 'neo4j', ...])` case, `GraphPathAndSourceTest`, `GraphReasoningTrailTest`, `Neo4jGraphAdapterTest`) were re-run after the fix and still pass — 26/26 — without connecting to the real instance; `NEO4J_URI` stays blanked regardless of which driver is selected, which is the actual safety mechanism. The `phpunit.xml` change only restores the correct *default* for everything else.

## Full regression suite

Run across this initiative; the first two runs (before the `GRAPH_DRIVER` issue existed in this environment) and the final run (after the `phpunit.xml` fix) all agree:

```
php artisan test
Tests:    1 skipped, 1400 passed (8593 assertions)
Duration: 322.03s
[exited with code 0]
```

**1400 passed, 1 pre-existing skipped (unrelated to this initiative), 0 failed.** The two intermediate runs that showed 14 and then 64 failures are superseded by this result and were conclusively traced to the environment issue above, not to the `EvidenceOrchestrator` fix — confirmed by every one of those failing tests also failing in complete isolation, including files that never reference any class this initiative added.

## Real-data verification evidence (not synthetic, not production — isolated test-database rows, exercising the real retrieval code paths)

**Before the fix** (bug reproduced): a seeded `hpbrain_learnings` row matching a graph-traversal search produced two `organizational_memory`-tagged items with identical `sourceId`/`sourceType`/`retrievalMethod` — one genuinely from the memory-table search, one actually from graph traversal but mislabeled. A seeded `hpbrain_knowledge_assets` row's graph-traversal match was silently dropped entirely.

**After the fix, first confirmation** (before the `GRAPH_DRIVER` issue was discovered):

```
Total items: 5
- evidenceId=doc:asset-reverify-1            evidenceType=document_chunk       sourceType=hpbrain_knowledge_assets          retrievalMethod=keyword_only
- evidenceId=mem:memory:learning-reverify-1  evidenceType=organizational_memory sourceType=hpbrain_learnings                 retrievalMethod=keyword_only
- evidenceId=graph:Signal:sig-reverify-1     evidenceType=graph_fact           sourceType=GraphQueryPort::reasoningTrail    retrievalMethod=graph_traversal
- evidenceId=graph:Learning:learning-reverify-1    evidenceType=graph_fact    sourceType=GraphQueryPort::reasoningTrail    retrievalMethod=graph_traversal
- evidenceId=graph:KnowledgeAsset:asset-reverify-1 evidenceType=graph_fact    sourceType=GraphQueryPort::reasoningTrail    retrievalMethod=graph_traversal
```

**Final confirmation** (after the `phpunit.xml` fix, `graph.driver` explicitly checked and confirmed `'mysql'` in the same run):

```
graph.driver = 'mysql'
Total items: 5
- evidenceId=doc:asset-final-verify            evidenceType=document_chunk       sourceType=hpbrain_knowledge_assets          retrievalMethod=keyword_only
- evidenceId=mem:memory:learning-final-verify  evidenceType=organizational_memory sourceType=hpbrain_learnings                 retrievalMethod=keyword_only
- evidenceId=graph:Signal:sig-final-verify     evidenceType=graph_fact           sourceType=GraphQueryPort::reasoningTrail    retrievalMethod=graph_traversal
- evidenceId=graph:Learning:learning-final-verify    evidenceType=graph_fact    sourceType=GraphQueryPort::reasoningTrail    retrievalMethod=graph_traversal
- evidenceId=graph:KnowledgeAsset:asset-final-verify evidenceType=graph_fact    sourceType=GraphQueryPort::reasoningTrail    retrievalMethod=graph_traversal
```

All 5 distinct pieces of evidence present, correctly typed, zero collisions, zero silent loss, in both confirmations. This exact scenario is now a permanent regression test — three of them, in fact: `EvidenceOrchestratorTest::test_a_knowledge_asset_matched_by_both_document_search_and_graph_traversal_is_classified_as_both`, `::test_a_learning_matched_by_both_memory_search_and_graph_traversal_is_classified_as_both`, and `::test_graph_document_and_memory_evidence_together_are_all_retrieved_with_no_item_lost_or_misclassified` — not just one-off scratch checks.

## What was deliberately NOT run against live/production data

Per correction #8, every test above — including the three added for this fix — uses an isolated, in-memory test database (`BuildsBrainSchema`/`BuildsAiIntelligenceSchema` factory-built schema) and hand-constructed fixtures. The ad hoc verification scripts used to first reproduce and then confirm the fix were temporary files, deleted immediately after each run, leaving no trace in the repository (confirmed via `git status` before and after). No test in this initiative queries or modifies the live dev MySQL/Neo4j instances the pre-existing `docs/master-kg-audit/` audit used for its own read-only verification.
