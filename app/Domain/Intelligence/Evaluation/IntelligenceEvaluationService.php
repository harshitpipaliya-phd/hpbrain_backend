<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Evaluation;

use App\Domain\Graph\Analytics\RelationshipRecommendationService;
use App\Domain\Graph\GraphVocabulary;
use App\Domain\GraphHealth\Evaluation\GraphHealthEvaluationService;
use App\Domain\Intelligence\Findings\FindingComposer;
use App\Repositories\EvidenceRepository;
use App\Support\Jwt;
use Firebase\JWT\JWT as FirebaseJwt;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use ReflectionClass;

/**
 * Runs `IntelligenceEvaluationDataset::cases()` against the REAL,
 * unmodified Graph Intelligence API — never a reimplementation of any
 * engine's logic. Two kinds of work, exactly mirroring the discipline
 * `App\Domain\Intelligence\Evaluation\IntelligenceEvaluationService` already
 * established in the sibling K-12 codebase (next_lms_erp), adapted to EB's
 * own, different engine shapes:
 *
 *  - `runContract()` dispatches REAL HTTP requests through the booted
 *    Laravel kernel (with real signed tokens — human JWTs via `App\Support\Jwt`,
 *    and a real cross-product service JWT for the one case that needs it)
 *    against fixture tenant ids chosen so they can never collide with real
 *    data, wrapped in `DB::beginTransaction()`/`rollBack()` so nothing
 *    persists — including the two governance "row belongs to a different
 *    tenant" cases, which genuinely write a real `graph_health_proposals`
 *    row and a real `relationship_recommendations` row respectively before
 *    being rolled back.
 *  - `collectLive()` reads real, already-existing data with NO fixtures and
 *    NO transaction.
 *
 * DELIBERATELY DOES NOT RE-RUN `graphrag:evaluate`/`graph-health:evaluate`
 * (partially)/`graph:enrich-evaluate` inline:
 *  - `graphrag:evaluate` (`GraphRagEvaluationService::run()`) seeds real
 *    fixture rows into the live DB and rebinds the `AiProvider` singleton to
 *    a fake — side effects this command's own, different transaction-rollback
 *    discipline should not have to coordinate with. Engine 2's quality
 *    signal already exists as its own dedicated, CI-gated command and
 *    `docs/shared-graph-rag/EVALUATION_BASELINE.md`; this command defers to
 *    it rather than duplicating or destabilizing it (same reasoning the
 *    K-12 sibling class already documents for the same class, for a
 *    different reason: no safety net for the refactor).
 *  - `graph:enrich-evaluate` has no injectable service to call (~670 lines
 *    live inside the Command class itself) — reusing it would mean either
 *    duplicating that much fixture-batch logic or shelling out to a
 *    separate artisan process mid-evaluation. Engine 4's LIVE signal here
 *    (`enrichment.live_validation_rejection_rate`) instead reads the real,
 *    already-existing `hpbrain_kg_enrichment_ingestion_log` rows — genuinely
 *    live, complementary to, not a replacement for, the fixture-batch suite.
 *  - `graph-health:evaluate` (`GraphHealthEvaluationService::run()`) IS
 *    reused directly (`healthGovernanceLifecyclePassRate()` below) — it is
 *    deterministic, touches no real DB table or live Neo4j connection by its
 *    own docblock's design, so calling it from inside this command's own
 *    process is safe and is exactly "reuse signals from it rather than
 *    duplicating," per Engine 6 being the most mature of the three.
 */
final class IntelligenceEvaluationService
{
    /**
     * @param  array<int, array<string, mixed>>  $cases
     * @return array{dataset_version: string, cases: array<int, array<string, mixed>>, aggregate: array<string, mixed>}
     */
    public function runContract(array $cases, string $primaryTenantId, string $secondaryTenantId): array
    {
        $results = array_map(fn (array $case) => $this->runCase($case, $primaryTenantId, $secondaryTenantId), $cases);

        $results[] = $this->runHealthProposalCrossTenantCase($primaryTenantId, $secondaryTenantId);
        $results[] = $this->runRelationshipRecommendationCrossTenantCase($primaryTenantId, $secondaryTenantId);

        $n = count($results);
        $passed = count(array_filter($results, static fn (array $r): bool => $r['passed']));

        return [
            'dataset_version' => IntelligenceEvaluationDataset::DATASET_VERSION,
            'cases' => $results,
            'aggregate' => ['total_cases' => $n, 'pass_rate' => $n > 0 ? round($passed / $n, 4) : null],
        ];
    }

    /**
     * The TOKEN is always minted for the caller's own, real tenant
     * (`$primaryTenantId`); the URL's `{tenantId}` segment is the one that
     * varies to `$secondaryTenantId` for an 'other'-scope case — this is
     * what actually exercises `EnsureTenantScope`'s mismatch check. Minting
     * the token for whichever tenant the URL happens to address (an earlier
     * draft's bug, found by running this and seeing 'allowed' where
     * 'refused_403_tenant_mismatch' was expected) produces a token/URL pair
     * that always matches, so the check never fires.
     *
     * @param  array<string, mixed>  $case
     */
    private function runCase(array $case, string $primaryTenantId, string $secondaryTenantId): array
    {
        $urlTenantId = $case['scopeTenant'] === 'other' ? $secondaryTenantId : $primaryTenantId;
        $uri = '/api/v1/'.sprintf($case['path'], $urlTenantId);

        $token = $case['callerRole'] === 'service'
            ? $this->serviceToken($primaryTenantId)
            : $this->humanToken($case['callerRole'], $primaryTenantId);

        $response = $this->dispatch($case['method'], $uri, $case['body'], $token);
        $actual = $this->classify($response);

        return [
            'id' => $case['id'],
            'expected' => $case['expected'],
            'actual' => $actual,
            'passed' => $actual === $case['expected'],
            'note' => $case['note'] ?? null,
        ];
    }

    // ------------------------------------------------------------ dispatch

    private function dispatch(string $method, string $uri, array $body, string $token): array
    {
        $this->ensureRouteControllerIsNeverCachedAcrossDispatches();

        $verb = strtoupper($method);
        $request = $verb === 'GET'
            ? Request::create($uri, $verb, $body, [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token])
            : Request::create($uri, $verb, [], [], [], [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'CONTENT_TYPE' => 'application/json',
            ], (string) json_encode($body));

        $kernel = app(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return [
            'status' => $response->getStatusCode(),
            'json' => (array) (json_decode((string) $response->getContent(), true) ?? []),
        ];
    }

    /** @param  array{status:int, json:array<string,mixed>}  $response */
    private function classify(array $response): string
    {
        $status = $response['status'];
        $json = $response['json'];
        $error = $json['error'] ?? null;

        return match (true) {
            $status === 200 => 'allowed',
            $status === 401 && $error === 'missing_token' => 'refused_401_missing_token',
            $status === 401 => 'refused_401',
            $status === 403 && $error === 'tenant_mismatch' => 'refused_403_tenant_mismatch',
            $status === 403 && $error === 'forbidden' => 'refused_403_forbidden',
            $status === 403 => 'refused_403',
            $status === 422 => 'refused_422',
            default => 'http_'.$status,
        };
    }

    private static bool $routeControllerResetRegistered = false;

    /**
     * A Laravel Route memoizes its resolved controller instance on the route
     * object for the life of the process, which is wrong for a harness that
     * dispatches several logical "requests" through one booted kernel within
     * a single artisan command (same fix `GraphRagEvaluationService` and
     * K-12's own `IntelligenceEvaluationService` both already document).
     */
    private function ensureRouteControllerIsNeverCachedAcrossDispatches(): void
    {
        if (self::$routeControllerResetRegistered) {
            return;
        }

        Event::listen(RouteMatched::class, static function (RouteMatched $event): void {
            (function (): void {
                $this->controller = null;
            })->call($event->route);
        });

        self::$routeControllerResetRegistered = true;
    }

    private function humanToken(string $role, string $tenantId): string
    {
        return Jwt::issueAccess(['id' => 'eval-user-'.Str::random(8), 'tenantId' => $tenantId, 'role' => $role]);
    }

    /**
     * A real cross-product service JWT, signed the same way K-12/G2G's own
     * backend mints one for EB (AuthenticateCrossProductCaller::tryServiceToken()) —
     * not a human token with role=service, which would never exhaust this
     * middleware's actual decode path.
     */
    private function serviceToken(string $tenantId): string
    {
        $secrets = (array) config('cross_product.service_jwt_secrets', []);
        $secret = $secrets[0] ?? '';

        return FirebaseJwt::encode([
            'iss' => 'K-12',
            'is_service' => true,
            'tenant_id' => $tenantId,
            'iat' => time(),
            'exp' => time() + 300,
        ], $secret, 'HS256');
    }

    // ------------------------------------------------------------ governance row-level cases

    /**
     * Writes a REAL `graph_health_proposals` row (via the real, DI-resolved
     * `GraphChangeGovernanceService`, through `GraphHealthController`'s real
     * HTTP route — never a direct service bypass) under the primary fixture
     * tenant, then attempts to approve it as the secondary fixture tenant.
     * `GraphHealthController::approve()` maps BOTH a cross-tenant refusal and
     * an invalid-state-transition refusal to the SAME HTTP 422, distinguished
     * only by message text (`requireProposal()`'s own docblock) — this case
     * exists to catch a regression in that specific "not found" message, the
     * fail-closed behaviour the class's own docblock calls out as a
     * previously-confirmed gap.
     *
     * MUST run inside the caller's rolled-back transaction — this is a real
     * write to a real table.
     */
    private function runHealthProposalCrossTenantCase(string $primaryTenantId, string $secondaryTenantId): array
    {
        $proposalId = 'eval-fixture-health-'.Str::random(10);

        // Nested inside `Route::prefix('graph/analytics')` (routes/api.php),
        // so the real path is `graph/analytics/health/proposals`, not a bare
        // `health/proposals` — found by actually dispatching this and getting
        // a 404, not by re-reading the route file more carefully up front.
        $proposeResponse = $this->dispatch('post', '/api/v1/graph/analytics/health/proposals', [
            'recommendation' => [
                'id' => $proposalId,
                'category' => 'graph_correction',
                'action' => 'revalidate_or_refresh_knowledge',
                'target_ids' => ['eval-fixture'],
            ],
        ], $this->humanToken('manager', $primaryTenantId));

        if ($proposeResponse['status'] !== 201) {
            return ['id' => 'G01-health-proposal-cross-tenant', 'expected' => 'refused_422', 'actual' => 'setup_failed_http_'.$proposeResponse['status'], 'passed' => false, 'note' => 'propose() itself did not succeed; see actual for its status.'];
        }

        $approveResponse = $this->dispatch('post', "/api/v1/graph/analytics/health/proposals/{$proposalId}/approve", [], $this->humanToken('manager', $secondaryTenantId));
        $message = (string) ($approveResponse['json']['message'] ?? '');
        $actual = $approveResponse['status'] === 422 && str_contains($message, 'not found') ? 'refused_422' : ('http_'.$approveResponse['status']);

        return ['id' => 'G01-health-proposal-cross-tenant', 'expected' => 'refused_422', 'actual' => $actual, 'passed' => $actual === 'refused_422', 'note' => null];
    }

    /**
     * Seeds a real `relationship_recommendations` row directly (no HTTP
     * endpoint creates one — confirmed: only `RelationshipIngestService`'s
     * internal write path does, and it has never completed one in this
     * environment's live data) under the primary fixture tenant, then
     * attempts to approve it over real HTTP as the secondary fixture tenant.
     * `RelationshipRecommendationController::approve()` maps this to 403
     * (`RelationshipRecommendationGovernanceService::requireRow()`'s "not
     * found for this tenant" `RuntimeException`) — a DIFFERENT status code
     * than the health-proposal case above for the conceptually identical
     * "this row belongs to another tenant" refusal. Recorded as a real,
     * confirmed cross-engine API-shape inconsistency, not smoothed over.
     */
    private function runRelationshipRecommendationCrossTenantCase(string $primaryTenantId, string $secondaryTenantId): array
    {
        $id = (string) Str::uuid();
        $now = gmdate('Y-m-d H:i:s');

        DB::table('relationship_recommendations')->insert([
            'id' => $id,
            'tenant_id' => $primaryTenantId,
            'source_label' => 'EvalFixtureSource',
            'source_id' => 'eval-fixture-src',
            'target_label' => 'EvalFixtureTarget',
            'target_id' => 'eval-fixture-tgt',
            'relationship_type' => 'requires',
            'status' => RelationshipRecommendationService::STATUS_PENDING_APPROVAL,
            'confidence' => 0.9,
            'evidence_valid' => false,
            'evidence_ids' => json_encode([]),
            'contradictions' => json_encode([]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $response = $this->dispatch('post', "/api/v1/graph/{$secondaryTenantId}/relationship-recommendations/{$id}/approve", [], $this->humanToken('manager', $secondaryTenantId));
        $message = (string) ($response['json']['message'] ?? '');
        $actual = $response['status'] === 403 && str_contains($message, 'not found') ? 'refused_403' : ('http_'.$response['status']);

        return ['id' => 'G02-relationship-recommendation-cross-tenant', 'expected' => 'refused_403', 'actual' => $actual, 'passed' => $actual === 'refused_403', 'note' => null];
    }

    // ------------------------------------------------------------ retrieval precision (contract suite)

    /**
     * `contract.evidence_retrieval_precision` — seeds two real `hpbrain_evidence`
     * rows for a brand-new, fixture `signal_id` nothing else can collide with
     * (a real UUID, matching `evidence()`'s own `size:36` validation rule),
     * plus one row for a DIFFERENT fixture `signal_id` in the same tenant
     * (present so a query that drops the `signal_id` filter is caught, not
     * hidden by there being nothing else to leak from), then dispatches the
     * real `graph-intelligence/{tenantId}/evidence` REST endpoint — the same
     * dispatch path `runContract()` uses — and scores the returned set
     * against the known-correct one.
     *
     * `hpbrain_evidence.tenant_id`/`signal_id` are both VARCHAR(36), not an
     * `unsignedBigInteger` — so unlike the K-12 sibling method's own
     * documented history, there is no silent numeric-coercion trap here.
     * There IS a different real trap this method's first draft hit (found
     * by actually running it, not by reading the migration file alone): the
     * migration's own comment claims its DDL was "ported verbatim" with no
     * enforced foreign key, but the LIVE schema in this environment has a
     * real `hpbrain_evidence_ibfk_1` FOREIGN KEY on `signal_id` ->
     * `hpbrain_signals.id` — inserting a fixture evidence row for a
     * `signal_id` that does not exist in `hpbrain_signals` fails with a 1452
     * integrity-constraint error. Two minimal fixture `hpbrain_signals` rows
     * are seeded first for exactly this reason; always verify a live schema
     * empirically before trusting what a migration file's comment claims
     * about constraints.
     *
     * MUST run inside the caller's rolled-back transaction.
     */
    public function evidenceRetrievalPrecision(string $tenantId): float
    {
        $signalId = (string) Str::uuid();
        $otherSignalId = (string) Str::uuid();
        $repo = app(EvidenceRepository::class);

        $now = gmdate('Y-m-d H:i:s');
        foreach ([$signalId, $otherSignalId] as $fixtureSignalId) {
            DB::table('hpbrain_signals')->insert([
                'id' => $fixtureSignalId, 'tenant_id' => $tenantId,
                'source' => 'graph:quality-evaluate fixture', 'created_by' => 'system:graph-quality-evaluate',
                'created_date' => $now, 'updated_date' => $now,
            ]);
        }

        $expectedIds = array_values(array_filter([
            $repo->insert([
                'tenant_id' => $tenantId, 'signal_id' => $signalId,
                'source' => 'graph:quality-evaluate fixture A', 'evidence_type' => 'observation',
                'hash' => sha1('eval-fixture-a-'.$signalId), 'created_by' => 'system:graph-quality-evaluate',
            ])['id'] ?? null,
            $repo->insert([
                'tenant_id' => $tenantId, 'signal_id' => $signalId,
                'source' => 'graph:quality-evaluate fixture B', 'evidence_type' => 'observation',
                'hash' => sha1('eval-fixture-b-'.$signalId), 'created_by' => 'system:graph-quality-evaluate',
            ])['id'] ?? null,
        ]));

        // Noise: a different signal, same tenant — never expected back from a
        // request scoped to $signalId.
        $repo->insert([
            'tenant_id' => $tenantId, 'signal_id' => $otherSignalId,
            'source' => 'graph:quality-evaluate fixture noise', 'evidence_type' => 'observation',
            'hash' => sha1('eval-fixture-noise-'.$otherSignalId), 'created_by' => 'system:graph-quality-evaluate',
        ]);

        $response = $this->dispatch('post', "/api/v1/graph-intelligence/{$tenantId}/evidence", [
            'signal_id' => $signalId, 'limit' => 50,
        ], $this->humanToken('viewer', $tenantId));

        $items = (array) ($response['json']['data']['items'] ?? []);
        $returnedIds = array_map(static fn (array $item): string => (string) $item['id'], $items);

        if ($returnedIds === []) {
            // Expected evidence exists and was never returned — a real
            // failure, not an absence of data to measure.
            return 0.0;
        }

        $correct = count(array_intersect($returnedIds, $expectedIds));

        return round($correct / count($returnedIds), 4);
    }

    // ------------------------------------------------------------ live metrics (requirement 1)

    /**
     * Metrics measurable TODAY from real data, read-only, no fixtures, no
     * transaction. A metric this environment genuinely cannot measure yet
     * (confirmed — not guessed) is simply absent from the returned array;
     * `QualityBaseline::compare()` reports those as `not_measurable`, never
     * a fabricated 0 or 100%.
     *
     * @return array<string, float>
     */
    public function collectLive(string $tenantId): array
    {
        $metrics = [];

        $metrics = array_merge($metrics, $this->syncMetrics($tenantId));
        $metrics = array_merge($metrics, $this->enrichmentMetrics($tenantId));
        $metrics = array_merge($metrics, $this->relationshipMetrics());
        $metrics = array_merge($metrics, $this->reasoningMetrics($tenantId));

        $lifecycle = $this->healthGovernanceLifecyclePassRate();
        if ($lifecycle !== null) {
            $metrics['health.governance_lifecycle_pass_rate'] = $lifecycle;
        }

        return $metrics;
    }

    /** Engine 1 — GraphOutbox, real `hpbrain_kg_graph_outbox` rows for this tenant. */
    private function syncMetrics(string $tenantId): array
    {
        $total = DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', $tenantId)->count();

        if ($total === 0) {
            return [];
        }

        $failed = DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', $tenantId)->where('status', 'FAILED')->count();
        $missingEndpoint = DB::table('hpbrain_kg_graph_outbox')
            ->where('tenant_id', $tenantId)->where('status', 'PENDING')
            ->where('last_error', 'like', '%endpoint not found%')
            ->count();

        return [
            'sync.outbox_failed_rate' => round($failed / $total, 4),
            'sync.outbox_missing_endpoint_rate' => round($missingEndpoint / $total, 4),
        ];
    }

    /**
     * Engine 4 — LIVE (non-fixture) ingestion calls only, read from
     * `hpbrain_kg_enrichment_ingestion_log`. Deliberately NOT the fixture
     * batch `graph:enrich-evaluate` already covers (see this class's own
     * docblock).
     */
    private function enrichmentMetrics(string $tenantId): array
    {
        $rows = DB::table('hpbrain_kg_enrichment_ingestion_log')->where('tenant_id', $tenantId)->get(['result_summary']);

        if ($rows->isEmpty()) {
            return [];
        }

        $rejectedCalls = 0;
        foreach ($rows as $row) {
            $summary = json_decode((string) $row->result_summary, true) ?: [];
            if ((int) ($summary['rejected_count'] ?? 0) > 0) {
                $rejectedCalls++;
            }
        }

        return ['enrichment.live_validation_rejection_rate' => round($rejectedCalls / $rows->count(), 4)];
    }

    /**
     * Engine 5 — a static, deterministic fact about the declared vocabulary,
     * not live row data (relationship_recommendations/_events both have 0
     * rows in this environment today, confirmed by direct query — every
     * data-dependent metric for this engine is honestly `not_measurable`,
     * left out of QualityBaseline::METRICS with an unblock_action instead).
     */
    private function relationshipMetrics(): array
    {
        $pairs = (new ReflectionClass(RelationshipRecommendationService::class))->getConstant('CONTRADICTORY_PAIRS');

        if (! is_array($pairs) || $pairs === []) {
            return [];
        }

        $vocabulary = array_keys(GraphVocabulary::RELATIONSHIPS);
        $reachable = count(array_intersect(array_keys($pairs), $vocabulary));

        return ['relationship.contradiction_vocabulary_coverage' => round($reachable / count($pairs), 4)];
    }

    /**
     * Engine 7 — tabulates what `FindingComposer::compose()` ALREADY
     * self-reports (per-source {state, count}, plus a separate
     * `undetermined` list of drafts that failed `SufficiencyCheck`), and a
     * straight SQL fact independent of calling it at all
     * (`hpbrain_hypotheses.supporting_evidence_ids` attachment rate).
     */
    private function reasoningMetrics(string $tenantId): array
    {
        $metrics = [];

        $result = app(FindingComposer::class)->compose([], [], $tenantId);
        $sources = $result['sources'];

        if ($sources !== []) {
            $healthy = count(array_filter($sources, static fn (array $s): bool => $s['state'] === 'ok' && (int) ($s['count'] ?? 0) > 0));
            $metrics['reasoning.source_health_ratio'] = round($healthy / count($sources), 4);
        }

        $findingCount = count($result['findings']);
        $undeterminedCount = count($result['undetermined']);
        if ($findingCount + $undeterminedCount > 0) {
            $metrics['reasoning.undetermined_rate'] = round($undeterminedCount / ($findingCount + $undeterminedCount), 4);
        }

        if ($findingCount > 0) {
            $measured = count(array_filter(
                $result['findings'],
                static fn ($f): bool => in_array($f->confidenceBasis['kind'] ?? null, ['measured', 'rule_based'], true)
            ));
            $metrics['reasoning.confidence_measured_rate'] = round($measured / $findingCount, 4);
        }

        $hypotheses = DB::table('hpbrain_hypotheses')->where('tenant_id', $tenantId)->get(['supporting_evidence_ids']);
        if ($hypotheses->isNotEmpty()) {
            $withEvidence = 0;
            foreach ($hypotheses as $row) {
                $ids = $row->supporting_evidence_ids ? (json_decode((string) $row->supporting_evidence_ids, true) ?: []) : [];
                if (count($ids) > 0) {
                    $withEvidence++;
                }
            }
            $metrics['reasoning.hypothesis_evidence_attachment_rate'] = round($withEvidence / $hypotheses->count(), 4);
        }

        return $metrics;
    }

    /**
     * Engine 6 — REUSES `GraphHealthEvaluationService::run()` directly (see
     * this class's own docblock for why this one, unlike the GraphRAG/
     * Enrichment harnesses, is safe to call inline: deterministic, no real
     * DB/Neo4j writes by its own design).
     */
    private function healthGovernanceLifecyclePassRate(): ?float
    {
        $result = app(GraphHealthEvaluationService::class)->run();

        return $result->totalCases() > 0 ? round($result->overallPassRate() / 100, 4) : null;
    }
}
