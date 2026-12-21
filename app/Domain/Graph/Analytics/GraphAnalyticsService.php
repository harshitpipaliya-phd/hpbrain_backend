<?php

declare(strict_types=1);

namespace App\Domain\Graph\Analytics;

use App\Domain\Graph\GraphQueryPort;
use App\Domain\Graph\GraphVocabulary;
use Illuminate\Support\Facades\Log;
use Laudis\Neo4j\Contracts\ClientInterface;
use Throwable;

/**
 * Graph analytics engine covering centrality, community detection,
 * pathfinding, and composite relationship strength.
 */
final class GraphAnalyticsService
{
    public function __construct(
        private readonly GraphQueryPort $graph,
        private readonly ?ClientInterface $neo4jClient = null,
    ) {}

    /**
     * Compute degree centrality for nodes of a given label in a tenant graph.
     *
     * @return array<int, array{id: string, label: string, degree: int, normalized_degree: float}>
     */
    public function degreeCentrality(string $tenantId, string $label, int $limit = 25): array
    {
        $this->assertKnownLabel($label);

        if ($this->neo4jClient === null) {
            return [];
        }

        $cypher = <<<CYPHER
        MATCH (n:{$label} {tenantId: \$tenantId})
        OPTIONAL MATCH (n)-[r]-()
        WITH n, count(r) AS degree
        RETURN n.id AS id, degree
        ORDER BY degree DESC
        LIMIT \$limit
        CYPHER;

        try {
            $result = $this->neo4jClient->run($cypher, [
                'tenantId' => $tenantId,
                'limit' => $limit,
            ]);
        } catch (Throwable $e) {
            Log::warning('GraphAnalyticsService: degree centrality failed', [
                'tenant_id' => $tenantId,
                'label' => $label,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $rows = [];
        $maxDegree = 1;
        foreach ($result as $record) {
            $deg = (int) $record->get('degree');
            if ($deg > $maxDegree) {
                $maxDegree = $deg;
            }
            $rows[] = [
                'id' => (string) $record->get('id'),
                'label' => $label,
                'degree' => $deg,
            ];
        }

        return array_map(static fn (array $row): array => [
            ...$row,
            'normalized_degree' => round($row['degree'] / $maxDegree, 4),
        ], $rows);
    }

    /**
     * Run community detection (Louvain / WCC) via Neo4j GDS when available.
     *
     * @return array<int, array{id: string, label: string, community_id: int}>
     */
    public function detectCommunities(string $tenantId, string $label, int $limit = 50): array
    {
        $this->assertKnownLabel($label);

        if ($this->neo4jClient === null) {
            return [];
        }

        $cypher = <<<CYPHER
        CALL gds.louvain.stream({
            nodeQuery: 'MATCH (n:' + \$label + ' {tenantId: "' + \$tenantId + '"}) RETURN id(n) AS id',
            relationshipQuery: 'MATCH (a {tenantId: "' + \$tenantId + '"})-[r]->(b {tenantId: "' + \$tenantId + '"}) RETURN id(a) AS source, id(b) AS target'
        })
        YIELD nodeId, communityId
        WITH gds.util.asNode(nodeId) AS n, communityId
        RETURN n.id AS id, communityId
        ORDER BY communityId ASC
        LIMIT \$limit
        CYPHER;

        try {
            $result = $this->neo4jClient->run($cypher, [
                'tenantId' => $tenantId,
                'label' => $label,
                'limit' => $limit,
            ]);
        } catch (Throwable $e) {
            // Also covers the GDS plugin being absent (an unknown-procedure
            // error from Neo4j), not just a connection failure — this method
            // has no probe for that today, so both failure modes degrade the
            // same way here.
            Log::warning('GraphAnalyticsService: community detection failed', [
                'tenant_id' => $tenantId,
                'label' => $label,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $communities = [];
        foreach ($result as $record) {
            $communities[] = [
                'id' => (string) $record->get('id'),
                'label' => $label,
                'community_id' => (int) $record->get('communityId'),
            ];
        }

        return $communities;
    }

    /**
     * Find shortest path between two entities via GraphQueryPort.
     *
     * @return array<string, mixed>
     */
    public function shortestPath(
        string $tenantId,
        string $fromLabel,
        string $fromId,
        string $toLabel,
        string $toId,
        int $maxHops = 4,
    ): array {
        $this->assertKnownLabel($fromLabel);
        $this->assertKnownLabel($toLabel);

        return $this->graph->path($tenantId, $fromLabel, $fromId, $toLabel, $toId, $maxHops);
    }

    /**
     * Compute composite relationship strength in [0.0, 1.0] from weight,
     * interaction frequency, recency (days since last seen), and mutual neighbors.
     */
    public static function calculateRelationshipStrength(
        float $baseWeight,
        int $interactionCount,
        int $daysSinceLastSeen,
        int $mutualNeighbors = 0,
    ): float {
        $weightComponent = min(1.0, max(0.0, $baseWeight)) * 0.35;
        $frequencyComponent = min(1.0, log(1 + max(0, $interactionCount)) / log(21)) * 0.30;
        $recencyComponent = exp(-max(0, $daysSinceLastSeen) / 90.0) * 0.20;
        $supportComponent = min(1.0, max(0, $mutualNeighbors) / 10.0) * 0.15;

        return round(min(1.0, $weightComponent + $frequencyComponent + $recencyComponent + $supportComponent), 4);
    }

    private function assertKnownLabel(string $label): void
    {
        if (! GraphVocabulary::isKnownLabel($label)) {
            throw new \InvalidArgumentException("Unknown graph label: {$label}");
        }
    }
}
