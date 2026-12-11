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
