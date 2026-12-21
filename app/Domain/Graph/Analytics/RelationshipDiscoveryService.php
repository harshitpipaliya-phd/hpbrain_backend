<?php

declare(strict_types=1);

namespace App\Domain\Graph\Analytics;

use App\Domain\Graph\GraphVocabulary;
use Illuminate\Support\Facades\Log;
use Laudis\Neo4j\Contracts\ClientInterface;
use Throwable;

/**
 * Automated discovery of hidden, missing, indirect, and potential relationships
 * using Neo4j graph algorithms (common neighbors, triadic closure, multi-hop
 * indirect paths) and semantic similarity (cosine similarity on embeddings).
 */
final class RelationshipDiscoveryService
{
    public function __construct(
        private readonly ?ClientInterface $neo4jClient = null,
    ) {}

    /**
     * Discover indirect (2-hop) relationships between nodes that lack a direct edge.
     *
     * @return array<int, array<string, mixed>>
     */
    public function discoverIndirectRelationships(string $tenantId, string $label, int $limit = 25): array
    {
        $this->assertKnownLabel($label);

        if ($this->neo4jClient === null) {
            return [];
        }

        $cypher = <<<CYPHER
        MATCH (a:{$label} {tenantId: \$tenantId})-[r1]->(bridge {tenantId: \$tenantId})-[r2]->(b:{$label} {tenantId: \$tenantId})
        WHERE a <> b AND NOT (a)--(b)
        RETURN a.id AS sourceId, b.id AS targetId,
               labels(bridge)[0] AS bridgeLabel, bridge.id AS bridgeId,
               type(r1) AS firstHopType, type(r2) AS secondHopType,
               count(*) AS pathCount
        ORDER BY pathCount DESC
        LIMIT \$limit
        CYPHER;

        try {
            $result = $this->neo4jClient->run($cypher, [
                'tenantId' => $tenantId,
                'limit' => $limit,
            ]);
        } catch (Throwable $e) {
            // A configured-but-unreachable Neo4j must not 500 the caller — the
            // sibling Health epic (Neo4jGraphHealthReader::fetchSnapshot)
            // already treats this as "unavailable," not an application error.
            Log::warning('RelationshipDiscoveryService: indirect-relationship discovery failed', [
                'tenant_id' => $tenantId,
                'label' => $label,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $discoveries = [];
        foreach ($result as $record) {
            $discoveries[] = [
                'kind' => 'indirect',
                'status' => 'candidate',
                'source_label' => $label,
                'source_id' => (string) $record->get('sourceId'),
                'target_label' => $label,
                'target_id' => (string) $record->get('targetId'),
                'bridge_label' => (string) $record->get('bridgeLabel'),
                'bridge_id' => (string) $record->get('bridgeId'),
                'path_types' => [
                    (string) $record->get('firstHopType'),
                    (string) $record->get('secondHopType'),
                ],
                'path_count' => (int) $record->get('pathCount'),
            ];
        }

        return $discoveries;
    }

    /**
     * Discover missing relationships via common-neighbor / Jaccard-style triadic closure.
     *
     * @return array<int, array<string, mixed>>
     */
    public function discoverMissingRelationships(string $tenantId, string $label, int $minCommonNeighbors = 2, int $limit = 25): array
    {
        $this->assertKnownLabel($label);

        if ($this->neo4jClient === null) {
            return [];
        }

        $cypher = <<<CYPHER
        MATCH (a:{$label} {tenantId: \$tenantId})--(common {tenantId: \$tenantId})--(b:{$label} {tenantId: \$tenantId})
        WHERE id(a) < id(b) AND NOT (a)--(b)
        WITH a, b, count(DISTINCT common) AS commonCount
        WHERE commonCount >= \$minCommon
        RETURN a.id AS sourceId, b.id AS targetId, commonCount
        ORDER BY commonCount DESC
        LIMIT \$limit
        CYPHER;

        try {
            $result = $this->neo4jClient->run($cypher, [
                'tenantId' => $tenantId,
                'minCommon' => $minCommonNeighbors,
                'limit' => $limit,
            ]);
        } catch (Throwable $e) {
            Log::warning('RelationshipDiscoveryService: missing-relationship discovery failed', [
                'tenant_id' => $tenantId,
                'label' => $label,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $discoveries = [];
        foreach ($result as $record) {
            $commonCount = (int) $record->get('commonCount');
            $discoveries[] = [
                'kind' => 'missing',
                'status' => 'candidate',
                'source_label' => $label,
                'source_id' => (string) $record->get('sourceId'),
                'target_label' => $label,
                'target_id' => (string) $record->get('targetId'),
                'common_neighbors' => $commonCount,
                'structural_score' => round(min(1.0, $commonCount / 10.0), 4),
            ];
        }

        return $discoveries;
    }

    /**
     * Discover potential relationships using semantic cosine similarity over node embeddings.
     *
     * @param  array<int, array{id: string, label: string, embedding: array<int, float>}>  $nodes
     * @return array<int, array<string, mixed>>
     */
    public function discoverSemanticRelationships(array $nodes, float $minSimilarity = 0.75, int $limit = 25): array
    {
        $candidates = [];
        $count = count($nodes);

        for ($i = 0; $i < $count; $i++) {
            $embA = $nodes[$i]['embedding'] ?? [];
            if ($embA === []) {
                continue;
            }
            for ($j = $i + 1; $j < $count; $j++) {
                $embB = $nodes[$j]['embedding'] ?? [];
                if ($embB === []) {
                    continue;
                }
                $similarity = self::cosineSimilarity($embA, $embB);
                if ($similarity >= $minSimilarity) {
                    $candidates[] = [
                        'kind' => 'potential_semantic',
                        'status' => 'candidate',
                        'source_label' => $nodes[$i]['label'],
                        'source_id' => $nodes[$i]['id'],
                        'target_label' => $nodes[$j]['label'],
                        'target_id' => $nodes[$j]['id'],
                        'similarity' => round($similarity, 4),
                    ];
                }
            }
        }

        usort($candidates, static fn (array $a, array $b): int => $b['similarity'] <=> $a['similarity']);

        return array_slice($candidates, 0, $limit);
    }

    /**
     * Compute cosine similarity between two numeric vectors.
     *
     * @param  array<int, float|int>  $a
     * @param  array<int, float|int>  $b
     */
    public static function cosineSimilarity(array $a, array $b): float
    {
        $len = min(count($a), count($b));
        if ($len === 0) {
            return 0.0;
        }

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;

        for ($i = 0; $i < $len; $i++) {
            $va = (float) $a[$i];
            $vb = (float) $b[$i];
            $dot += $va * $vb;
            $normA += $va * $va;
            $normB += $vb * $vb;
        }

        $denom = sqrt($normA) * sqrt($normB);

        return $denom > 0.0 ? $dot / $denom : 0.0;
    }

    private function assertKnownLabel(string $label): void
    {
        if (! GraphVocabulary::isKnownLabel($label)) {
            throw new \InvalidArgumentException("Unknown graph label: {$label}");
        }
    }
}
