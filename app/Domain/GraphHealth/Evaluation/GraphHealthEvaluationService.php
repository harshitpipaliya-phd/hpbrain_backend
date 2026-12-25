<?php

declare(strict_types=1);

namespace App\Domain\GraphHealth\Evaluation;

use App\Domain\Graph\Health\GraphChangeGovernanceService;
use App\Domain\Graph\Health\GraphHealthDashboardService;
use App\Domain\Graph\Health\GraphHealthMonitor;
use App\Domain\Graph\Health\GraphQualityScorer;
use App\Domain\Graph\Health\GraphRecommendationEngine;
use App\Domain\Graph\Health\Neo4jGraphHealthReader;
use InvalidArgumentException;
use Throwable;

/**
 * Evaluation & Integration layer, Graph Health module. Replays
 * `GraphHealthEvaluationDataset::cases()` through the REAL
 * `GraphChangeGovernanceService` — never a reimplementation of its
 * propose/approve/reject/apply/rollback lifecycle or its tenant-isolation
 * checks.
 *
 * Each case gets its OWN fresh `GraphChangeGovernanceService` instance in
 * its in-memory mode (no repository/writer injected), so cases never share
 * state and never touch the real `graph_health_proposals` tables or a live
 * Neo4j connection — the same discipline `GraphRagEvaluationService` applies
 * to never calling a live AI provider, applied here to never calling a
 * live graph.
 *
 * WHAT THIS DOES NOT EXERCISE. Because the service is called directly
 * rather than through `GraphHealthController`, the `jwt`/`tenant`/
 * `permission:decision.approve` route middleware never runs here, and
 * neither does the controller's own `requireAuthTenant()`/actor-id
 * resolution. Those are already covered by
 * `tests/Feature/GraphHealthNeo4jIntegrationTest.php`. This class only
 * proves the governance SERVICE's own tenant check and status-transition
 * rules, the same way `GraphRagEvaluationService`'s own docblock discloses
 * route middleware as out of its scope.
 */
final class GraphHealthEvaluationService
{
    public function run(): GraphHealthEvaluationResult
    {
        $caseResults = array_map(
            fn (array $case): GraphHealthEvaluationCaseResult => $this->runCase($case),
            GraphHealthEvaluationDataset::cases(),
        );

        return new GraphHealthEvaluationResult(GraphHealthEvaluationDataset::DATASET_VERSION, $caseResults);
    }

    /** @param  array<string, mixed>  $case */
    private function runCase(array $case): GraphHealthEvaluationCaseResult
    {
        if ($case['caseType'] === GraphHealthEvaluationDataset::CASE_TYPE_QUALITY_SCAN_SMOKE) {
            return $this->runQualityScanCase($case);
        }

        return $this->runLifecycleCase($case);
    }

    /** @param  array<string, mixed>  $case */
    private function runLifecycleCase(array $case): GraphHealthEvaluationCaseResult
    {
        $governance = new GraphChangeGovernanceService();
        $proposalId = (string) $case['recommendation']['id'];
        $stepResults = [];

        try {
            foreach ($case['steps'] as $step) {
                $stepResults[] = $this->runStep($governance, $case['recommendation'], $proposalId, $step);
            }
        } catch (Throwable $exception) {
            return new GraphHealthEvaluationCaseResult((string) $case['id'], (string) $case['caseType'], $stepResults, $exception->getMessage());
        }

        return new GraphHealthEvaluationCaseResult((string) $case['id'], (string) $case['caseType'], $stepResults);
    }

    /**
     * @param  array<string, mixed>  $recommendation
     * @param  array{action: string, actorTenantId: string, expected: string}  $step
     * @return array{action: string, expected: string, actual: string, passed: bool}
     */
    private function runStep(GraphChangeGovernanceService $governance, array $recommendation, string $proposalId, array $step): array
    {
        $action = $step['action'];
        $tenantId = $step['actorTenantId'];
        $actual = 'ok';

        try {
            match ($action) {
                'propose' => $governance->propose($recommendation, 'graph-health-eval', $tenantId),
                'approve' => $governance->approve($proposalId, $tenantId, 'graph-health-eval'),
                'reject' => $governance->reject($proposalId, $tenantId, 'graph-health-eval'),
                'apply' => $governance->applyApproved($proposalId, $tenantId, 'graph-health-eval'),
                'rollback' => $governance->rollback($proposalId, $tenantId, 'graph-health-eval'),
                default => throw new InvalidArgumentException('Unknown evaluation step action: ' . $action),
            };
        } catch (InvalidArgumentException $e) {
            // The one exception type this lifecycle ever throws, for both
            // reasons a step can legitimately fail: a cross-tenant refusal
            // ("not found") and an invalid status transition ("not pending
            // approval"/"must be approved before..."). Distinguished by
            // message content, the same signal
            // GraphHealthController::approve() et al. already rely on to
            // pick a response code.
            $actual = str_contains($e->getMessage(), 'not found') ? 'refused_not_found' : 'refused_invalid_state';
        }

        return [
            'action' => $action,
            'expected' => $step['expected'],
            'actual' => $actual,
            'passed' => $actual === $step['expected'],
        ];
    }

    /** @param  array<string, mixed>  $case */
    private function runQualityScanCase(array $case): GraphHealthEvaluationCaseResult
    {
        $dashboard = new GraphHealthDashboardService(
            new GraphHealthMonitor(),
            new GraphQualityScorer(),
            new GraphRecommendationEngine(),
            new Neo4jGraphHealthReader(null),
        );

        $result = $dashboard->buildDashboardForTenant('graph-health-eval-tenant');

        $checks = [
            ['name' => 'neo4j_available_is_false', 'passed' => $result['neo4j_available'] === false],
            ['name' => 'scan_status_is_unavailable', 'passed' => $result['scan_status'] === 'unavailable'],
            ['name' => 'overall_score_is_null_not_fabricated', 'passed' => $result['overall']['quality']['overall_score'] === null],
            ['name' => 'grade_is_na', 'passed' => $result['overall']['quality']['grade'] === 'N/A'],
        ];

        $stepResults = array_map(static fn (array $check): array => [
            'action' => $check['name'],
            'expected' => 'true',
            'actual' => $check['passed'] ? 'true' : 'false',
            'passed' => $check['passed'],
        ], $checks);

        return new GraphHealthEvaluationCaseResult((string) $case['id'], (string) $case['caseType'], $stepResults);
    }
}
