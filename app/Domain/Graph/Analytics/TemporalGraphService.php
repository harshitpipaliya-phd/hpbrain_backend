<?php

declare(strict_types=1);

namespace App\Domain\Graph\Analytics;

use DateTimeImmutable;
use Laudis\Neo4j\Contracts\ClientInterface;

/**
 * Temporal Knowledge Graph capabilities to track historical relationships,
 * changing context, and knowledge evolution over time.
 *
 * Supports both Neo4j-persisted temporal queries (when ClientInterface is
 * available) and in-memory temporal evaluation.
 */
final class TemporalGraphService
{
    public function __construct(
        private readonly ?ClientInterface $neo4jClient = null,
    ) {}

    /**
     * Persist a new temporal relationship version in Neo4j.
     */
    public function createTemporalRelationship(
        string $tenantId,
        string $sourceId,
        string $targetId,
        string $type,
        DateTimeImmutable $validFrom,
        ?DateTimeImmutable $validTo = null,
        ?string $recommendationId = null,
    ): bool {
        if ($this->neo4jClient === null) {
            return false;
        }

        if (! isset(\App\Domain\Graph\GraphVocabulary::RELATIONSHIPS[$type])) {
            throw new \InvalidArgumentException("Unknown relationship type: {$type}");
        }

        $cypher = <<<CYPHER
        MATCH (a {id: \$sourceId, tenantId: \$tenantId}), (b {id: \$targetId, tenantId: \$tenantId})
        CREATE (a)-[r:{$type} {
            valid_from: \$validFrom,
            valid_to: \$validTo,
            recorded_at: \$recordedAt,
            recommendation_id: \$recommendationId
        }]->(b)
        RETURN r
        CYPHER;

        $this->neo4jClient->run($cypher, [
            'tenantId' => $tenantId,
            'sourceId' => $sourceId,
            'targetId' => $targetId,
            'validFrom' => $validFrom->format('c'),
            'validTo' => $validTo?->format('c'),
            'recordedAt' => gmdate('c'),
            'recommendationId' => $recommendationId,
        ]);

        return true;
    }

    /**
     * Supersede an active temporal relationship in Neo4j by setting valid_to and superseded_by.
     */
    public function supersedeTemporalRelationship(
        string $tenantId,
        string $sourceId,
        string $targetId,
        string $type,
        DateTimeImmutable $validTo,
        string $supersededBy,
    ): bool {
        if ($this->neo4jClient === null) {
            return false;
        }

        if (! isset(\App\Domain\Graph\GraphVocabulary::RELATIONSHIPS[$type])) {
            throw new \InvalidArgumentException("Unknown relationship type: {$type}");
        }

        $cypher = <<<CYPHER
        MATCH (a {id: \$sourceId, tenantId: \$tenantId})-[r:{$type}]->(b {id: \$targetId, tenantId: \$tenantId})
        WHERE r.valid_to IS NULL
        SET r.valid_to = \$validTo,
            r.superseded_by = \$supersededBy
        RETURN r
        CYPHER;

        $this->neo4jClient->run($cypher, [
            'tenantId' => $tenantId,
            'sourceId' => $sourceId,
            'targetId' => $targetId,
            'validTo' => $validTo->format('c'),
            'supersededBy' => $supersededBy,
        ]);

        return true;
    }

    /**
     * Query persisted Neo4j relationships valid at a given historical timestamp.
     *
     * @return array<int, array<string, mixed>>
     */
    public function persistedSnapshotAsOf(string $tenantId, DateTimeImmutable $asOf, int $limit = 100): array
    {
        if ($this->neo4jClient === null) {
            return [];
        }

        $cypher = <<<'CYPHER'
        MATCH (a {tenantId: $tenantId})-[r]->(b {tenantId: $tenantId})
        WHERE r.valid_from IS NOT NULL
          AND r.valid_from <= $asOf
          AND (r.valid_to IS NULL OR r.valid_to > $asOf)
        RETURN a.id AS sourceId, b.id AS targetId, type(r) AS type,
               r.valid_from AS validFrom, r.valid_to AS validTo,
               r.recorded_at AS recordedAt, r.superseded_by AS supersededBy
        ORDER BY r.valid_from ASC
        LIMIT $limit
        CYPHER;

        $result = $this->neo4jClient->run($cypher, [
            'tenantId' => $tenantId,
            'asOf' => $asOf->format('c'),
            'limit' => $limit,
        ]);

        $edges = [];
        foreach ($result as $record) {
            $edges[] = [
                'source_id' => (string) $record->get('sourceId'),
                'target_id' => (string) $record->get('targetId'),
                'type' => (string) $record->get('type'),
                'valid_from' => (string) $record->get('validFrom'),
                'valid_to' => $record->get('validTo') !== null ? (string) $record->get('validTo') : null,
                'recorded_at' => $record->get('recordedAt') !== null ? (string) $record->get('recordedAt') : null,
                'superseded_by' => $record->get('supersededBy') !== null ? (string) $record->get('supersededBy') : null,
            ];
        }

        return $edges;
    }

    /**
     * Query persisted Neo4j temporal relationship history for an entity.
     *
     * @return array<string, mixed>
     */
    public function persistedKnowledgeEvolution(string $tenantId, string $entityId, int $limit = 100): array
    {
        if ($this->neo4jClient === null) {
            return $this->knowledgeEvolution($entityId, []);
        }

        $cypher = <<<'CYPHER'
        MATCH (a {tenantId: $tenantId})-[r]->(b {tenantId: $tenantId})
        WHERE (a.id = $entityId OR b.id = $entityId)
          AND r.valid_from IS NOT NULL
        RETURN a.id AS sourceId, b.id AS targetId, type(r) AS type,
               r.valid_from AS validFrom, r.valid_to AS validTo,
               r.recorded_at AS recordedAt, r.superseded_by AS supersededBy
        ORDER BY r.valid_from ASC
        LIMIT $limit
        CYPHER;

        $result = $this->neo4jClient->run($cypher, [
            'tenantId' => $tenantId,
            'entityId' => $entityId,
            'limit' => $limit,
        ]);

        $edges = [];
        foreach ($result as $record) {
            $edges[] = [
                'source_id' => (string) $record->get('sourceId'),
                'target_id' => (string) $record->get('targetId'),
                'type' => (string) $record->get('type'),
                'valid_from' => (string) $record->get('validFrom'),
                'valid_to' => $record->get('validTo') !== null ? (string) $record->get('validTo') : null,
                'recorded_at' => $record->get('recordedAt') !== null ? (string) $record->get('recordedAt') : null,
                'superseded_by' => $record->get('supersededBy') !== null ? (string) $record->get('supersededBy') : null,
            ];
        }

        return $this->knowledgeEvolution($entityId, $edges);
    }

    /**
     * Filter a list of temporal edges to those valid at a given point in time.
     *
     * @param  array<int, array{source_id: string, target_id: string, type: string, valid_from: string, valid_to: ?string, superseded_by?: ?string, context?: array<string, mixed>}>  $edges
     * @return array<int, array<string, mixed>>
     */
    public function snapshotAsOf(array $edges, DateTimeImmutable $asOf): array
    {
        $active = [];

        foreach ($edges as $edge) {
            $validFrom = new DateTimeImmutable($edge['valid_from']);
            $validTo = isset($edge['valid_to']) && $edge['valid_to'] !== null
                ? new DateTimeImmutable($edge['valid_to'])
                : null;

            if ($validFrom <= $asOf && ($validTo === null || $validTo > $asOf)) {
                $active[] = $edge;
            }
        }

        return $active;
    }

    /**
     * Build a chronological context-change and knowledge-evolution timeline
     * for an entity from its temporal relationship history.
     *
     * @param  array<int, array{source_id: string, target_id: string, type: string, valid_from: string, valid_to: ?string, confidence?: float, superseded_by?: ?string, context?: array<string, mixed>}>  $edges
     * @return array<string, mixed>
     */
    public function knowledgeEvolution(string $entityId, array $edges): array
    {
        $relevant = array_values(array_filter(
            $edges,
            static fn (array $e): bool => $e['source_id'] === $entityId || $e['target_id'] === $entityId
        ));

        usort(
            $relevant,
            static fn (array $a, array $b): int => strcmp($a['valid_from'], $b['valid_from'])
        );

        $timeline = [];
        $supersededCount = 0;
        $activeCount = 0;

        foreach ($relevant as $edge) {
            $isSuperseded = ! empty($edge['superseded_by']) || ($edge['valid_to'] ?? null) !== null;
            if ($isSuperseded) {
                $supersededCount++;
            } else {
                $activeCount++;
            }

            $timeline[] = [
                'type' => $edge['type'],
                'source_id' => $edge['source_id'],
                'target_id' => $edge['target_id'],
                'valid_from' => $edge['valid_from'],
                'valid_to' => $edge['valid_to'] ?? null,
                'status' => $isSuperseded ? 'historical' : 'active',
                'superseded_by' => $edge['superseded_by'] ?? null,
                'confidence' => $edge['confidence'] ?? null,
                'context' => $edge['context'] ?? [],
            ];
        }

        return [
            'entity_id' => $entityId,
            'total_events' => count($timeline),
            'active_relationships' => $activeCount,
            'historical_relationships' => $supersededCount,
            'timeline' => $timeline,
        ];
    }
}
