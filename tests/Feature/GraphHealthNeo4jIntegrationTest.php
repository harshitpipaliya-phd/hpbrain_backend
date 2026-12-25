<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\Health\GraphHealthDashboardService;
use App\Domain\Graph\Health\GraphHealthMonitor;
use App\Domain\Graph\Health\GraphQualityScorer;
use App\Domain\Graph\Health\GraphRecommendationEngine;
use App\Domain\Graph\Health\Neo4jGraphHealthReader;
use App\Http\Controllers\Api\GraphHealthController;
use App\Domain\Graph\Health\GraphChangeGovernanceService;
use Illuminate\Http\Request;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Types\CypherMap;
use Laudis\Neo4j\Databags\SummarizedResult;
use Tests\TestCase;

final class GraphHealthNeo4jIntegrationTest extends TestCase
{
    public function test_unavailable_neo4j_returns_unavailable_status_and_null_score(): void
    {
        $reader = new Neo4jGraphHealthReader(null);
        $dashboard = new GraphHealthDashboardService(
            new GraphHealthMonitor(),
            new GraphQualityScorer(),
            new GraphRecommendationEngine(),
            $reader,
        );

        $result = $dashboard->buildDashboardForTenant('tenant-1');

        self::assertFalse($result['neo4j_available']);
        self::assertSame('unavailable', $result['scan_status']);
        self::assertNull($result['overall']['quality']['overall_score']);
        self::assertSame('N/A', $result['overall']['quality']['grade']);
    }

    public function test_mocked_neo4j_returns_tenant_and_product_scoped_dashboard(): void
    {
        $summary = null;
        $nodeRecords = new SummarizedResult($summary, [
            new CypherMap([
                'id' => 'org-1',
                'label' => 'Organization',
                'name' => 'Acme Corp',
                'product' => 'EB',
                'confidence' => 0.95,
                'updated_at' => '2026-12-15T00:00:00+00:00',
                'verified_at' => null,
                'evidence' => ['doc-1'],
                'source_document_id' => 'doc-1',
            ]),
            new CypherMap([
                'id' => 'dept-1',
                'label' => 'Department',
                'name' => 'Engineering',
                'product' => 'EB',
                'confidence' => 0.90,
                'updated_at' => '2026-12-15T00:00:00+00:00',
                'verified_at' => null,
                'evidence' => ['doc-2'],
                'source_document_id' => 'doc-2',
            ]),
        ]);

        $edgeRecords = new SummarizedResult($summary, [
            new CypherMap([
                'source_id' => 'org-1',
                'target_id' => 'dept-1',
                'type' => 'has_department',
                'confidence' => 0.95,
                'valid_to' => null,
                'provenance' => ['source' => 'org_service'],
            ]),
        ]);

        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::exactly(2))
            ->method('run')
            ->willReturnOnConsecutiveCalls($nodeRecords, $edgeRecords);

        $reader = new Neo4jGraphHealthReader($client);
        $dashboard = new GraphHealthDashboardService(
            new GraphHealthMonitor(),
            new GraphQualityScorer(),
            new GraphRecommendationEngine(),
            $reader,
        );

        $result = $dashboard->buildDashboardForTenant('tenant-1', ['product' => 'EB']);

        self::assertTrue(
            $result['neo4j_available'],
            $result['error'] ?? ''
        );
        self::assertSame('complete', $result['scan_status']);
        self::assertSame('neo4j', $result['overall']['quality']['data_source']);
        self::assertArrayHasKey('EB', $result['products']);
        self::assertGreaterThanOrEqual(80.0, $result['overall']['quality']['overall_score']);
    }

    public function test_dashboard_controller_enforces_authentication_and_tenant_isolation(): void
    {
        $controller = new GraphHealthController(
            new GraphHealthDashboardService(
                new GraphHealthMonitor(),
                new GraphQualityScorer(),
                new GraphRecommendationEngine(),
                new Neo4jGraphHealthReader(null),
            ),
            new GraphChangeGovernanceService(),
        );

        // `auth.tenantId`/`auth.role` are the request attributes AuthenticateJwt
        // sets in production (see Controller::authTenantId) — this app has no
        // Eloquent user/guard, so setUserResolver() (which only affects
        // $request->user()) would never actually exercise the controller's
        // real auth check.

        // 1. Unauthenticated -> 401
        $unauthReq = Request::create('/api/graph/analytics/health/dashboard', 'GET', ['tenant_id' => 't1']);
        self::assertSame(401, $controller->dashboard($unauthReq)->getStatusCode());

        // 2. Cross-tenant -> 403
        $crossReq = Request::create('/api/graph/analytics/health/dashboard', 'GET', ['tenant_id' => 't2']);
        $crossReq->attributes->set('auth.tenantId', 't1');
        $crossReq->attributes->set('auth.role', 'member');
        self::assertSame(403, $controller->dashboard($crossReq)->getStatusCode());

        // 3. Same-tenant -> 200
        $okReq = Request::create('/api/graph/analytics/health/dashboard', 'GET', ['tenant_id' => 't1']);
        $okReq->attributes->set('auth.tenantId', 't1');
        $okReq->attributes->set('auth.role', 'member');
        self::assertSame(200, $controller->dashboard($okReq)->getStatusCode());

        // 4. Platform admin -> 200
        $adminReq = Request::create('/api/graph/analytics/health/dashboard', 'GET', ['tenant_id' => 't2']);
        $adminReq->attributes->set('auth.tenantId', 't1');
        $adminReq->attributes->set('auth.role', 'admin');
        self::assertSame(200, $controller->dashboard($adminReq)->getStatusCode());
    }

    /**
     * Confirmed gap, fixed this pass: approve/reject/apply/rollback took no
     * tenant parameter at all and never checked one anywhere — a caller
     * holding permission:decision.approve in ANY tenant could act on a
     * DIFFERENT tenant's proposal simply by knowing its id. No dedicated
     * regression test existed for this before now.
     */
    public function test_governance_actions_refuse_a_cross_tenant_proposal_like_not_found(): void
    {
        $controller = new GraphHealthController(
            new GraphHealthDashboardService(
                new GraphHealthMonitor(),
                new GraphQualityScorer(),
                new GraphRecommendationEngine(),
                new Neo4jGraphHealthReader(null),
            ),
            new GraphChangeGovernanceService(),
        );

        $proposeReq = Request::create('/api/graph/analytics/health/proposals', 'POST', [
            'recommendation' => [
                'id' => 'cross-tenant-prop-1',
                'category' => 'graph_correction',
                'action' => 'revalidate_or_refresh_knowledge',
                'target_ids' => ['n1'],
            ],
        ]);
        $proposeReq->attributes->set('auth.tenantId', 't1');
        $proposeRes = $controller->propose($proposeReq);
        self::assertSame(201, $proposeRes->getStatusCode());
        self::assertSame('t1', $proposeRes->getData(true)['tenant_id']);

        // A caller authenticated for a DIFFERENT tenant must be refused on
        // every lifecycle action, reported like "not found" (422, the same
        // convention RelationshipRecommendationController already uses for
        // this exact exception type), never "forbidden" — so a cross-tenant
        // caller cannot even confirm the proposal exists.
        foreach (['approve', 'reject', 'apply', 'rollback'] as $action) {
            $req = Request::create("/api/graph/analytics/health/proposals/cross-tenant-prop-1/{$action}", 'POST');
            $req->attributes->set('auth.tenantId', 't2');

            $res = $controller->{$action}($req, 'cross-tenant-prop-1');

            self::assertSame(422, $res->getStatusCode(), "{$action}() must refuse a cross-tenant proposal.");
            self::assertStringContainsString('not found', $res->getData(true)['message']);
        }

        // The SAME tenant that proposed it can still approve it — proves
        // the refusal above is tenant-scoped, not a blanket failure.
        $approveReq = Request::create('/api/graph/analytics/health/proposals/cross-tenant-prop-1/approve', 'POST');
        $approveReq->attributes->set('auth.tenantId', 't1');
        self::assertSame(200, $controller->approve($approveReq, 'cross-tenant-prop-1')->getStatusCode());
    }
}
