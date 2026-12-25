<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Graph\Health;

use App\Domain\Graph\Health\GraphChangeGovernanceService;
use App\Domain\Graph\Health\GraphHealthDashboardService;
use App\Domain\Graph\Health\GraphHealthMonitor;
use App\Domain\Graph\Health\GraphQualityScorer;
use App\Domain\Graph\Health\GraphRecommendationAiAdvisorInterface;
use App\Domain\Graph\Health\GraphRecommendationEngine;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class GraphHealthEngineTest extends TestCase
{
    public function test_monitor_identifies_orphans_duplicates_missing_relationships_and_outdated_knowledge(): void
    {
        $now = new DateTimeImmutable('2026-12-19T00:00:00+00:00');
        $monitor = new GraphHealthMonitor(defaultStaleDays: 90);

        $nodes = [
            [
                'id' => 'n1',
                'label' => 'Service',
                'name' => 'Auth Service',
                'product' => 'core',
                'updated_at' => '2026-12-01T00:00:00+00:00',
            ],
            [
                'id' => 'n2',
                'label' => 'Service',
                'name' => 'auth   service',
                'product' => 'core',
                'updated_at' => '2026-01-01T00:00:00+00:00', // stale
            ],
            [
                'id' => 'n3',
                'label' => 'Database',
                'name' => 'Users DB',
                'product' => 'core',
                'updated_at' => '2026-12-10T00:00:00+00:00',
            ],
        ];

        $edges = [
            [
                'source_id' => 'n1',
                'target_id' => 'n3',
                'type' => 'DEPENDS_ON',
                'product' => 'core',
                'valid_to' => '2026-11-01T00:00:00+00:00', // expired
            ],
        ];

        $report = $monitor->scan($nodes, $edges, [
            'as_of' => $now,
            'expected_relationships' => [
                'Service' => ['OWNED_BY'],
            ],
        ]);

        self::assertCount(1, $report['orphan_nodes']);
        self::assertSame('n2', $report['orphan_nodes'][0]['node_id']);

        self::assertCount(1, $report['duplicate_entities']);
        self::assertSame(['n1', 'n2'], $report['duplicate_entities'][0]['node_ids']);

        self::assertCount(2, $report['missing_relationships']);
        self::assertCount(2, $report['outdated_knowledge']); // n2 + expired edge
        self::assertSame(6, $report['summary']['total_issues']);
    }

    public function test_quality_scorer_computes_all_five_dimensions_and_grade(): void
    {
        $now = new DateTimeImmutable('2026-12-19T00:00:00+00:00');
        $scorer = new GraphQualityScorer();

        $nodes = [
            [
                'id' => 'n1',
                'label' => 'Service',
                'name' => 'Billing',
                'confidence' => 0.95,
                'updated_at' => '2026-12-15T00:00:00+00:00',
                'evidence' => ['doc_1'],
            ],
            [
                'id' => 'n2',
                'label' => 'Database',
                'name' => 'BillingDB',
                'confidence' => 0.90,
                'updated_at' => '2026-12-16T00:00:00+00:00',
                'source_document_id' => 'doc_2',
            ],
        ];

        $edges = [
            [
                'source_id' => 'n1',
                'target_id' => 'n2',
                'type' => 'USES',
                'confidence' => 0.95,
                'provenance' => ['extractor' => 'doc'],
            ],
        ];

        $result = $scorer->score($nodes, $edges, ['as_of' => $now]);

        self::assertSame(100.0, $result['dimensions']['completeness']);
        self::assertSame(100.0, $result['dimensions']['connectivity']);
        self::assertSame(100.0, $result['dimensions']['freshness']);
        self::assertSame(100.0, $result['dimensions']['evidence_availability']);
        self::assertGreaterThanOrEqual(90.0, $result['overall_score']);
        self::assertSame('A', $result['grade']);
    }

    public function test_recommendation_engine_generates_prioritized_recommendations_and_supports_ai_advisor(): void
    {
        $advisor = new class implements GraphRecommendationAiAdvisorInterface {
            public function advise(array $recommendations, array $context = []): array
            {
                return array_map(static function (array $rec): array {
                    $rec['ai_enhanced'] = true;

                    return $rec;
                }, $recommendations);
            }
        };

        $engine = new GraphRecommendationEngine($advisor);
        $recs = $engine->recommend([
            'duplicate_entities' => [
                ['label' => 'Service', 'name' => 'Auth', 'product' => 'core', 'node_ids' => ['n1', 'n2'], 'reason' => 'Duplicate'],
            ],
            'orphan_nodes' => [
                ['node_id' => 'n3', 'label' => 'Service', 'name' => 'Orphan', 'product' => 'core', 'reason' => 'Orphan'],
            ],
        ]);

        self::assertCount(2, $recs);
        self::assertSame('merge_duplicate_entities', $recs[0]['action']);
        self::assertTrue($recs[0]['ai_enhanced']);
    }

    public function test_governance_service_tracks_approvals_versions_and_audit_trail(): void
    {
        $governance = new GraphChangeGovernanceService();

        $proposal = $governance->propose([
            'id' => 'rec_1',
            'category' => 'graph_correction',
            'action' => 'merge_duplicate_entities',
            'product' => 'core',
            'target_ids' => ['n1', 'n2'],
            'proposed_patch' => ['primary_id' => 'n1', 'merge_ids' => ['n2']],
            'rationale' => 'Duplicate entity',
        ], 'ai-engine', 'tenant-x');

        self::assertSame('pending_approval', $proposal['status']);

        $approved = $governance->approve('rec_1', 'tenant-x', 'alice', 'Looks good');
        self::assertSame('approved', $approved['status']);

        $applied = $governance->applyApproved('rec_1', 'tenant-x', 'alice', ['n2' => 'exists'], ['n2' => 'merged_into_n1']);
        self::assertSame('applied', $applied['proposal']['status']);
        self::assertSame(1, $applied['version']['version']);

        self::assertCount(1, $governance->getVersionHistory('n1,n2'));
        self::assertCount(3, $governance->getAuditTrail());
    }

    public function test_dashboard_service_aggregates_product_wise_scores_issues_and_recommendations(): void
    {
        $dashboard = new GraphHealthDashboardService(
            new GraphHealthMonitor(),
            new GraphQualityScorer(),
            new GraphRecommendationEngine(),
        );

        $nodes = [
            ['id' => 'p1_n1', 'label' => 'Service', 'name' => 'Search', 'product' => 'search', 'updated_at' => '2026-12-10T00:00:00+00:00'],
            ['id' => 'p2_n1', 'label' => 'Service', 'name' => 'Pay', 'product' => 'payments', 'updated_at' => '2026-12-10T00:00:00+00:00'],
        ];

        $result = $dashboard->buildDashboard($nodes, []);

        self::assertArrayHasKey('search', $result['products']);
        self::assertArrayHasKey('payments', $result['products']);
        self::assertSame(2, $result['overall']['issue_summary']['orphan_count']);
        self::assertCount(2, $result['recommendations']);
    }
}
