<?php

declare(strict_types=1);

namespace App\Domain\Graph\Analytics;

interface RelationshipRecommendationRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $candidate
     */
    public function upsertCandidate(string $tenantId, array $candidate, string $actorId): string;

    public function transitionStatus(
        string $tenantId,
        string $recommendationId,
        string $expectedCurrentStatus,
        string $newStatus,
        string $actorId,
        string $reason = '',
    ): bool;

    /**
     * @return array<string, mixed>|null
     */
    public function findForTenant(string $tenantId, string $recommendationId): ?array;

    public function markPromoted(string $tenantId, string $recommendationId): bool;
}
