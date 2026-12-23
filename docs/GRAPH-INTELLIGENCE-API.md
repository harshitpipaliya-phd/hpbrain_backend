# Universal Graph Intelligence API — Enterprise Brain's slice

The canonical contract (response shape, decided semantics across all three products) lives in
`next_lms_erp/docs/intelligence-api/openapi.yaml` and `mapping.md` §11 — this file does not restate it,
only maps it onto this repo's real classes and routes. K-12 and G2G each have their own equivalent mapping
doc (`next_lms_erp/docs/intelligence-api/mapping.md`, `hp_erp/docs/graph-intelligence-api.md`).

EB is REST-only for this feature — no MCP server was added here. K-12's and G2G's own MCP tools reach
these routes server-to-server, never from an MCP client directly.

## Routes

New group in `routes/api.php`, immediately after the existing cross-product quarantine/ingest group,
reusing the same `jwt.cross_product` middleware (`AuthenticateCrossProductCaller`, unchanged — already
accepts service JWTs with `iss: 'K-12'|'G2G'`):

| Capability | Route | Extra gate |
|---|---|---|
| `graph.search` | `POST /api/v1/graph-intelligence/{tenantId}/search` | `permission:read` |
| `graph.traverse` | `POST /api/v1/graph-intelligence/{tenantId}/traverse` | `permission:read` |
| `entity.resolve` | `POST /api/v1/graph-intelligence/{tenantId}/entities/resolve` | `permission:update` (persists a resolution decision) |
| `evidence.retrieve` | `POST /api/v1/graph-intelligence/{tenantId}/evidence` | `permission:read` |
| `recommend` | `POST /api/v1/graph-intelligence/{tenantId}/recommend` | `permission:create` |

This group never touches, and is never nested inside, the existing `graph/{tenantId}/*` GET routes (this
product's own SPA, bare-JSON ADR-007 contract) or the quarantine/ingest group.

**`recommend` is gated `permission:create`, matching `ReasoningEngineController::recommend()`'s own route
exactly** — it writes `hpbrain_recommendations` and spends money calling an AI provider, so wrapping it
through a lighter permission would bypass that intentional gate. `Role::SERVICE` (what every K-12/G2G
service JWT resolves to) grants only read+update, never create — **a bare cross-product service JWT
therefore cannot reach this endpoint today**; it is reachable only by a human-authenticated token whose
role itself grants `create`. This is the existing permission system working as designed (every other
`recommend`-shaped action in this program already requires a human in the loop), not something introduced
by this feature.

## What each capability reuses — zero changes to any of them

- **`search`/`traverse`** → `App\Domain\Graph\GraphQueryPort::search()`/`path()`/`expand()` (the
  MySQL-backed `GraphProjection` by default, or `Neo4jGraphAdapter` if configured). Both wrap every call in
  `catch (Throwable)` and answer `{available: false, reason}` rather than letting a connection failure
  escape as a 500.
- **`entities/resolve`** → `App\Domain\Graph\Enrichment\EntityResolver::resolve()` +
  `ConfidenceScorer::scoreEntity()` + `EnrichmentGraphLookup` — the same, already-working engine the
  ingestion pipeline uses. Real `status` values: `matched_existing` / `merged_duplicate` /
  `ambiguous_match` / `new_entity` — passed through verbatim, not force-fit into a smaller guessed set.
  `provenance` is honestly `null` for every match/candidate: `EnrichmentGraphLookup` reads the Neo4j sync
  outbox, which keeps no original provenance for an already-projected node — not invented here.
- **`evidence`** → `App\Repositories\EvidenceRepository` against `hpbrain_evidence` (native `confidence
  DECIMAL(6,4)` + `provenance json` columns). `evidence_at` is sourced from `observed_date` (falling back
  to `created_date`) — the same preference every other reader of this table in this repo already uses.
  `verified` is computed as `status === 'verified'`, but no writer in this repo currently sets that value
  (`status` defaults to `'active'`, free-text) — implemented exactly to spec, will realistically read
  `false` today; a real, pre-existing data gap, not a bug in this wrapper.
- **`recommend`** → the same underlying call `ReasoningEngineController::recommend()` already makes
  (`$this->recommend->run($tenantId, $signalId, $actorId, $role)`), including its own pre-check that the
  named signal exists for this tenant.

## Audit

Every call writes one `hpbrain_audit_logs` row (`entity_type: 'graph_intelligence'`, `entity_id:
$tenantId`, `action`, `actor_id` from the cross-product caller's `auth.userId` attribute, `actor_name`
from `auth.onBehalfOf` when present, `changes: {capability, params_summary, confidence?,
provenance_summary?}`). The pre-existing `App\Repositories\AuditRepository::insert()` was found to write a
`created_date` column `hpbrain_audit_logs` doesn't have (the real column is `created_at`) — looks dead;
this feature's audit writer uses the dominant, actually-working pattern (`CrmController::audit()`/
`RequirePermission::auditDenial()`'s pattern) instead, not that broken repository method. Not fixed
elsewhere — out of scope for this feature.

## Tests

`tests/Feature/GraphIntelligence/CrossProductAuthorizationTest.php` (15 — happy path for both `K-12` and
`G2G` service tokens, plus 5 unauthorized cases: no token, malformed, expired, wrong issuer, missing
`tenant_id` claim — all confirmed to return the correct 401/403 shape, never a 500) and
`GraphIntelligenceEndpointsTest.php` (10 — one happy-path + one bounds-rejection per capability, against
the default `GraphProjection` path, no live Neo4j required). Full-repo regression: 1841/1849 passing (the
6 failures pre-existing and unrelated, confirmed via `git stash`).
