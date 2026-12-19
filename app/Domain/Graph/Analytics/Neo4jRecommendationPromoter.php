<?php

declare(strict_types=1);

namespace App\Domain\Graph\Analytics;

use App\Domain\Graph\GraphVocabulary;
use DomainException;
use InvalidArgumentException;
use Laudis\Neo4j\Contracts\ClientInterface;

final class Neo4jRecommendationPromoter
{
    public function __construct(
        private readonly RelationshipRecommendationRepositoryInterface $repository,
        private readonly ?ClientInterface $neo4jClient = null,
    ) {}

    public function promote(string $tenantId, string $recommendationId): bool
    {
        $rec = $this->repository->findForTenant($tenantId, $recommendationId);
        if ($rec === null) {
            throw new DomainException('Recommendation not found for tenant.');
        }

        if (($rec['status'] ?? '') !== RelationshipRecommendationService::STATUS_APPROVED) {
            throw new DomainException('Only APPROVED recommendations can be promoted to Neo4j.');
        }

        if (! ($rec['evidence_valid'] ?? false)) {
            throw new DomainException('Cannot promote recommendation without valid evidence.');
        }

        if (($rec['promoted_at'] ?? null) !== null) {
            return false;
        }

        $type = (string) $rec['relationship_type'];
        if (! isset(GraphVocabulary::RELATIONSHIPS[$type])) {
            throw new InvalidArgumentException("Unknown relationship type: {$type}");
        }

        if ($this->neo4jClient === null) {
            throw new DomainException('Neo4j client is not available.');
        }

        $cypher = <<<CYPHER
        MATCH (a {id: \$sourceId, tenantId: \$tenantId}), (b {id: \$targetId, tenantId: \$tenantId})
        MERGE (a)-[r:{$type}]->(b)
        SET r.confidence = \$confidence,
            r.recommendation_id = \$recommendationId,
            r.approved_by = \$approvedBy,
            r.promoted_at = \$promotedAt
        CYPHER;

        $this->neo4jClient->run($cypher, [
            'tenantId' => $tenantId,
            'sourceId' => (string) $rec['source_id'],
            'targetId' => (string) $rec['target_id'],
            'confidence' => (float) ($rec['confidence'] ?? 0.0),
            'recommendationId' => $recommendationId,
            'approvedBy' => (string) ($rec['reviewed_by'] ?? ''),
            'promotedAt' => gmdate('c'),
        ]);

        return $this->repository->markPromoted($tenantId, $recommendationId);
    }
}
