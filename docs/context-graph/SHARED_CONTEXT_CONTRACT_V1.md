# Shared Context Graph — Common Contract, v1

This is Enterprise Brain's copy of the frozen contract shape `App\Domain\SharedContext\ContextObject`/
`Rejected` implement. Hand-copied per product (K-12: `next_lms_erp/docs/context-graph/`, G2G:
`hp_erp/docs/context-graph/`) — no shared package, no network boundary, per the architecture this
initiative has used throughout. JSON casing stays native per product: this repo's `ContextObject::toArray()`
returns camelCase, matching every other EB endpoint. K-12 and G2G return snake_case, matching theirs.

## Field table (semantics frozen; field names below are the canonical camelCase form)

| Field | Type | Required | Nullable | Notes |
|---|---|---|---|---|
| `contextSchemaVersion` | int | yes | no | frozen at `1` |
| `tenantId` | string | yes | no | server-resolved only |
| `userId` | string | yes | no | server-resolved only |
| `sessionId` | string | no | yes | |
| `taskId` | string | no | yes | |
| `intentHint` | string | no | yes | caller-supplied, descriptive only, never used for authorization |
| `role` | string | no | yes | server-resolved only |
| `roleCategory` | string | no | yes | normalized: `viewer\|staff\|admin`; `null` when the native role has no mapping (e.g. the pre-existing `'member'` role gap) — never guessed |
| `module` | string | no | yes | |
| `authorizationScope` | array of string | yes | no (`[]` when empty) | server-computed only |
| `entityType` | string | no | yes | caller-supplied, re-authorized server-side before use |
| `entityId` | string | no | yes | caller-supplied, re-authorized server-side before use |
| `knowledgeRefs` | array of object | yes | no (`[]` when no entity) | never a copied subgraph — see shape below |
| `knowledgeGraphSource` | string or `"mixed"` | yes | yes | aggregate — **advisory only, never authoritative**, see rule below |
| `situation` | string | no | yes | present only when honestly computed |
| `decisionId` | string | no | yes | |
| `decisionType` | string | no | yes | |
| `evidenceRefs` | array | yes | no (`[]`) | |
| `confidence` | float | no | yes | only when calibrated |
| `explanation` | string | no | yes | |
| `sourceRecordRefs` | array | yes | no (`[]`) | EB-specific extension, not part of the cross-product core |
| `assemblyTimestamp` | string (ISO 8601) | yes | no | |
| `accessControlResult` | string | yes | no | e.g. `tenant_scope` |
| `traceId` | string (UUID v4) | yes | no | fresh per call |

## `knowledgeRefs[i]` shape (per-reference provenance)

| Field | Type | Notes |
|---|---|---|
| `entityType` | string | |
| `entityId` | string | |
| `tenantId` | string | |
| `source` | string | one of `neo4j_live \| sql_projection \| not_synced \| graph_unavailable` — never omitted, never defaulted to `neo4j_live` |
| `verified` | bool | `true` only if `source === 'neo4j_live'` |

`source` is derived from `GraphQueryPort::source()` (`'neo4j'` → `neo4j_live`, `'mysql'` → `sql_projection`)
at the moment each reference is built — never from the config default, so a ref always honestly reflects
which backend actually answered.

## Aggregate `knowledgeGraphSource` rule

- `null` when `knowledgeRefs` is empty.
- The single shared value when every `knowledgeRefs` entry has the same `source`.
- `"mixed"` when they don't — and `"mixed"` must never be read as verified. A consumer that cares about a
  specific reference's provenance reads that reference's own `source`/`verified` field, never this
  aggregate.

## `Rejected` vocabulary (frozen)

`unauthorized | ambiguous_scope | not_found` — exactly these three, enforced by the constructor. No fourth
reason without a concrete case that doesn't fit one of these.

## Graph-read failure handling (frozen rule, all three products)

An exception from the underlying graph read (Neo4j connection/query error, or a `GraphProjection` SQL
error) is never silently presented as an empty, successful result. It degrades the knowledge layer only
(one `knowledgeRefs` entry tagged `graph_unavailable`) — the rest of the context still resolves normally.
A clean lookup that genuinely finds nothing is `not_found` (at the whole-assembly level, via `Rejected`, for
EB's single-subject design) or `not_synced` (at the per-reference level) — these two states must never be
conflated.

For EB's entity-specific Knowledge Ask endpoint, `graph_unavailable` means the selected entity could not be
verified. The endpoint returns HTTP 503 with `answerStatus: context_unavailable` and the context trace ID;
it does not retrieve evidence or call the model for that subject. Other context consumers must make their
own fail-closed decision before using an unverified reference.

## Fail-closed rule for any Graph RAG-shaped consumer (e.g. `KnowledgeAskController`)

- `Rejected::UNAUTHORIZED` → reject the entity-specific request outright; never fall back to a broader
  (tenant-wide) retrieval as a substitute answer.
- `Rejected::AMBIGUOUS_SCOPE` → reject with a clarification request; same rule.
- `Rejected::NOT_FOUND` → the entity genuinely doesn't exist; general, non-entity-specific retrieval may
  proceed (this is the same baseline behavior as when no entity was named at all — not a broadening).
- No entity supplied at all → existing behavior, completely unaffected.

## Caching (deferred)

No caching exists anywhere in this layer today. If ever added: `authorizationScope`/`role`/`roleCategory`
must never be cached — always resolved fresh from the current request's verified identity — so a revoked
permission can never survive in a stale, reused context.
