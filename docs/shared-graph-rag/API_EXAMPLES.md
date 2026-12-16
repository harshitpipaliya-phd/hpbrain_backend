# API Examples

Per-product response shapes, not a shared network API (see `PHASE_2_SHARED_ARCHITECTURE_DESIGN.md` §1 for why). Only Enterprise Brain is implemented; these are real request/response shapes from the updated `KnowledgeAskController` and `AiController::summarizeEvidence()`, additive over what existed before.

## Enterprise Brain — `POST /api/v1/knowledge/{tenantId}/ask`

Request:

```json
{ "query": "sources-unique-marker" }
```

Response, evidence found and validly cited (new fields: `conflicts`, `retrievalTraceId`; `sources[].id` now carries the internal `evidenceId`, e.g. `graph:Signal:sig-src-1`, instead of the bare row id — this is also the id the model was shown and had to cite correctly):

```json
{
  "query": "sources-unique-marker",
  "documentsFound": 1,
  "answer": "grounded answer",
  "answerStatus": "ok",
  "sources": [
    { "id": "graph:Signal:sig-src-1", "type": "Signal", "score": 1.0, "excerpt": "Step 1: Signal \"sig-src-1\"..." }
  ],
  "conflicts": [],
  "retrievalTraceId": "0b1e2e2a-...-uuid"
}
```

Response, the model cited an id it was never shown (dropped, not substituted — the behavior this initiative fixed):

```json
{
  "query": "sources-unique-marker",
  "documentsFound": 1,
  "answer": "grounded answer",
  "answerStatus": "ok",
  "sources": [],
  "conflicts": [],
  "retrievalTraceId": "..."
}
```

Response, nothing retrieved (unchanged from before this initiative):

```json
{ "query": "no-such-term-anywhere-zzz", "documentsFound": 0, "answer": null, "answerStatus": "ok_no_evidence", "sources": [] }
```

Response, no AI provider configured (unchanged — no `sources` key at all, same as before):

```json
{ "query": "sources-unique-marker", "documentsFound": 1, "answer": null, "answerStatus": "ai_not_configured" }
```

Response, a configured evidence budget trimmed the result (new fields `truncated`/`truncationReasons`, present — `false`/`[]` — on every branch above too; real capture, `GRAPH_RAG_MAX_EVIDENCE_ITEMS=1` against a fixture with 3 genuinely retrievable items — trim and still answer, never a rejection):

```json
{
  "query": "eb-org-query-marker",
  "documentsFound": 1,
  "answer": "grounded organizational answer",
  "answerStatus": "ok",
  "sources": [
    { "id": "doc:2b508205-68dc-4c8e-9e6b-7ef95e048d1c", "type": "document", "score": 0.5, "excerpt": "eb-org-query-marker" }
  ],
  "truncated": true,
  "truncationReasons": ["max_items_exceeded"],
  "conflicts": [],
  "retrievalTraceId": "70a42171-73bf-4f0e-acd4-8237a476089f"
}
```

## Enterprise Brain — `POST /api/v1/ai/evidence/summarize`

Request:

```json
{ "signalId": "<a real signal id>" }
```

Response, the model cites the real evidence id (unchanged shape — `VerbResult::decided`):

```json
{ "state": "DECIDED", "value": { "summary": "Evidence summary." }, "confidence": null, "evidenceRefs": ["<evidence-id>"] }
```

Response, the model cites only a fabricated id (new behavior — previously this silently substituted every real evidence id as if the model had cited them correctly; now honestly UNDETERMINED):

```json
{ "state": "UNDETERMINED", "gaps": ["ai_claim_cited_ungrounded_evidence:fabricated-id-not-in-evidence"], "evidenceRefs": ["<real-evidence-id>"] }
```

Response, the model returns an empty `evidenceRefs` list (unchanged — this endpoint's grounding set is always exactly one signal's own evidence rows, so citing nothing specific is read as "grounded in everything supplied"):

```json
{ "state": "DECIDED", "value": { "summary": "Evidence summary." }, "confidence": null, "evidenceRefs": ["<real-evidence-id>"] }
```

## K-12 / G2G

Not implemented (Phases B/C — design only). See `PHASE_2_SHARED_ARCHITECTURE_DESIGN.md` §3-4 for the planned shape; it follows the same `sources`/`conflicts`/`retrievalTraceId` additive pattern on each product's own existing ask/explain/narrative endpoints.
