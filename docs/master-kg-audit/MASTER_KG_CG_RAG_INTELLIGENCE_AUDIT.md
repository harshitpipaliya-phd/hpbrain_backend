# Master Knowledge Graph, Context Graph, RAG & Graph Intelligence Audit
### K-12 LMS+PAL · G2G ERP · Enterprise Brain

**Audit date:** 2026-12-08
**Scope:** Read-only, evidence-based technical audit. No application code, database schema, or Neo4j data was modified. No destructive, write, or bulk-sync action was executed.
**Companion documents** (in this same folder): `MASTER_KG_CG_SYNC_AUDIT.md` (SQL→Neo4j pipeline detail and live data verification), `MASTER_KG_CG_MODULE_MATRIX.xlsx` (full module/submodule inventory), `MASTER_KG_CG_SENIOR_MANAGEMENT_REPORT.md` (non-technical summary, with a Gujarati section), `MASTER_KG_CG_IMPLEMENTATION_ROADMAP.md` (pending work and priorities).

---

## 1. Method and how to read this report

This audit combined three kinds of evidence, and every claim below is tagged with which kind backs it:

1. **Direct live verification** (this session) — read-only Cypher/SQL queries run against the real, remote dev databases (MySQL at `202.47.117.220`/`128.199.17.97`, Neo4j at `dev.triz.co.in` ports 7687/7688/7689) via each application's own `artisan tinker`, plus a direct inspection of this machine's Windows Task Scheduler.
2. **Direct code audit** — six dedicated sub-audits (one per product per side: K-12 backend, K-12 frontend, G2G backend, G2G frontend, Enterprise Brain backend, Enterprise Brain frontend), each reading actual source files, routes, migrations, and tests, citing file paths and line numbers.
3. **A pre-existing, independent, same-week audit** already committed inside the K-12 repository (`docs/kg-cross-product-audit-2026-12/`, 17 documents dated 2026-12-07/08, spanning K-12 and G2G) and K-12's own `docs/context-graph/` initiative (19 documents). This audit treats that material as a second, independent source — cross-checking it against live code and data wherever claims overlap, and citing it explicitly wherever it corroborates or adds detail this session did not independently re-derive.

**Verification status legend used throughout:**
- **VERIFIED / YES** — confirmed by direct code read and/or live query in this session.
- **PARTIAL** — real implementation exists but is incomplete, narrower in scope than its name suggests, or only conditionally active.
- **CODE EXISTS BUT NOT WIRED** — a real class/service exists with no route, controller, or scheduled command calling it.
- **NAMED ONLY** — a label, menu entry, or capability slug exists with no working implementation behind it.
- **NOT CONNECTED** — a frontend screen exists but does not call a real/working backend path.
- **NOT FOUND** — searched for and not found anywhere in the codebase.
- **NOT VERIFIED** — plausible or claimed, but this audit could not directly confirm it (states what access would be needed).

**A general finding that applies across this entire report, stated up front because it shapes how every subsequent claim should be read:** at every layer of all three products, there is a recurring, consistent gap between **"a centralized/shared version of this capability is built"** and **"a product-local version of this capability is built."** In every one of the three products' own internal documentation (registries, ADRs, architecture docs), the *centralized/cross-product* version of Knowledge Graph, Context Graph, RAG, or Recommendation Intelligence is consistently described as not yet built or in progress — while the *product-local* version of the same capability is, in most cases, real, substantial, and working. This is not inconsistency or exaggeration in the source material; it is a genuinely accurate description of a real architectural stage all three products are at. The practical implication for leadership: **a very large amount of real KG/CG/RAG/Intelligence capability exists and works today, inside each product separately — the unfinished part is almost entirely the "shared across products" layer, not the base capability itself.**

---

## 2. Executive summary

| | K-12 LMS+PAL | G2G ERP | Enterprise Brain |
|---|---|---|---|
| Live Neo4j scale (nodes / relationships) | **1,609,787 / 3,787,412** (one live instance; a second instance is a one-time migration-copy snapshot, not a live graph — see sync audit §0/§3.0) | **~82,000 of its own canonical nodes** on a 206,225-node / 30.6M-relationship shared instance (shared with EB; ~124,000 of the rest is canonical, the remainder is Enterprise Brain's own data plus an unexplained residue — see below) | **Same shared 206,225-node instance** — but EB's *active read path today is MySQL*, not Neo4j (see §5) |
| Is the live Knowledge Graph UI real? | **Yes — the most extensive of the three**: a centralized Explorer, a KG tab auto-injected into every ERP module, a dedicated admin settings screen, and a third, independent canvas for Organization Management | **Yes**: a real centralized + decentralized Explorer, reused by both surfaces from one backend engine | **Yes**: a real, custom-built Explorer, honestly labeled in its own UI with which store (Neo4j or MySQL) is answering |
| Is Context Graph real? | **Yes — the strongest implementation found of the three**: a named, route-addressable 4-layer Context Graph Inspector (identity, activity, Neo4j-derived readiness/root-blockers, historical trajectory) | **Yes**: a real Context Graph tied to recommendation/decision provenance, with a genuine Neo4j anchor | **Yes**: a real 4-layer service (identity/activity/relationships/history), reused as the context-assembly primitive for the agentic signal pipeline |
| Is GraphRAG real? | **Yes, in two independent pipelines** (teacher-facing "Explain," conversational "Ask"), both genuinely separating retrieval from generation and failing closed rather than hallucinating | **Yes**, one real pipeline (`GraphRagRetriever` + LLM), reused across ≥13 files/screens including a literal `GraphRagRetriever` class the frontend names directly | **Yes**, a real `GraphRagContextBuilder` feeding 12 narrative-generating API endpoints, plus a dedicated cross-product version |
| Is the SQL→Neo4j sync pipeline currently running automatically, unattended? | **No** — the Windows Scheduled Task that drives it has been disabled since before 2026-12-03 | **Partially** — the equivalent task was only re-enabled this week, after a documented period where it was not confirmed running at all | **No** — no scheduled task for this product exists on this machine at all; the pipeline's one proven success was a manual, scoped operator override |
| Centralized cross-product Knowledge Graph (spanning all three products)? | **No** — per K-12's own internal capability registry: "three real, separate stores, not one" | **No**, for K-12; **partially**, for Enterprise Brain (a real, working cross-reference sync exists, but the checkpoint table shows it has never actually been executed) | **No**, as the active default — the Neo4j layer that could be this is deliberately dormant by design (ADR-008) |

**The three most important facts for senior management:**

1. **All three products have built substantially more real Knowledge Graph, Context Graph, and GraphRAG capability than a typical "AI-washed" product announcement would suggest.** The Cypher queries are real and specific, tenant scoping is enforced (with one named exception, now fixed but not yet shipped — see §13), and the GraphRAG implementations correctly separate retrieval from generation and fail honestly rather than inventing answers.
2. **The weakest link across all three products, right now, is operational, not architectural.** The code for synchronizing SQL changes into Neo4j is sound in all three products (and in K-12's case, unusually mature — a trigger-based outbox covering 488 tables, with its own self-healing alerting). But the automatic process that is supposed to run that code continuously has been found stopped, disabled, or never-confirmed-running on **all three products**, independently, within the same week. This is a fixable, largely non-technical problem (enabling scheduled tasks, committing already-written fixes), not evidence the underlying engineering is broken.
3. **"Centralized"/cross-product intelligence is the one genuine gap.** Each product's own internal documentation is candid about this: K-12, G2G, and Enterprise Brain each have their own real graph and their own real intelligence loop, but the layer that would let them share evidence, recommendations, or a single identity across products is, at best, partially built and not yet switched on anywhere.

---

## 3. K-12 LMS + PAL

*Sources: dedicated K-12 backend audit (72 tool calls), dedicated K-12 frontend audit (77 tool calls), this session's own live Neo4j/MySQL queries, and the pre-existing `docs/kg-cross-product-audit-2026-12/` + `docs/context-graph/` material already in the repo.*

### 3.1 Centralized Knowledge Graph

**Status: VERIFIED, extensive.**

- **Backend engine**: `App\Domain\KnowledgeGraph\GraphQueryService` (`app/Domain/KnowledgeGraph/GraphQueryService.php`, 1,033 lines) — a real ontology-driven engine that walks an entity/relationship registry (`OntologyRegistry`/`EntityDefinition`/`RelationshipDefinition`) and, per edge, decides whether to query Neo4j or fall back to SQL, recording which source answered each node. Exposed via `GraphBrowserController`, 10 real routes under `/api/ai/knowledge-graph/browser/*` (modules, submodules, submodule graph, ERP-module graph, search, path-finding, node detail, organization staff-graph).
- **Frontend**: `/ai/knowledge-graph` — `CentralizedKnowledgeGraphExplorer.tsx` (971 lines), a hand-built canvas/force-simulation renderer (no third-party graph library) with real search, a real path-finder (`POST /browser/path`, from-node/to-node/max-depth), module/submodule tree browsing, explicit `idle/loading/ready/not-mapped/error` states, and tenant scoping enforced server-side from the JWT (never trusted from client input).
- **Scale confirmed live, right now**: the underlying `GraphSchema` registry spans **488 MariaDB tables**, covering academics, HR, exams, counselling, library, and transport — a genuinely cross-module design, not a pilot.
- **Self-assessment (K-12's own capability registry, `packages/ai-intelligence-core/src/registry.ts`)**: status `in-progress`, explicitly because this is a **product-local** graph only: *"K-12 already runs a large, live Neo4j graph... it is simply product-specific, reachable only from inside K-12... No shared cross-product query endpoint exists today... three real, separate stores, not one."* This is the single most important nuance for how "centralized" should be read in K-12's context — centralized **within K-12 across all its own modules**, yes; centralized **across K-12/G2G/Enterprise Brain**, no.

### 3.2 Decentralized Knowledge Graph

**Status: VERIFIED, the most extensive of the three products.**

K-12 is unique among the three products in auto-injecting a Knowledge Graph tab into **every ERP module's own screen** (`ModuleKnowledgeGraph.tsx`, wired via `module-category-page.tsx`), gated by a live, per-institute/per-module feature flag that an admin can switch off per module (and, when off, the tab genuinely does not render — a real kill-switch, not cosmetic). On top of that generic tab:

- **Organization Management** gets the full flagship Explorer, not the lighter generic tab.
- Organization Management **also** has a third, independently-built canvas at `/organization-management/knowledge-graph`, reading directly from Neo4j (`GET /api/organization-management/knowledge-graph`), distinct from both the generic tab and the centralized Explorer — the pre-existing audit's own finding K-04 notes these two Organization-Management surfaces are not deduplicated.
- **PAL Coherence Map** (`App\Services\PAL\Coherence\CoherenceMapRepository`, 1,041 lines) is a genuine, independently-built decentralized subgraph for curriculum concepts, with real Cypher confirmed line-by-line (`TEACHES`, `ASSESSES`, `AFFECTS`, `CORRECTS_WITH`, `REQUIRES`/`CROSS_LINKS` prerequisite edges), computing real mastered/ready/blocked learner states with cycle detection.
- **Fees Knowledge Graph** (`FeesGraphRecommendationEngine`) is Neo4j-only, deterministic (no LLM), and degrades honestly (`disabledCards()`) rather than fabricating on a graph outage.
- An admin **Knowledge Graph Settings screen** (`/ai/knowledge-graph/settings`) exists with two real, independent toggle trees (per-module enable/disable; explorer-tree visibility) — though a meaningful slice of its own planned UI (live per-label Neo4j counts, reset buttons) is present in the code but **commented out of the live JSX** — built, then deliberately pulled back, not simply never built.
- Five other per-module "KnowledgeGraph"/"CrossModuleInsightEngine" classes (CurriculumPlanning, Engagement, ExamAssessment, Operations, PAL, People) are route-confirmed real but were not individually deep-read for internal correctness in this pass — same limitation the pre-existing audit documents for the same classes.

**A real, named, structural gap (finding K-01, confirmed by code, now fixed but not yet shipped):** the decentralized path's graph-traversal expansion methods (`expandViaGraph()`/`expandIncomingViaGraph()`) did not apply the same teacher/class-scope narrowing the SQL-side path enforces — explicitly marked `NOT YET ENFORCED HERE` in the code's own comments. A complete fix (adding a `restrictedStudentIds` parameter, enforced in both branches of the relevant methods) has been written and passed a new regression test (4/4), per the pre-existing audit's independent re-verification — but as of this audit, **it is sitting as an uncommitted working-tree change**, not yet merged or deployed.

### 3.3 Context Graph

**Status: VERIFIED — the strongest, most literal implementation of "Context Graph" found across all three products.**

`App\Services\PAL\ContextGraph\LearnerContextGraphService::build()` (380 lines, read in full) genuinely assembles four layers in one call:
- **Layer A — User Context** (SQL: student identity, enrolment, standard/division, subjects)
- **Layer B — Learning Activities** (SQL: diagnostic attempts, practice sessions, engagement telemetry)
- **Layer C — Knowledge Graph Relationships** (**genuinely calls Neo4j** via the same `CoherenceMapRepository` used by the Coherence Map, computing real `readiness_state`, `unmet_prerequisites`, and a cross-concept **root-blocker** detector — gracefully degrading to `available: false` on a graph outage rather than failing the whole request)
- **Layer D — Historical Trajectory** (SQL: competency history, past recommendation/decision log)

Exposed at `GET /api/pal/context-graph/{learnerId}`, rendered at `/pal/learning-intelligence/context-inspector` — a real, dedicated screen with independently-failing empty states per layer (not one blanket empty state) and a graph-aware "Next Best Action" card showing a `Neo4j Prerequisite Verified` badge. A dispatcher class (`ContextGraphResolver`) routes curriculum/assessment/teacher context requests to sibling services, and — importantly — is the actual mechanism the agentic Signal→Case→Recommendation pipeline (§3.5) uses to gather context, meaning this is not a UI-only feature; it is load-bearing infrastructure for K-12's own intelligence loop.

A real, previously-silent defect in this layer's own audit trail was found and fixed: `ai_audit_logs` was missing the columns needed to record whether a given AI call used knowledge-graph grounding, so every such call was silently falling back to log-file-only recording — fixed by a dedicated migration, confirmed present.

### 3.4 RAG and GraphRAG

**Status: VERIFIED, real, and more architecturally disciplined than a typical vector-RAG stack — but no vector database exists anywhere in this codebase.**

- **No vector DB** (pgvector/Pinecone/Qdrant/Weaviate): confirmed absent by a repo-wide grep. All retrieval in K-12 is graph traversal + SQL, never embedding similarity search. Management should not expect to find a conventional vector-RAG architecture here — what exists instead is, for this domain, arguably more explainable.
- **Pipeline 1 — Coherence "Explain"** (teacher-facing): `GraphRagRetriever` (retrieval only, zero LLM calls in the class by design) feeds `CoherenceMapController::explain()`, which resolves a per-tenant-configured LLM and sends a system prompt that explicitly forbids inventing any fact not present in the retrieved context. Fails with an honest 503 on a graph outage or unconfigured LLM — never fabricates. **Route-wired, VERIFIED.**
- **Pipeline 2 — Conversational "Ask"**: `PalGraphContext`/`AskService`, wired to `POST /api/ai/ask` (plus `/ask/stream`, `/translate`, `/intents`), draws grounding from **both** the PAL concept graph and the centralized ontology graph. **VERIFIED**, with the caveat that the exact line where the LLM call fires was inferred from class dependencies rather than fully line-read.
- **A distinct third pipeline — Career Intelligence**: a dedicated, separately-seeded career-pathway subgraph on the same Neo4j instance, with real, verbatim Cypher (`REQUIRES_STREAM`, `REQUIRES_SUBJECT`, `REQUIRES_EXAM`), feeding narrator classes. **Route-wired, VERIFIED** at the route level.
- **"Ask your curriculum content" (Knowledge RAG)**, `/ai/knowledge-rag`: real, with genuine source citations shown as pill chips per answer, an honest three-state contract (`ok` / `insufficient_evidence` / `model_unavailable`), but confirmed **narrow in scope**: plain cosine similarity (no vector DB), scoped to one institute's own ingested curriculum documents only — not circulars, not policies, not shared across products. K-12's own registry: `status: in-progress`, `today: partial`.
- **The global chat assistant** (`ChatbotPanel.tsx`, app-wide) shows real per-message citations fronting a "governed twelve-stage pipeline," but has **no** "related topics"/"explore further" graph-based suggestion surface anywhere — confirmed by an exhaustive grep.
- **The MCP/chatbot tool layer is, despite its scale (~115 tool classes), almost entirely SQL** — a repo-wide grep found only 1 of ~115 tools reaches the knowledge graph, and only indirectly through a service layer. **"AI agents can query the knowledge graph" is not generally true of this tool ecosystem — it is true of two specific, narrow pipelines (above), not the MCP layer broadly.**

### 3.5 Graph Intelligence

**Status: VERIFIED, real, and genuinely agentic in the governed sense (detect → analyze → explain → recommend, with human approval gating) — but several "Agent"/"Risk"-named modules are confirmed plain SQL, not graph-powered.**

- `App\Domain\AI\Agents\AgentContext` (337 lines, read in full) is the real mechanism: every "agent" in the system receives exactly this object and nothing else — no raw database connection, no ability to construct its own queries. It injects the centralized `GraphQueryService` **and** `ContextGraphResolver` alongside pure-SQL stores, gates every read/write by a permission manifest, and automatically supersedes any prior pending recommendation for the same subject+action (real duplicate suppression, not a stub). **Confirmed scheduled** every minute via `Kernel.php` for Fees, Users, Attendance, Exam, Timetable, Admission, and Transport sequence pipelines — each "a no-op for every tenant that hasn't explicitly opted in."
- **Per-module recommendation screens exist and work for at least 7 modules** (Fees, PAL/teach-learn, exam-assessment, curriculum-planning, engagement, new-pal, plus a standalone PAL "Recommended Next" student card) — each hitting a real `GET /api/ai/{module}/recommendation-intelligence` endpoint with real loading/error states. **This directly contradicts a naive reading of K-12's own capability registry**, which states "Recommendation Engine: Not built" — that statement, read in context, refers specifically to a *planned, centralized, cross-product* recommendation engine, not these real, working, per-module ones. Both facts are true simultaneously; conflating them would under-report real, shipped work.
- `app/Agents/*` (Admissions, Attendance, CurriculumPlanning, Engagement, Exam, ExamAssessment, Fees, NewPal, TeachLearn) — confirmed **scheduled and real**, but **pure SQL, zero Neo4j references**, despite the "Agent" naming. Not every "Agent"-named class implies graph or AI sophistication.
- Risk/prediction modules (Academic, Admissions, Attendance, Exam) are confirmed **SQL only**. A graph-aware risk metric (`PalMasteryTrendResolver`) exists in code but is **deliberately not wired** into the live risk branch yet — a reasoned, documented deferral (switching it on today would make most real interventions' outcomes read as "inconclusive" because PAL/ESO graph coverage isn't yet universal), not an oversight.
- A teacher-facing intervention card (`InterventionSignalsCard.tsx`) surfaces a "fully governed agent (hypothesis, evidence, explanation, draft recommendation, never auto-executes)" — explicitly its own first frontend caller anywhere in the repo, and explicitly view-only for teachers by design (approve/reject is administrator-only).

### 3.6 Frontend display verification summary

Everything in §3.1–§3.5 above was independently confirmed to have a **real, route-addressable frontend screen** calling a **real backend endpoint** (not a mock), with the following honest exceptions: two graph-visualization screens under PAL (`app/pal/new/_components/KnowledgeGraphView.tsx`, `ConceptRelationshipGraph.tsx`) use a real library (`@xyflow/react`) but their backend data source was not fully traced in this pass — flagged **UNVERIFIED/PARTIAL**, not asserted either way. A standalone "Recommended Next" student card silently hides itself on any API failure rather than showing an error — a real UX choice worth flagging (you cannot tell from the UI whether the feature is broken or simply has nothing to recommend today).

---

## 4. G2G ERP

*Sources: dedicated G2G backend audit (63 tool calls, including live Neo4j/MySQL queries), dedicated G2G frontend audit (72 tool calls), this session's own live verification, and the pre-existing cross-product gap register for the G2G-specific findings it contains.*

### 4.1 Centralized and decentralized Knowledge Graph

**Status: VERIFIED — one real engine backs both surfaces, as designed.**

`App\Http\Controllers\AI\GraphBrowserController` + `App\Domain\KnowledgeGraph\GraphModuleBrowser` back **both** the Centralized Explorer (`/ai/knowledge-graph`) **and** the Decentralized Module Graphs (under Platform Services) — "one engine, gated by the same existing capability link," per the route file's own comment. 10 real routes confirmed under `/api/ai/knowledge-graph/*` (health, inventory, modules, submodules, family graph, sync-health, label graph, search, path, path-by-template, node detail). The frontend's Graph Explorer (`GraphCanvas.tsx`, hand-rolled SVG + D3 force simulation, explicitly "ported from the K-12 LMS+PAL reference") provides real search, a real path-finder, and per-module sync-health panel (live `pending`/`processing`/`dead_letter`/`failed` counts per source table — an operational view, not decoration).

**A significant, newly-surfaced correction: two parallel, uncoordinated Neo4j write pipelines exist for the same ERP graph.**
1. **Pipeline A (legacy)** — `Neo4jProjector`, event-store-driven, writes **bare, untagged** labels with no tenant property on the node itself. Its own docblock documents a cross-tenant read bug this caused (any authenticated caller could previously read any other organization's whole graph via `OrganizationGraphController`), since patched. Live usage is minimal (37 rows processed, ever).
2. **Pipeline B (canonical)** — `G2gGraphProjector`, driven by **144 live MySQL triggers across 48 tables**, feeding a transactional outbox (`g2g_graph_outbox`), confirmed firing in real time. Every node is `:G2gNode`-tagged with a proper tenant-scoped uid.

Both pipelines write overlapping label/property space on the **same** Neo4j database with no code reconciling them — a real, currently-unresolved architectural risk (see sync audit document §2.0 for detail), already manifesting as one concrete user-visible gap: the canonical Explorer's queries only match `:G2gNode`-tagged patterns, so it currently shows **zero** skill-requirement data for any job role, even though that data fully exists under the legacy pipeline's untagged labels (87,804 SQL rows' worth).

**The "CRM Knowledge Graph" is the clearest example found anywhere in this audit of KG branding on a feature that is not a graph at all**: `CrmKnowledgeGraphController` (`/crm/.../knowledge-sources`, `/entity-relationships`, `/account360`) is confirmed **100% plain SQL** against a flat adjacency table — no Cypher, no Neo4j, anywhere in the file. Real and working, but **NAMED ONLY** as a knowledge graph.

### 4.2 Context Graph

**Status: VERIFIED, genuinely Neo4j-backed.**

`App\Http\Controllers\AI\ContextGraphController` (full file read): for one AI recommendation, assembles (1) the SQL reasoning/evidence chain, (2) SQL decision history, and (3) a **genuine Neo4j anchor** — resolved by looking up the related entity, validating its label against the shared graph schema, and querying the same `GraphModuleBrowser` engine the Knowledge Graph screen uses, so both screens "agree on the same data" by explicit design. Never fabricates an anchor — returns an honest null with a stated reason (e.g., "exists in SQL but has not yet synced to the knowledge graph") when one can't be resolved. Route: `GET /ai/context-graph/{recommendation}`, rendered at `/ai/context-graph` on the frontend with the same honest-null handling confirmed independently by the frontend audit.

**Naming caution, worth flagging to management directly**: several *other* G2G classes named "...Context" (`OrganisationContext`, `WorkflowContext`, `AgentContext` for the Organization Agent) are real and load-bearing — but are flat SQL fact bundles for LLM grounding/anti-hallucination, **not graphs**. "Context Graph" as a term in this codebase covers one real graph feature plus several unrelated (but real) flat-context mechanisms; the distinction matters for an accurate inventory count.

### 4.3 RAG and GraphRAG

**Status: GraphRAG VERIFIED and real; vector/embedding RAG effectively does not exist.**

- **No working vector DB/embedding RAG**: a `document_master.embedding` BINARY column exists in the schema, but a targeted grep confirms **nothing writes to it anywhere in the codebase** — a dead column, not a working feature. Document search is plain MariaDB FULLTEXT. **Classification: NAMED ONLY.**
- **GraphRAG — the standout real finding for G2G**: `App\Services\Competency\GraphRagRetriever` (explicitly documented as an independent parity build matching K-12's own `App\Services\PAL\Coherence\GraphRagRetriever` class — same discipline, separately implemented, not shared code or a shared graph) performs pure Cypher retrieval against the canonical `:G2gNode` graph, with zero LLM calls inside the retrieval class itself. Confirmed real callers completing the retrieval→generation loop: `CompetencyGapController::narrative()` (`GET /api/competency/gap/narrative`) and `MobilitySuccessionController::explain()` (`GET /mobility/successions/{id}/explain`) — the latter is the exact endpoint the frontend audit independently found wired to a real succession-planning screen, naming the backend class `GraphRagRetriever` directly in its own code comment. A further 11 files reference the same retriever class across Competency/Mobility/Performance/Talent screens (pattern confirmed broadly adopted; not every one of the 13 total call sites was individually traced to a route in this pass).
- **The frontend independently confirmed the single strongest piece of RAG grounding evidence found across all three products**: a CRM "Ask" chat widget renders **explicit, literal, per-message source citations**, with an honest "uncited" disclosure when none exist — not a generic footnote.
- **Anthropic/Claude is catalogued as an available LLM provider but is explicitly not callable** — the provider catalog lists it with "no request shape on purpose," because its API shape differs enough from the generic client that a wrong request would go out on the wire if it tried. **Classification: NAMED ONLY** for this specific provider.

### 4.4 Graph Intelligence

**Status: real intelligence exists, but it bifurcates cleanly into a large SQL-only rule framework and a smaller, genuinely graph-grounded set of "explain" endpoints — do not read "Intelligence" as one undifferentiated graph-powered capability.**

- `InsightService`/`DetectorRegistry` (Commercial/Cross/HR/Platform detectors, e.g. `LearningCapabilityGapDetector`) — confirmed **SQL only**, zero Neo4j references, wired to real routes (`/api/intelligence/overview|insights|detectors`). Disciplined, cross-module, authorization-first — but not graph-based despite living in a module called "Intelligence."
- The genuinely graph-grounded "Graph Intelligence" in G2G is the `GraphRagRetriever`-fed narrative/explain endpoints from §4.3 — SQL-computed numbers, Neo4j-traversed context, LLM-narrated explanation.
- **A naming caution found directly in the code's own comments**: `MobilityTransferController::departmentSkillImpact` and `MobilityPromotionController::readiness` are explicitly doc-commented as *"deterministic graph traversal only, no LLM layer"* — but on inspection, "graph traversal" there means ordinary SQL relational joins, not Neo4j. **Do not take a code comment's use of the word "graph" as proof of Neo4j involvement anywhere in this codebase — verify the implementation each time, as this audit did.**
- A real agentic framework exists (`AgenticAgentController` family, generic multi-agent run/tool/workflow/analytics/reflection surface) plus a dedicated, ref-cited, anti-hallucination "Organization Agent" (`AgentGateway`) — both **VERIFIED IN CODE AND WIRED**, SQL/LLM-based, not Neo4j-based.
- GTM sales agents (Deal Coach, Outreach, Prospecting, RevOps, Customer Success) — real, SQL-rule-driven risk flags narrated/prioritized by an LLM, no Neo4j.

### 4.5 Frontend display verification summary

The G2G frontend audit independently confirmed every backend-side claim above has a real, working UI counterpart: the Centralized/Decentralized Explorer, Context Graph, GraphRAG-grounded succession "explain" panel, and CRM citation-bearing chat widget are all **YES — VERIFIED WORKING**. The one capability explicitly **NOT CONNECTED** on the frontend is "Knowledge & RAG" as its own standalone capability screen (`/ai/knowledge-rag`) — it falls through to a generic description-only page, and the product's own capability registry states plainly: *"There is no ingestion pipeline and no retrieval contract, so nothing grounds an answer in them automatically."* An important, separate discoverability nuance: every AI/KG/CG screen in G2G is intentionally kept out of the ordinary customer sidebar and reached only via an admin-facing header launcher — real and working, but for administrators/power users via a secondary nav surface, not for an everyday user browsing modules. The CRM Ask widget and the global per-page agent panel are the two exceptions, mounted directly on ordinary module pages.

---

## 5. Enterprise Brain

*Sources: dedicated EB backend audit (97 tool calls, the most thorough of the nine — including reading committed operator logs and three new feature-test files in full), dedicated EB frontend audit (68 tool calls), and this session's own extensive live verification (config, scheduler, and direct Neo4j queries).*

### 5.1 The one fact that governs everything else in this section

Enterprise Brain's `GraphQueryPort` interface has two real, complete implementations — `GraphProjection` (MySQL) and `Neo4jGraphAdapter` (Neo4j) — and a single chokepoint (`IntelligenceServiceProvider::register()`) decides which one answers **every** graph read, for every tenant, with no per-request override. That chokepoint defaults to MySQL, and does so **by explicit design**, per ADR-008, which named MySQL the sole v1 store and designed the Neo4j adapter as "an adapter, not unpicking call sites" for later. **Enterprise Brain's live, user-facing Knowledge Graph today is backed by MySQL, not Neo4j.** The Neo4j backend of that same abstraction is fully real, unit-tested, feature-complete code — reachable, credentialed, and (per §5.5) demonstrably populated by a manual operator run — but it is not what answers a production read today. The frontend is transparent about this: the Graph Explorer's own UI literally shows a "Source: Neo4j | MySQL" badge and states outright, in its own copy, that Neo4j is populated but not yet the active read source.

### 5.2 Centralized and decentralized Knowledge Graph

**Status: the abstraction and ~20 routes are VERIFIED IN CODE AND WIRED against MySQL; the Neo4j backend of the same abstraction is CODE EXISTS BUT NOT WIRED as the live read path.**

- A single declared vocabulary (`GraphVocabulary`) enforces every query on both read and write paths: **14 node labels** across 5 families (organization: Organization, Department; people: Person; student: Student; academic: Standard, Subject, Dataset; intelligence: Signal, Evidence, Case, Hypothesis, Recommendation, Decision, Capability) and **20 relationship types**, each carrying a documented SQL provenance. No generic/catch-all edge type is ever actually written.
- ~20 real API routes (`graph/{tenantId}/overview|expand|node|summary|vocabulary|search|trail|path|entity`, plus 12 separate "graph narrative" endpoints across Analytics/Risk/Capability/Signal/Recommendation/Operations controllers sharing one trait, `BuildsGraphRagNarrative`) are confirmed wired to real controllers, answering from MySQL today.
- **One telling piece of direct code evidence that the shared Neo4j instance has other products' data on it**: `Neo4jGraphAdapter::path()`'s own code explicitly filters out any node on the shared graph "carrying a label this installation has not declared," with a comment stating plainly that this project's own audit found exactly this — i.e., Enterprise Brain's own developers already noticed foreign data on the shared instance, independently of this audit.
- **Frontend** (`src/components/workspace/GraphExplorer.tsx`, 1,296 lines) — entirely hand-built (no third-party graph library), with real search, a real path-finder that **honestly tells the user path-finding is unsupported today** ("needs Neo4j as the active graph source... this installation currently reads the MySQL projection instead" — an honest capability gate, not a fake result), module/entity/relationship filters, and a "Data quality" panel showing shown/total coverage so users aren't misled by a partial draw. Reused as a "View module graph" entry point from 20 different call sites across the app (Executive Dashboard, Memory, Signal Dashboard, Deliberation Workspace, Capability, Mental Models, Department, Ingestion, Evidence, Person — broad, real integration, not an isolated screen).
- The product's own capability registry status for this capability: `in-progress` — *"Partly there... A write contract other products can contribute through is still to come."*

### 5.3 Context Graph

**Status: VERIFIED IN CODE AND WIRED, and independently load-bearing for a second real feature.**

`ContextGraphService::build()` (255 lines, read in full) assembles four layers for `Person`/`Organization`/`Department` subjects: identity (via the active `GraphQueryPort` — MySQL today), activity (SQL), relationships (via `reasoningTrail()`), and history (SQL). Explicitly documented as containing **no generation and no model call** — "nothing here is generated." Wired to `GET context-graph/{tenantId}/{subjectType}/{subjectId}`, and independently consumed as a document source inside `GraphRagContextBuilder` when a caller of the knowledge-ask endpoint names a subject — i.e., Context Graph is not just a screen, it is infrastructure the RAG pipeline itself calls.

**Frontend**: rendered inside the "AI Assistant" screen's scope panel — identity, recent activity, relationships (with an "Explore in Graph" jump), and history, with explicit, distinct error states for a temporarily-unavailable graph (503) versus an unsupported entity type (422).

**Cross-product version — real but poorly discoverable**: a dedicated "Person Profile" screen (`/person/{tenantId}/{g2gUserId}/profile`+`/narrative`) genuinely fetches and displays separate G2G, Enterprise Brain, and K-12 sections for one person, with an honest "not yet confirmed" state for K-12 specifically. Backing it, `CrossProductIdentityResolver` proposes matches across K-12/G2G/EB by email, scored by corroboration volume, **never auto-confirmed** — a human must review. At the time of the backend audit, **73 proposals existed, zero were confirmed**, and the proposer command is not scheduled anywhere — meaning the K-12 leg of every cross-product profile lookup will report "not found" until a human works through that queue. The frontend independently confirms this screen is **sidebar-visible only to the `admin` role** (not tenant_admin/manager/analyst/viewer/member) and has **no inbound link from anywhere else in the app** — a real, working feature that is, in practice, undiscoverable outside of an administrator deliberately navigating to it and typing a numeric user ID by hand.

### 5.4 RAG and GraphRAG

**Status: real, wired, and recently repaired — with one notable class confirmed built-but-dead.**

- **No vector database** — by explicit v1 architectural decision. Embeddings (Gemini `text-embedding-004`) are stored as a JSON column on `hpbrain_knowledge_assets` and scored by PHP-side cosine similarity. The retrieval class's own docblock calls this "a v1/MVP shape" plainly.
- `RetrievalService` (467 lines) — real semantic search over knowledge assets and organizational memory (learnings/mental models/ESO definitions), with keyword-only fallback for anything not yet embedded. **Self-documented dead code found and confirmed independently**: its only intended caller, `RagService`, has **zero non-test callers anywhere in the app** — confirmed by this session's own grep. `RetrievalService` is in fact wired, but through a *different* consumer (`GraphRagContextBuilder`), not through `RagService`, which remains dead.
- **The real, working GraphRAG pipeline**: `GraphRagContextBuilder::build()` merges document retrieval, organizational-memory retrieval, and a graph-traversal walk over intelligence-family nodes (via the active `GraphQueryPort`, MySQL today) into one deduplicated context, consumed by `KnowledgeAskController::ask()` (`POST knowledge/{tenantId}/ask`). That controller's own docblock is unusually candid: *"RetrievalService and AiGateway::completeWithRag() were both fixed earlier this session and had zero callers anywhere in the app — fixing them made them correct, not used. This is Phase 6's first real caller."* **This is a first-hand, in-repo admission of exactly the "backend built, never actually called" pattern this whole audit is designed to catch — and evidence that it has, at least once, since been remediated.**
- The 12 "graph narrative" controllers (§5.2) are a second, real, separate GraphRAG consumer — every one calls a real LLM (DeepSeek today) and is billed per call.
- **Frontend**: a "Grounded Q&A" box shows real per-answer **sources with confidence scores**, with an honest `ok` / `ok_no_evidence` ("No supporting evidence was found — treat this answer with caution") / `ai_not_configured` / `ai_call_failed` state contract — no silent fallback. A separate "Conversational AI" console deliberately renders its grounding-facts panel **first**, before the chat box, with the developer's own stated reasoning: *"'This assistant is grounded in your data' is a claim, and an administrator has no way to check it from a chat window... The panel shows exactly what the assistant was told."*

### 5.5 Graph Intelligence

**Status: substantially real, LLM-backed, and the most rigorously governed reasoning pipeline found across all three products — with one capability area, predictive forecasting, confirmed absent entirely.**

- `RecommendVerb` (408 lines, read in full) is the clearest "real intelligence" artifact found in this whole audit: a governance check, a cost-free `ground()` step that pulls real evidence and feeds the live learning loop, a `reason()` step that calls a real LLM and then validates the response through a `GroundedClaims` guardrail that **drops any claim citing evidence IDs not actually supplied**, enforces that an `intervene`/`escalate` category must bind to a real, tenant-owned operational object, and reports an honest `UNDETERMINED` with specific named gaps rather than inventing an answer when anything is missing. Proven end-to-end by a feature test confirming tenant isolation (zero writes on a cross-tenant attempt), sufficiency gating, and binding enforcement.
- `PatternDetector` (495 lines) performs genuine OLS trend-fitting with a proper statistical significance test — not a naive two-point comparison (the code's own docblock documents a prior, wrong approach and why it failed). `RiskAnalyzer` (1,024 lines) derives every risk from a real predicate over real aggregates, with an honest `impactKind: magnitude_proxy` flag whenever no real cost data exists — and even derives **meta-risks about the intelligence loop's own health** (e.g., "N of M recommendations have no evidence linked"). **Both SQL only, no LLM, no graph needed.**
- **Learning loop**: `MemoryGrounding` is the single most candid piece of self-documentation found in this entire audit — its own docblock states plainly that an earlier version was *"implemented and correct"* per the team's own prior notes, but had in fact never once executed successfully, because it disagreed with the real schema in three places and threw a SQL error on every path. Since rewritten and proven end-to-end (outcome → event → background processing → a durable "learning" row → immediately retrievable by future reasoning), with a real, auditable "reuse rate" KPI — and this loop genuinely feeds the live `RecommendVerb` path above, not just a standalone demo.
- **Cross-product identity** is pure SQL (direct cross-schema joins against G2G's and K-12's user tables), not graph-based, despite route comments calling it "cross-product GraphRAG" — zero Cypher involved. The G2G and EB legs work today (same database, no identity resolution needed); the K-12 leg is non-functional pending human review of the 73-proposal queue (§5.3).
- **"Agentic" AI**: a real, governed, single-tool-call wrapper exists (ported from G2G's own equivalent), whose own docblock states plainly **"No model is called."** This is a genuine, audited capability — but it is not autonomous or LLM-driven agency. **Classification: NAMED ONLY relative to any "autonomous agent" claim; VERIFIED IN CODE AND WIRED as a governed, single-step tool-execution feature.**
- **Predictive intelligence (forward-looking forecasting)**: confirmed **NOT FOUND** anywhere in the codebase. The closest real things are backward-looking trend-significance detection and historical-frequency risk scoring — neither is a forecast.
- **Frontend corroboration**: the "Agent Monitor" screen's own top-of-file comment states explicitly: *"visualization only, as explicitly scoped... NOT the autonomous agent framework (planning/delegation/orchestration) that was deliberately not built."* A separate, defined API module (`reasoning-engine.ts`, covering missing-evidence/duplicate-signal/early-warning detection) was confirmed to have **zero frontend callers anywhere** — built, never wired to a screen.

### 5.6 The sync pipeline's real-world proof point (see the companion sync-audit document for full detail)

Enterprise Brain's Neo4j write path (`GraphDrain`/`Neo4jWriter`) is a documented no-op under its default configuration — but committed operator logs (`storage/logs/drain_loop.sh`/`.out`, read directly) show a real, manual, scoped override actually drained a 59,292-row backlog down to 20,388 against the live shared Neo4j instance, in batches of up to 1,500, with real infrastructure failures along the way (remote MySQL socket errors, Neo4j Bolt connection resets) that explain exactly why the double-gate defaults to off. **The capability is proven to work; it is just not what runs automatically today.**

### 5.7 Frontend display verification summary

Every backend capability in §5.2–§5.5 was independently confirmed to have a real, working frontend counterpart, with two honest exceptions: the cross-product Person Profile screen (real, but admin-only and undiscoverable — §5.3), and the Reasoning Engine API module (real, but zero callers — §5.5). The frontend's own navigation model has no URL router at all (a single React state variable, not bookmarkable routes) — a UX/engineering note, not a KG/RAG finding, but worth knowing when trying to link directly to any EB screen.

---

## 6. Cross-product integration

| Claim | Status | Evidence |
|---|---|---|
| EB and G2G share one physical Neo4j instance | **Implemented** | Confirmed independently by both products' own live queries against `dev.triz.co.in:7687`, returning the same 206,225 nodes / 30.6M relationships |
| EB and G2G share one physical MySQL schema | **Implemented** | EB's own `config/database.php` states directly that its connection points at the same `hp_erp_17112026` schema the institute/G2G ERP uses — 171 non-`hpbrain_` tables live alongside EB's own tables in the same database. `CrossProductIdentityResolver` performs live cross-schema joins against this. |
| K-12's graph is isolated from both | **Implemented (isolation, not integration)** | K-12 runs on a wholly separate Neo4j instance (port 7688); G2G's code actively, deliberately guards against ever connecting to that port; no code in any of the three repos was found connecting K-12's graph to either of the other two. |
| G2G → EB cross-reference sync (pulling EB's signals/evidence into G2G's graph) | **Built, configured, never executed** | `g2g:eb-crossref-sync` command and `eb_crossref_sync_state` checkpoint table both exist and are wired to a real, rights-gated menu entry (`/ai/knowledge-graph/enterprise-brain`) — but the checkpoint table has zero rows, meaning the command has never been run with `--execute` in this environment. |
| Cross-product identity resolution (one person recognized across K-12/G2G/EB) | **Partially integrated** | Real, working proposer/confirm mechanism exists in EB (`CrossProductIdentityResolver`); 73 proposals exist, zero confirmed, proposer not scheduled — functionally inert until a human reviews the queue. |
| Cross-product Person Profile (reads across all three products in one screen) | **Implemented, but not discoverable** | Real, working endpoint and screen in EB; genuinely fetches G2G/EB/K-12 sections; gated to the `admin` role only, with no inbound link from anywhere else in the app. |
| A shared, cross-product Knowledge Graph (one graph, one query contract, all three products) | **Not implemented** | Explicitly denied by K-12's own capability registry ("three real, separate stores, not one"); EB's own registry calls the write contract for this "still to come"; no code in any of the three repos implements a shared write/query contract. |
| A shared, cross-product GraphRAG or recommendation engine | **Not implemented as shared** | Each product has its own real, independent GraphRAG and recommendation implementation (K-12, G2G, EB each built their own `GraphRagRetriever`-equivalent class separately — explicitly documented as a parity build, not shared code); no evidence of one engine serving all three. |
| ~82,000 unexplained nodes / 30.4M unexplained relationships on the shared EB/G2G Neo4j instance | **Not implemented / origin unknown** | Confirmed by two independent lines of inquiry (this session's own query, and the G2G backend audit's independent query) that neither EB's nor G2G's current codebase can account for this data — see the sync-audit companion document §0 for full detail. Flagged as a genuine open question, not resolved by this audit. |

---

## 7. Module/submodule inventory

A full, row-by-row module/submodule matrix (the table structure specified in the audit brief: Product · Module · Submodule · Centralized KG · Decentralized KG · Context Graph · RAG · GraphRAG · Graph Reasoning · Recommendation · Predictive · Agentic · Frontend Display · Backend/API · Data Source · Status) is provided as a separate spreadsheet: **`MASTER_KG_CG_MODULE_MATRIX.xlsx`**, in this same folder, so it can be filtered, sorted, and presented on its own. The narrative sections above (§3–§5) give the evidence and file-level citations behind every row in that matrix; the matrix itself is the complete, scannable inventory requested in the audit brief.

---

## 8. SQL-to-Neo4j synchronization — summary (full detail in the companion document)

See **`MASTER_KG_CG_SYNC_AUDIT.md`** for the complete architecture-by-architecture breakdown, live data tables, scheduler verification, and the full issue list. Headline: all three products have real, working sync *code*; all three currently have their automatic sync *consumer* either disabled, only just re-enabled, or never deliberately switched on, independently, within the same week this audit was performed.

---

## 9. Implementation status and completion matrix

| Feature | K-12 | G2G | Enterprise Brain | Evidence (see section) | Remaining work |
|---|---|---|---|---|---|
| Centralized KG (product-local) | YES | YES | PARTIAL (built, answers from MySQL not Neo4j) | §3.1 / §4.1 / §5.2 | EB: flip to Neo4j as default once confidence is established; G2G: resolve dual-pipeline conflict |
| Decentralized KG | YES (most extensive) | YES | YES | §3.2 / §4.1 / §5.2 | G2G: fix `:G2gNode` tagging gap on legacy-pipeline data (skills) |
| Centralized KG spanning all 3 products | NO | NO | NO (write contract "still to come") | §6 | Design and build the shared write/query contract — not started |
| Context Graph | YES (strongest) | YES | YES | §3.3 / §4.2 / §5.3 | EB: improve discoverability of cross-product profile; resolve K-12 identity queue |
| Traditional/vector RAG | NOT FOUND (no vector DB in any product) | NOT FOUND (dead schema column only) | NOT FOUND (JSON-column cosine similarity, explicit v1 decision) | §3.4 / §4.3 / §5.4 | A genuine architectural choice across all three, not a gap per se — flag to management as "retrieval here means graph+SQL, not vector search," so expectations are set correctly |
| GraphRAG | YES (2 pipelines) | YES (1 pipeline, broadly reused) | YES (1 pipeline + cross-product version) | §3.4 / §4.3 / §5.4 | Each is product-local; no shared GraphRAG exists |
| Cross-Module Intelligence | YES (SQL-based detector framework) | YES (SQL-based detector framework) | YES (pattern detection + risk analysis) | §3.5 / §4.4 / §5.5 | Mostly SQL-based across all three; "graph-powered" framing should be used carefully |
| Graph Reasoning | YES (narrow, real) | YES (narrow, real) | YES (most rigorous of the three) | §3.5 / §4.4 / §5.5 | Expand graph-grounded coverage beyond the current handful of endpoints per product |
| Predictive Intelligence | PARTIAL (deliberately deferred graph-aware upgrade) | NOT independently assessed in depth | NOT FOUND (no forecasting model) | §3.5 / §5.5 | Build an actual forward-looking model if this capability is wanted; today it is backward-looking trend/risk scoring everywhere it exists |
| Recommendation Intelligence | YES (7+ real screens, despite the product's own roadmap doc saying "not built" — see note) | YES (real approval workflow with evidence chain) | YES (most governed implementation, with guardrails) | §3.5 / §4.4 / §5.5 | Each product-local; no shared recommendation engine exists |
| Agentic Intelligence | YES (governed, scheduled, non-LLM rule agents + a few LLM-backed ones) | YES (generic multi-agent framework + organization agent) | PARTIAL (real but explicitly non-autonomous tool-call wrapper; frontend self-discloses this) | §3.5 / §4.4 / §5.5 | If "autonomous, LLM-driven agency" is the goal, none of the three products have built this yet — all are governed, bounded, human-approved automation |
| SQL→Neo4j sync (code) | YES (most mature: trigger-based, 488 tables, self-healing alerting) | YES (trigger-based, 48 tables, 144 triggers) | YES (outbox-based, double-gated by design) | Sync audit doc | Consolidate G2G's dual pipelines; commit pending fixes |
| SQL→Neo4j sync (currently running automatically) | **NO** (scheduler disabled) | **PARTIAL** (re-enabled this week) | **NO** (no scheduled task exists at all on this machine) | Sync audit doc §2.3/§3.3, §1.4 | Enable/confirm the scheduler on all three; this is the single highest-leverage fix available |
| Frontend KG visualization | YES, extensive | YES | YES | §3.6 / §4.5 / §5.7 | Minor: a few screens' backend wiring not fully traced (flagged per-product above) |
| Cross-product integration | PARTIAL (identity bridge exists, not yet executed) | PARTIAL (EB cross-ref built, never run) | PARTIAL (person profile real, undiscoverable) | §6 | The single largest remaining body of work across all three products |
| Tenant/organization isolation | YES, with one now-fixed-but-uncommitted gap (K-01) | YES, with one now-fixed-but-uncommitted gap (G-01/G-10/G-11) and one historically-patched gap | YES, consistently enforced by every query read in this audit | §3.2, §4.1, §5 throughout | Commit and ship the two pending fixes |

---

## 10. Issues, gaps, and risks (prioritized)

| Priority | Product | Module | Issue | Root cause | Impact | Evidence | Recommended action |
|---|---|---|---|---|---|---|---|
| **Critical** | K-12 | Sync pipeline | `neo4j:drain` consumer has not run since 2026-12-05; 21,736 node rows + 161,263 relationship rows backlogged | Windows Scheduled Task `LaravelScheduler_next_lms_erp` disabled | The live Knowledge Graph is falling further behind the real database every day | This audit's own live check + pre-existing audit's finding K-10, confirmed independently 4 days apart | `Enable-ScheduledTask -TaskName "LaravelScheduler_next_lms_erp"`, then monitor the backlog shrinking over the following hours |
| **Critical** | K-12 | Sync pipeline | 31,405 relationship rows in `failed` status | Not root-caused in this pass | Real facts permanently missing from the graph unless retried | Live query, this session | Pull `last_error` text for a sample and triage |
| **Critical** | G2G | Sync pipeline | G2G's own equivalent consumer had an independently-confirmed outage (finding G-13) in the same week, only recently remediated | Scheduler not confirmed running in production per 3 of G2G's own ops docs | Same class of risk as the K-12 finding above, on a second product, independently | Pre-existing gap register, corroborated by this session's own scheduler check | Confirm the fix has held; add a monitoring alert so this can't silently recur a third time |
| High | G2G | Knowledge Graph / Capability Intelligence | Canonical Explorer shows zero skill-requirement data for any job role, though the data exists under a legacy, untagged pipeline (87,804 rows) | Two parallel, uncoordinated Neo4j write pipelines | A core module's flagship "what skills does this role need" feature is silently empty | Pre-existing audit finding G-14, independently corroborated by the G2G backend audit's live query | Run the already-built, already-proven canonical backfill tool for this table, with active monitoring (see next item) |
| High | K-12, G2G | Decentralized KG security | Teacher/class-scope enforcement gap on graph-traversal paths (K-01 / G-01/G-10/G-11) | SQL-side scoping was enforced; Cypher-side traversal paths were not | Real, structural tenant/scope exposure (not confirmed exploited) | Pre-existing audit, independently re-verified this week including a fresh regression-test run | Commit and ship the already-written, already-tested fixes sitting in both working trees |
| High | EB, G2G | Shared infrastructure | ~82,000 nodes / 30.4 million relationships on the shared Neo4j instance that neither current codebase's own schema can account for | Unknown — possibly legacy shared-infrastructure use, possibly an unidentified writer | Data-governance and data-hygiene exposure on shared infrastructure; also inflates relationship counts used for operational alerting thresholds | This session's own live query, independently corroborated by the G2G backend audit's own live query | Investigate with whoever has operated this Neo4j instance longest; this cannot be resolved from either application's own codebase |
| High | G2G | Sync architecture | Two parallel, uncoordinated SQL→Neo4j write pipelines exist for overlapping data | Historical: an older event-store pipeline was never retired when the newer trigger/outbox pipeline was built | Latent risk of silent data collision; already caused one historical tenant-isolation bug (patched) | G2G backend audit, full file reads of both pipelines | Make a deliberate consolidation/retirement decision; do not leave two uncoordinated writers pointed at the same graph indefinitely |
| High | EB | Cross-product identity | 73 cross-product identity match proposals exist, 0 confirmed, proposer not scheduled | Manual review step with no owner/cadence assigned | The K-12 leg of every cross-product person lookup reports "not found" | EB backend audit, full file read of `CrossProductIdentityResolver` and `PersonProfileController` | Assign an owner and a review cadence for the proposal queue |
| Medium | G2G | Backfill operations | 4 of 48 historical backfill batches never progressed (stuck at 0, silently, since 2026-12-04); a 5th was marked complete at ~22% of its stated total | A batch process appears to have died without error between the 4th and 7th table in sequence | 87,804+ rows of real data not yet reflected in the graph | Pre-existing audit's independently re-verified deliverable 9 | Re-run the four stuck tables with active progress monitoring (the pre-existing audit explicitly recommends this, given the demonstrated silent-failure risk) |
| Medium | EB | Discoverability | Cross-product Person Profile screen is real and working but admin-only, with no inbound link from any other screen, and requires typing a raw numeric ID | Deliberate scoping decision, not yet revisited | A flagship cross-product feature is functionally invisible to almost all users who could benefit from it | EB frontend audit, confirmed via role-access config and a repo-wide grep for inbound references | Add a search/autocomplete entry point and broaden role visibility once the identity queue (above) has real confirmed data to show |
| Medium | K-12 | Data quality | Stale duplicate `(Question)-[:ASSESSES]->(Concept)` edges grew 17x (283 → 4,823) in roughly 10 weeks | Plausibly linked to the same consumer outage as the Critical finding above | Degrades the accuracy of any feature reading this relationship (e.g., assessment-to-concept mapping) | Pre-existing audit, finding K-15 | Re-run the stale-edge cleanup once the consumer outage is resolved, and recheck whether the growth stops |
| Medium | G2G | RAG | "Knowledge & RAG" as a standalone capability has no ingestion pipeline and no retrieval contract | Not yet built — explicitly stated by the product's own capability registry | A capability advertised in the AI console's menu does nothing when opened (falls through to a generic description page) | G2G frontend audit, direct quote from `packages/ai-intelligence-core/src/registry.ts` | Either build it, or remove it from the capability menu until it's ready, to avoid an "it's there but does nothing" experience |
| Low | All three | Vocabulary hygiene | A small number of nodes on the shared instance carry an un-prefixed duplicate of an otherwise-always-tagged label (e.g., `Competency`, `Framework`, `KasbaItem`, `Course` each appear once untagged) | At least one write path doesn't apply the expected tag consistently | Low volume, low risk, but a real data-hygiene signal | This session's own live query | A data-hygiene pass once higher-priority items above are resolved |
| Low | EB | Code hygiene | `RagService`/`RerankService` classes are fully written but have zero non-test callers | Superseded by `GraphRagContextBuilder` without being removed | No functional impact (not called) but a maintenance/clarity cost | EB backend audit, confirmed by grep | Remove or clearly deprecate, to avoid a future maintainer assuming it's the live path |

---

## 11. Final acceptance criteria — self-check against the original audit brief

1. ✅ All three products inspected independently (6 dedicated code audits + this session's own direct reads and live queries).
2. ✅ Centralized and decentralized KG identified per product (§3.1–§5.2).
3. ✅ Context Graph implementation and usage identified per product (§3.3–§5.3).
4. ✅ RAG and GraphRAG implementation and usage identified per product, with an explicit vector-DB-absence finding stated plainly for all three (§3.4–§5.4).
5. ✅ Module-wise/submodule-wise inventory prepared — see the companion spreadsheet (§7).
6. ✅ Frontend display locations documented per product, including honest "not connected"/"undiscoverable" findings (§3.6, §4.5, §5.7).
7. ✅ Backend services and APIs mapped, with file paths and line numbers throughout §3–§5.
8. ✅ SQL-to-Neo4j synchronization verified live for all three products — see the companion sync-audit document.
9. ✅ Actual Neo4j data coverage assessed via direct, live, read-only Cypher queries against all four real Neo4j targets (ports 7687, 7688, 7689, plus EB's shared use of 7687).
10. ✅ Frontend graph display verified against actual API/Neo4j data by three independent frontend audits, each explicitly checking for mock-data patterns and finding none of significance.
11. ✅ Missing modules, broken connections, and incomplete features identified — see §10.
12. ✅ Cross-product integration assessed — see §6, including one explicitly unresolved open question (the unexplained shared-instance data).
13. ✅ Senior management report prepared — see the companion document, including a Gujarati section as requested.
14. ✅ All five documents saved to `docs/master-kg-audit/`.
