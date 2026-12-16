# Retrieval Trace Examples

Real output, from an actual `EvidenceOrchestrator::build()` call against a seeded fixture in this session (not production data — a test fixture, run specifically to produce this example honestly rather than hand-typing a plausible-looking one). Tenant id, signal id, and classification string are the test fixture's own values.

## `RagEvidenceResult::toArray()`

```json
{
    "items": [
        {
            "evidenceId": "graph:Signal:sig-trace-example",
            "evidenceType": "graph_fact",
            "productId": "enterprise_brain",
            "tenantId": "tenant-trace-example",
            "sourceType": "GraphQueryPort::reasoningTrail",
            "sourceId": "sig-trace-example",
            "sourceReference": null,
            "sourceVersion": null,
            "sourceTimestamp": null,
            "graphNodeIds": ["sig-trace-example"],
            "graphRelationshipIds": [],
            "graphPath": null,
            "documentId": null,
            "documentChunkId": null,
            "documentReference": null,
            "evidenceContent": "Step 0: Signal \"trace-example-marker\"; Signal · trace-example-marker; classification=trace-example-marker; severity=low; priority=normal; status=new; source=test; createdDate=2026-08-01 00:00:00",
            "relevanceScore": 1,
            "retrievalMethod": "graph_traversal",
            "permissionValidationStatus": "tenant_scope_checked",
            "authorizationChecksPerformed": ["tenant_scope"],
            "provenanceMetadata": { "originalId": "sig-trace-example", "originalType": "Signal" }
        }
    ],
    "conflicts": [],
    "retrievalTraceId": "9c8309d3-277e-4674-a4fa-c80b025a8da8"
}
```

Notes on what this shows honestly: `sourceVersion`/`sourceTimestamp`/`sourceReference`/`graphPath` are `null` — this installation's graph does not carry a version or a formatted path for a single-node match, and that is reported as `null` rather than a fabricated value. `authorizationChecksPerformed` carries exactly one check (`tenant_scope`) — the only one Enterprise Brain can honestly perform today for this evidence type.

## The matching `hpbrain_ai_audit_logs` row (`evidence.retrieved`)

```json
{
    "id": "25138183-78c7-4799-b473-8301d54995e5",
    "tenant_id": "tenant-trace-example",
    "event_type": "evidence.retrieved",
    "actor_type": "system",
    "related_type": "RagEvidenceResult",
    "related_id": "9c8309d3-277e-4674-a4fa-c80b025a8da8",
    "outcome": "success",
    "payload": "{\"query\":\"trace-example-marker\",\"evidenceCount\":1,\"conflictCount\":0,\"retrievalMethods\":[\"graph_traversal\"]}",
    "created_date": "2026-12-10 09:48:16"
}
```

`related_id` is the same `retrievalTraceId` the caller receives, so a retrieval and its audit row can always be correlated.

## The second row, `evidence.cited` (written after generation, by `EvidenceCitationBuilder`)

Not captured in the same run above (that fixture had no AI provider configured, so generation never ran). Shape, from `EvidenceCitationBuilder::buildFromEvidenceResult()`'s own `payload` construction — verified by code read, not a separate live capture:

```json
{
    "event_type": "evidence.cited",
    "related_type": "RagEvidenceResult",
    "related_id": "<same retrievalTraceId>",
    "payload": {
        "claimedRefs": ["graph:Signal:sig-trace-example"],
        "citedIds": ["graph:Signal:sig-trace-example"],
        "droppedAsFabricatedOrUngrounded": [],
        "gaps": []
    }
}
```

See `tests/Feature/KnowledgeAskSourcesTest.php::test_a_fabricated_citation_is_dropped_not_substituted` for the HTTP-level, end-to-end version of a fabricated ref being dropped.

## Gap-closing follow-up: `graphPath`, the access gate, and budget truncation

Real output, from two actual `EvidenceOrchestrator::build()` calls against seeded fixtures in this session (`tests/Feature/EvidenceOrchestratorTest.php::test_a_graph_fact_carries_a_populated_graph_path` and `::test_a_tiny_item_budget_trims_the_result_and_flags_truncation`), captured the same honest way as the example above.

### A populated `graphPath` (Signal → Evidence, two steps)

The fixture links one `hpbrain_signals` row to one `hpbrain_evidence` row via `signal_id`. `reasoningTrail()`'s own walk — previously computed and discarded — is now kept as `graphPath`, so both the origin node and the node it led to carry an honest, ordered trail:

```json
{
    "items": [
        {
            "evidenceId": "graph:Signal:65f61160-e955-405f-bdf2-30ecfe52a14c",
            "evidenceType": "graph_fact",
            "sourceType": "GraphQueryPort::reasoningTrail",
            "sourceId": "65f61160-e955-405f-bdf2-30ecfe52a14c",
            "graphNodeIds": ["65f61160-e955-405f-bdf2-30ecfe52a14c"],
            "graphRelationshipIds": [],
            "graphPath": {
                "origin": { "label": "Signal", "id": "65f61160-e955-405f-bdf2-30ecfe52a14c" },
                "steps": [
                    { "step": 0, "label": "Signal", "id": "65f61160-e955-405f-bdf2-30ecfe52a14c", "relationship": null }
                ]
            },
            "evidenceContent": "Step 0: Signal \"graphpath-signal-evidence-marker\"; ...",
            "relevanceScore": 1,
            "retrievalMethod": "graph_traversal"
        },
        {
            "evidenceId": "graph:Evidence:25c2ce64-2297-44a5-ba65-08c96f64e523",
            "evidenceType": "graph_fact",
            "sourceType": "GraphQueryPort::reasoningTrail",
            "sourceId": "25c2ce64-2297-44a5-ba65-08c96f64e523",
            "graphNodeIds": ["25c2ce64-2297-44a5-ba65-08c96f64e523"],
            "graphRelationshipIds": ["Signal:65f61160-e955-405f-bdf2-30ecfe52a14c|supported_by|Evidence:25c2ce64-2297-44a5-ba65-08c96f64e523"],
            "graphPath": {
                "origin": { "label": "Signal", "id": "65f61160-e955-405f-bdf2-30ecfe52a14c" },
                "steps": [
                    { "step": 0, "label": "Signal", "id": "65f61160-e955-405f-bdf2-30ecfe52a14c", "relationship": null },
                    { "step": 1, "label": "Evidence", "id": "25c2ce64-2297-44a5-ba65-08c96f64e523", "relationship": "supported by" }
                ]
            },
            "evidenceContent": "Step 1: Evidence \"observation\"; ... Reached via \"supported by\" (hpbrain_evidence.signal_id.)",
            "relevanceScore": 1,
            "retrievalMethod": "graph_traversal"
        }
    ],
    "truncated": false,
    "truncationReasons": []
}
```

`graphPath` reports the order `reasoningTrail()` itself walked the node in (BFS), not a claim of "the shortest route" — honest about what the underlying call promises, same as every other field here.

### A tiny item budget trims the result (and still answers)

Same fixture family (one signal, one document, both matching the query), with `GRAPH_RAG_MAX_EVIDENCE_ITEMS=1`. Three items were genuinely retrieved; the budget keeps the highest-ranked one and drops the rest — never a rejection:

```json
{
    "items": [
        {
            "evidenceId": "doc:d801c05a-ddf9-4599-a8a5-9a5c8cb48699",
            "evidenceType": "document_chunk",
            "sourceType": "hpbrain_knowledge_assets",
            "documentId": "d801c05a-ddf9-4599-a8a5-9a5c8cb48699",
            "evidenceContent": "budget-trim-marker",
            "relevanceScore": 0.5,
            "retrievalMethod": "keyword_only"
        }
    ],
    "conflicts": [],
    "retrievalTraceId": "0c0f16dd-0771-46d5-a5c7-31f7a89b0aa8",
    "truncated": true,
    "truncationReasons": ["max_items_exceeded"]
}
```

The matching `hpbrain_ai_audit_logs` row (`evidence.truncated`, written in addition to the usual `evidence.retrieved` row):

```json
{
    "event_type": "evidence.truncated",
    "actor_type": "system",
    "related_type": "RagEvidenceResult",
    "related_id": "0c0f16dd-0771-46d5-a5c7-31f7a89b0aa8",
    "outcome": "success",
    "payload": {
        "reasons": ["max_items_exceeded"],
        "droppedEvidenceIds": [
            "graph:Signal:35e66643-d815-41f1-95dd-2c503e86392b",
            "graph:KnowledgeAsset:d801c05a-ddf9-4599-a8a5-9a5c8cb48699"
        ],
        "originalItemCount": 3,
        "survivingItemCount": 1,
        "estimatedTokens": 5
    }
}
```

Note the honest overlap this also surfaces: the same knowledge asset row appears once as a dropped `graph:KnowledgeAsset:...` id (its graph-node representation, found via traversal) and once as the surviving `doc:...` item (its document representation, found via search) — two genuinely distinct pieces of evidence about the same row, exactly as `EvidenceOrchestratorTest`'s overlap tests already establish; the budget trimmed one but not the other because the fair-share allocation is per `evidenceType`, not per underlying row.
