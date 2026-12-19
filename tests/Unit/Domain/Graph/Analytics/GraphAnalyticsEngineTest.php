<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Graph\Analytics;

use App\Domain\Graph\Analytics\GraphAnalyticsService;
use App\Domain\Graph\Analytics\ProductIntelligenceValidator;
use App\Domain\Graph\Analytics\RelationshipDiscoveryService;
use App\Domain\Graph\Analytics\RelationshipRecommendationService;
use App\Domain\Graph\Analytics\TemporalGraphService;
use App\Domain\Graph\GraphQueryPort;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class GraphAnalyticsEngineTest extends TestCase
{
    public function test_semantic_relationship_discovery_ranks_by_cosine_similarity(): void
    {
        $service = new RelationshipDiscoveryService();
        $nodes = [
            ['id' => 'n1', 'label' => 'Person', 'embedding' => [1.0, 0.0, 0.0]],
            ['id' => 'n2', 'label' => 'Person', 'embedding' => [0.95, 0.1, 0.0]],
            ['id' => 'n3', 'label' => 'Person', 'embedding' => [0.0, 1.0, 0.0]],
        ];

        $results = $service->discoverSemanticRelationships($nodes, 0.80);

        $this->assertCount(1, $results);
        $this->assertSame('n1', $results[0]['source_id']);
        $this->assertSame('n2', $results[0]['target_id']);
        $this->assertGreaterThan(0.95, $results[0]['similarity']);
    }

    public function test_relationship_strength_and_shortest_path(): void
    {
        $graph = $this->createMock(GraphQueryPort::class);
        $graph->expects($this->once())
            ->method('path')
            ->with('t1', 'Person', 'p1', 'Decision', 'd1', 4)
            ->willReturn(['found' => true, 'source' => 'neo4j', 'nodes' => [], 'edges' => []]);

        $analytics = new GraphAnalyticsService($graph);
        $path = $analytics->shortestPath('t1', 'Person', 'p1', 'Decision', 'd1');
        $this->assertTrue($path['found']);

        $strong = GraphAnalyticsService::calculateRelationshipStrength(0.9, 15, 2, 5);
        $weak = GraphAnalyticsService::calculateRelationshipStrength(0.2, 1, 180, 0);

        $this->assertGreaterThan($weak, $strong);
        $this->assertLessThanOrEqual(1.0, $strong);
        $this->assertGreaterThanOrEqual(0.0, $weak);
    }

    public function test_temporal_snapshot_and_knowledge_evolution(): void
    {
        $temporal = new TemporalGraphService();
        $edges = [
            [
                'source_id' => 'e1',
                'target_id' => 'e2',
                'type' => 'SUPPORTS',
                'valid_from' => '2025-01-01T00:00:00Z',
                'valid_to' => '2025-06-01T00:00:00Z',
                'superseded_by' => 'rec-2',
            ],
            [
                'source_id' => 'e1',
                'target_id' => 'e2',
                'type' => 'CONTRADICTS',
                'valid_from' => '2025-06-01T00:00:00Z',
                'valid_to' => null,
            ],
        ];

        $marchSnapshot = $temporal->snapshotAsOf($edges, new DateTimeImmutable('2025-03-15T00:00:00Z'));
        $this->assertCount(1, $marchSnapshot);
        $this->assertSame('SUPPORTS', $marchSnapshot[0]['type']);

        $evolution = $temporal->knowledgeEvolution('e1', $edges);
        $this->assertSame(2, $evolution['total_events']);
        $this->assertSame(1, $evolution['active_relationships']);
        $this->assertSame(1, $evolution['historical_relationships']);
    }

    public function test_recommendation_scoring_contradiction_detection_and_approval(): void
    {
        $service = new RelationshipRecommendationService();

        $clean = $service->evaluateCandidate([
            'source_id' => 'a',
            'target_id' => 'b',
            'type' => 'SUPPORTS',
            'structural_score' => 0.8,
            'semantic_score' => 0.9,
            'evidence_ids' => ['ev1', 'ev2'],
        ]);

        $this->assertSame('pending', $clean['status']);
        $this->assertTrue($clean['evidence_valid']);
        $this->assertGreaterThan(0.7, $clean['confidence']);

        $approved = $service->decide($clean, 'approved', 'reviewer-1', 'Verified evidence');
        $this->assertSame('approved', $approved['status']);

        $contradictory = $service->evaluateCandidate(
            [
                'source_id' => 'a',
                'target_id' => 'b',
                'type' => 'CONTRADICTS',
                'structural_score' => 0.7,
                'semantic_score' => 0.7,
                'evidence_ids' => ['ev3'],
            ],
            [['source_id' => 'a', 'target_id' => 'b', 'type' => 'SUPPORTS']],
        );

        $this->assertSame('quarantined', $contradictory['status']);
        $this->assertCount(1, $contradictory['contradictions']);
    }

    public function test_product_specific_intelligence_validation_for_k12_g2g_and_eb(): void
    {
        $validator = new ProductIntelligenceValidator(new RelationshipRecommendationService());

        $k12 = $validator->validateK12LearningGaps([
            ['student_id' => 's1', 'outcome_id' => 'math-101', 'mastery_score' => 0.2, 'attempts' => 1, 'days_since_practice' => 60],
            ['student_id' => 's2', 'outcome_id' => 'math-101', 'mastery_score' => 0.95, 'attempts' => 12, 'days_since_practice' => 1],
        ]);
        $this->assertSame('K-12', $k12['product']);
        $this->assertSame(1, $k12['gap_count']);

        $g2g = $validator->validateG2GBusinessOpportunities([
            ['source_id' => 'agency-1', 'target_id' => 'vendor-1', 'type' => 'OPPORTUNITY', 'structural_score' => 0.85, 'semantic_score' => 0.90, 'evidence_ids' => ['ev1', 'ev2']],
            ['source_id' => 'agency-2', 'target_id' => 'vendor-2', 'type' => 'OPPORTUNITY', 'structural_score' => 0.85, 'semantic_score' => 0.90, 'evidence_ids' => []],
        ]);
        $this->assertSame('G2G', $g2g['product']);
        $this->assertSame(1, $g2g['qualified_count']);

        $eb = $validator->validateEBOrganisationalRisks([
            ['id' => 'dept-core', 'label' => 'Department', 'normalized_degree' => 0.92],
            ['id' => 'dept-edge', 'label' => 'Department', 'normalized_degree' => 0.25],
        ]);
        $this->assertSame('EB', $eb['product']);
        $this->assertSame(1, $eb['bottleneck_count']);
    }

    public function test_empty_graph_and_missing_embeddings_are_handled_safely(): void
    {
        $service = new RelationshipDiscoveryService();

        $this->assertSame([], $service->discoverIndirectRelationships('t1', 'Person'));
        $this->assertSame([], $service->discoverMissingRelationships('t1', 'Person'));
        $this->assertSame([], $service->discoverSemanticRelationships([]));

        $withMissingEmbeddings = [
            ['id' => 'n1', 'label' => 'Person', 'embedding' => []],
            ['id' => 'n2', 'label' => 'Person', 'embedding' => [1.0, 0.0]],
        ];
        $this->assertSame([], $service->discoverSemanticRelationships($withMissingEmbeddings, 0.5));
    }

    public function test_candidate_status_on_semantic_discovery(): void
    {
        $service = new RelationshipDiscoveryService();
        $results = $service->discoverSemanticRelationships([
            ['id' => 'a', 'label' => 'Person', 'embedding' => [1.0, 0.0]],
            ['id' => 'b', 'label' => 'Person', 'embedding' => [1.0, 0.0]],
        ], 0.9);

        $this->assertCount(1, $results);
        $this->assertSame('candidate', $results[0]['status']);
    }

    public function test_temporal_out_of_order_events_are_sorted_chronologically(): void
    {
        $temporal = new TemporalGraphService();
        $edges = [
            ['source_id' => 'e1', 'target_id' => 'e2', 'type' => 'CONTRADICTS', 'valid_from' => '2025-06-01T00:00:00Z', 'valid_to' => null],
            ['source_id' => 'e1', 'target_id' => 'e2', 'type' => 'SUPPORTS', 'valid_from' => '2025-01-01T00:00:00Z', 'valid_to' => '2025-06-01T00:00:00Z', 'superseded_by' => 'e2'],
        ];

        $evolution = $temporal->knowledgeEvolution('e1', $edges);
        $this->assertSame('SUPPORTS', $evolution['timeline'][0]['type']);
        $this->assertSame('historical', $evolution['timeline'][0]['status']);
        $this->assertSame('CONTRADICTS', $evolution['timeline'][1]['type']);
        $this->assertSame('active', $evolution['timeline'][1]['status']);
        $this->assertSame([], $temporal->persistedSnapshotAsOf('t1', new DateTimeImmutable('2025-03-01T00:00:00Z')));
    }

    public function test_recommendation_deduplication_and_missing_evidence_approval_block(): void
    {
        $service = new RelationshipRecommendationService();

        $deduped = $service->deduplicateCandidates([
            ['source_id' => 'a', 'target_id' => 'b', 'type' => 'SUPPORTS'],
            ['source_id' => 'a', 'target_id' => 'b', 'type' => 'SUPPORTS'],
            ['source_id' => 'a', 'target_id' => 'c', 'type' => 'SUPPORTS'],
        ]);
        $this->assertCount(2, $deduped);

        $noEvidence = $service->evaluateCandidate([
            'source_id' => 'a',
            'target_id' => 'b',
            'type' => 'SUPPORTS',
            'evidence_ids' => [],
        ]);
        $this->assertSame('quarantined', $noEvidence['status']);

        $this->expectException(\DomainException::class);
        $service->decide($noEvidence, 'approved', 'reviewer-1');
    }

    public function test_neo4j_promoter_blocks_unapproved_and_already_promoted_recommendations(): void
    {
        $repo = $this->createMock(\App\Domain\Graph\Analytics\RelationshipRecommendationRepositoryInterface::class);
        $repo->method('findForTenant')->willReturnMap([
            ['t1', 'rec-pending', ['status' => 'PENDING_APPROVAL', 'evidence_valid' => true, 'promoted_at' => null, 'relationship_type' => 'SUPPORTS']],
            ['t1', 'rec-done', ['status' => 'APPROVED', 'evidence_valid' => true, 'promoted_at' => '2026-12-18T00:00:00Z', 'relationship_type' => 'SUPPORTS']],
        ]);

        $promoter = new \App\Domain\Graph\Analytics\Neo4jRecommendationPromoter($repo);

        $this->assertFalse($promoter->promote('t1', 'rec-done'));

        $this->expectException(\DomainException::class);
        $promoter->promote('t1', 'rec-pending');
    }

    public function test_temporal_create_and_supersede_without_client_returns_false(): void
    {
        $temporal = new TemporalGraphService();
        $now = new DateTimeImmutable('2026-12-18T00:00:00Z');

        $this->assertFalse($temporal->createTemporalRelationship('t1', 's1', 't1', 'SUPPORTS', $now));
        $this->assertFalse($temporal->supersedeTemporalRelationship('t1', 's1', 't1', 'SUPPORTS', $now, 'rec-2'));
    }
}
