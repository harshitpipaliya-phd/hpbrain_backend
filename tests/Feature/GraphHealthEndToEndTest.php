<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\Health\GraphChangeGovernanceService;
use App\Domain\Graph\Health\GraphGovernanceRepositoryInterface;
use App\Domain\Graph\Health\GraphHealthDashboardService;
use App\Domain\Graph\Health\GraphHealthMonitor;
use App\Domain\Graph\Health\GraphQualityScorer;
use App\Domain\Graph\Health\GraphRecommendationEngine;
use App\Domain\Graph\Health\Neo4jGraphHealthReader;
use App\Http\Controllers\Api\GraphHealthController;
use Illuminate\Http\Request;
use Tests\TestCase;

final class GraphHealthEndToEndTest extends TestCase
{
    public function test_full_governance_lifecycle_propose_approve_apply_rollback(): void
    {
        $governance = new GraphChangeGovernanceService();
        $controller = new GraphHealthController(
            new GraphHealthDashboardService(
                new GraphHealthMonitor(),
                new GraphQualityScorer(),
                new GraphRecommendationEngine(),
                new Neo4jGraphHealthReader(null),
            ),
            $governance,
        );

        // 1. Propose
        $proposeReq = Request::create('/api/graph/analytics/health/proposals', 'POST', [
            'recommendation' => [
                'id' => 'e2e-prop-1',
                'tenant_id' => 't1',
                'product' => 'EB',
                'category' => 'graph_correction',
                'action' => 'merge_duplicate_entities',
                'target_ids' => ['n1', 'n2'],
                'proposed_patch' => ['primary_id' => 'n1', 'merge_ids' => ['n2']],
            ],
            'proposed_by' => 'ai-engine',
        ]);
        // The real route group resolves this from the JWT via EnsureTenantScope
        // (bootstrap/app.php:59) before the controller ever runs; set directly
        // here since this test calls the controller without that middleware.
        $proposeReq->attributes->set('auth.tenantId', 't1');
        $proposeRes = $controller->propose($proposeReq);
        self::assertSame(201, $proposeRes->getStatusCode());

        // 2. Approve
        $approveReq = Request::create('/api/graph/analytics/health/proposals/e2e-prop-1/approve', 'POST', [
            'reviewer' => 'admin',
            'comment' => 'Approved for E2E',
        ]);
        $approveReq->attributes->set('auth.tenantId', 't1');
        $approveRes = $controller->approve($approveReq, 'e2e-prop-1');
        self::assertSame(200, $approveRes->getStatusCode());

        // 3. Apply
        $applyReq = Request::create('/api/graph/analytics/health/proposals/e2e-prop-1/apply', 'POST', [
            'applied_by' => 'admin',
            'before_state' => ['n2' => 'active'],
            'after_state' => ['n2' => 'merged'],
        ]);
        $applyReq->attributes->set('auth.tenantId', 't1');
        $applyRes = $controller->apply($applyReq, 'e2e-prop-1');
        self::assertSame(200, $applyRes->getStatusCode());

        // 4. Rollback
        $rollbackReq = Request::create('/api/graph/analytics/health/proposals/e2e-prop-1/rollback', 'POST', [
            'actor' => 'admin',
            'reason' => 'E2E rollback verification',
        ]);
        $rollbackReq->attributes->set('auth.tenantId', 't1');
        $rollbackRes = $controller->rollback($rollbackReq, 'e2e-prop-1');
        self::assertSame(200, $rollbackRes->getStatusCode());
        self::assertSame('rolled_back', $rollbackRes->getData(true)['proposal']['status']);
    }

    public function test_governance_service_persists_through_repository_interface(): void
    {
        $repo = $this->createMock(GraphGovernanceRepositoryInterface::class);
        $repo->expects(self::once())->method('saveProposal');
        $repo->expects(self::once())->method('appendAudit');

        $governance = new GraphChangeGovernanceService($repo);
        $proposal = $governance->propose([
            'id' => 'repo-prop-1',
            'tenant_id' => 't1',
            'product' => 'K-12',
            'action' => 'revalidate_or_refresh_knowledge',
            'target_ids' => ['s1'],
        ], 'system', 't1');

        self::assertSame('pending_approval', $proposal['status']);
    }
}
