<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

/**
 * Common Graph Health Dashboard Service.
 *
 * Aggregates product-wise quality scores, identified issues,
 * and AI-powered improvement recommendations into a unified dashboard payload.
 */
final class GraphHealthDashboardService
{
    public function __construct(
        private readonly GraphHealthMonitor $monitor,
        private readonly GraphQualityScorer $scorer,
        private readonly GraphRecommendationEngine $recommender,
        private readonly ?Neo4jGraphHealthReader $neo4jReader = null,
    ) {}

    /**
     * Build the dashboard payload by scanning a tenant's Neo4j graph.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function buildDashboardForTenant(string $tenantId, array $options = []): array
    {
        $snapshot = $this->neo4jReader !== null
            ? $this->neo4jReader->fetchSnapshot($tenantId, $options)
            : [
                'source' => 'neo4j',
                'neo4j_available' => false,
                'scan_status' => 'unavailable',
                'nodes' => [],
                'edges' => [],
                'pagination' => ['offset' => 0, 'limit' => 500, 'has_more' => false],
            ];

        $dashboard = $this->buildDashboard($snapshot['nodes'], $snapshot['edges'], [
            ...$options,
            'data_source' => $snapshot['source'],
            'scan_status' => $snapshot['scan_status'],
        ]);

        $dashboard['tenant_id'] = $tenantId;
        $dashboard['neo4j_available'] = $snapshot['neo4j_available'];
        $dashboard['scan_status'] = $snapshot['scan_status'];
        $dashboard['pagination'] = $snapshot['pagination'];
        if (isset($snapshot['error'])) {
            $dashboard['error'] = $snapshot['error'];
        }

        return $dashboard;
    }

    /**
     * Build the full dashboard payload for a graph snapshot, grouped by product.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $edges
     * @param  array<string, mixed>  $options
     * @return array{
     *     overall: array<string, mixed>,
     *     products: array<string, array<string, mixed>>,
     *     issues: array<string, mixed>,
     *     recommendations: array<int, array<string, mixed>>
     * }
     */
    public function buildDashboard(array $nodes, array $edges, array $options = []): array
    {
        $overallScore = $this->scorer->score($nodes, $edges, $options);
        $scanReport = $this->monitor->scan($nodes, $edges, $options);
        $recommendations = $this->recommender->recommend($scanReport, $options);

        $groupedNodes = [];
        foreach ($nodes as $node) {
            $product = (string) ($node['product'] ?? 'default');
            $groupedNodes[$product][] = $node;
        }

        $groupedEdges = [];
        foreach ($edges as $edge) {
            $product = (string) ($edge['product'] ?? 'default');
            $groupedEdges[$product][] = $edge;
        }

        $productNames = array_values(array_unique(array_merge(
            array_keys($groupedNodes),
            array_keys($groupedEdges),
        )));

        $products = [];
        foreach ($productNames as $product) {
            $pNodes = $groupedNodes[$product] ?? [];
            $pEdges = $groupedEdges[$product] ?? [];
            $pScore = $this->scorer->score($pNodes, $pEdges, $options);
            $pScan = $this->monitor->scan($pNodes, $pEdges, $options);
            $pRecs = array_values(array_filter(
                $recommendations,
                static fn (array $r): bool => ($r['product'] ?? 'default') === $product,
            ));

            $products[$product] = [
                'product' => $product,
                'quality' => $pScore,
                'issue_summary' => $pScan['summary'],
                'recommendation_count' => count($pRecs),
            ];
        }

        return [
            'overall' => [
                'quality' => $overallScore,
                'issue_summary' => $scanReport['summary'],
                'recommendation_count' => count($recommendations),
            ],
            'products' => $products,
            'issues' => $scanReport,
            'recommendations' => $recommendations,
        ];
    }
}
