<?php

declare(strict_types=1);

namespace App\Domain\GraphHealth\Evaluation;

/**
 * Evaluation & Integration layer, Graph Health module — the same role
 * `GraphRagEvaluationDataset` plays for the Shared Evidence Contract,
 * applied to `GraphChangeGovernanceService`/`GraphHealthDashboardService`.
 * This dataset does not add, change or re-verify any governance/quality
 * behavior beyond what it already has; it only names, versions and
 * sequences the scenarios `GraphHealthEvaluationService` replays against
 * that existing pipeline.
 *
 * VERSIONED ON PURPOSE, same convention as `GraphRagEvaluationDataset::DATASET_VERSION`.
 *
 * DETERMINISTIC, NO LIVE NEO4J CALL — the governance lifecycle itself never
 * touches Neo4j unless `config('graph.sync.writes_enabled')` is true (it
 * defaults false, see `Neo4jGraphCorrectionWriter::writesEnabled()`), and
 * every case here runs `GraphChangeGovernanceService` in its own in-memory
 * mode (no repository/writer injected — the same fallback branch
 * `GraphHealthEngineTest`/`GraphHealthEndToEndTest` already exercise), so
 * nothing here needs a database or a live graph connection either. The one
 * `quality_scan_smoke` case below is a case BECAUSE of that: it asserts the
 * dashboard's own "N/A, not a fabricated score" honesty when Neo4j is
 * unavailable (`Neo4jGraphHealthReader(null)`), matching
 * `GraphHealthNeo4jIntegrationTest::test_unavailable_neo4j_returns_unavailable_status_and_null_score()`,
 * now as a scored case in the same aggregate report.
 *
 * STRUCTURALLY DIFFERENT FROM `GraphRagEvaluationDataset`: a GraphRAG case is
 * one independent query with one expected answer; a case here is a SEQUENCE
 * of governance actions (propose, approve, reject, apply, rollback, or a
 * quality-scan probe), because the thing under test — tenant isolation
 * across a stateful approval lifecycle — only exists across a sequence,
 * never a single call. Each case therefore also carries its OWN tenant
 * id(s) rather than taking one `{tenantId}` command argument the way
 * `graphrag:evaluate {tenantId}` does — cross-tenant refusal is the whole
 * point of half these cases, so a single tenant argument would not fit.
 *
 * The write-error / write-noop paths (`Neo4jGraphCorrectionWriter` reporting
 * `mode: 'error'`/`'noop'`) are deliberately NOT covered here — they need a
 * fake `Laudis\Neo4j\Contracts\ClientInterface`, which is reasonable to
 * construct with PHPUnit's mocking inside a test (see
 * `GraphHealthPhase2Test`) but not from production domain code, which this
 * dataset is. That behavior is unit-tested directly instead.
 */
final class GraphHealthEvaluationDataset
{
    public const DATASET_VERSION = '1.0.0';

    public const CASE_TYPE_LIFECYCLE_NORMAL = 'lifecycle_normal';

    public const CASE_TYPE_CROSS_TENANT_REFUSED = 'cross_tenant_refused';

    public const CASE_TYPE_INVALID_STATE_TRANSITION = 'invalid_state_transition';

    public const CASE_TYPE_QUALITY_SCAN_SMOKE = 'quality_scan_smoke';

    /**
     * @return array<int, array{
     *     id: string,
     *     caseType: string,
     *     recommendation?: array<string, mixed>,
     *     steps?: array<int, array{
     *         action: 'propose'|'approve'|'reject'|'apply'|'rollback',
     *         actorTenantId: string,
     *         expected: 'ok'|'refused_not_found'|'refused_invalid_state',
     *     }>,
     * }>
     */
    public static function cases(): array
    {
        $recommendation = static fn (string $id): array => [
            'id' => $id,
            'category' => 'graph_correction',
            'action' => 'revalidate_or_refresh_knowledge',
            'product' => 'EB',
            'target_ids' => ['eval-node-' . $id],
        ];

        return [
            [
                'id' => 'same-tenant-full-lifecycle',
                'caseType' => self::CASE_TYPE_LIFECYCLE_NORMAL,
                'recommendation' => $recommendation('lifecycle-1'),
                'steps' => [
                    ['action' => 'propose', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'approve', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'apply', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'rollback', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                ],
            ],
            [
                'id' => 'same-tenant-reject-lifecycle',
                'caseType' => self::CASE_TYPE_LIFECYCLE_NORMAL,
                'recommendation' => $recommendation('lifecycle-2'),
                'steps' => [
                    ['action' => 'propose', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'reject', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                ],
            ],
            [
                'id' => 'cross-tenant-approve-refused',
                'caseType' => self::CASE_TYPE_CROSS_TENANT_REFUSED,
                'recommendation' => $recommendation('cross-1'),
                'steps' => [
                    ['action' => 'propose', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'approve', 'actorTenantId' => 'eval-tenant-b', 'expected' => 'refused_not_found'],
                ],
            ],
            [
                'id' => 'cross-tenant-reject-refused',
                'caseType' => self::CASE_TYPE_CROSS_TENANT_REFUSED,
                'recommendation' => $recommendation('cross-2'),
                'steps' => [
                    ['action' => 'propose', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'reject', 'actorTenantId' => 'eval-tenant-b', 'expected' => 'refused_not_found'],
                ],
            ],
            [
                'id' => 'cross-tenant-apply-refused',
                'caseType' => self::CASE_TYPE_CROSS_TENANT_REFUSED,
                'recommendation' => $recommendation('cross-3'),
                'steps' => [
                    ['action' => 'propose', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'approve', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'apply', 'actorTenantId' => 'eval-tenant-b', 'expected' => 'refused_not_found'],
                ],
            ],
            [
                'id' => 'cross-tenant-rollback-refused',
                'caseType' => self::CASE_TYPE_CROSS_TENANT_REFUSED,
                'recommendation' => $recommendation('cross-4'),
                'steps' => [
                    ['action' => 'propose', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'approve', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'apply', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'rollback', 'actorTenantId' => 'eval-tenant-b', 'expected' => 'refused_not_found'],
                ],
            ],
            [
                'id' => 'approve-after-reject-is-invalid-state',
                'caseType' => self::CASE_TYPE_INVALID_STATE_TRANSITION,
                'recommendation' => $recommendation('state-1'),
                'steps' => [
                    ['action' => 'propose', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'reject', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'approve', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'refused_invalid_state'],
                ],
            ],
            [
                'id' => 'double-approve-is-invalid-state',
                'caseType' => self::CASE_TYPE_INVALID_STATE_TRANSITION,
                'recommendation' => $recommendation('state-2'),
                'steps' => [
                    ['action' => 'propose', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'approve', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'ok'],
                    ['action' => 'approve', 'actorTenantId' => 'eval-tenant-a', 'expected' => 'refused_invalid_state'],
                ],
            ],
            [
                'id' => 'quality-scan-reports-na-not-fabricated-score',
                'caseType' => self::CASE_TYPE_QUALITY_SCAN_SMOKE,
            ],
        ];
    }
}
