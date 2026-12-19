<?php

declare(strict_types=1);

namespace App\Domain\Graph\Analytics;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EloquentRelationshipRecommendationRepository implements RelationshipRecommendationRepositoryInterface
{
    public function upsertCandidate(string $tenantId, array $candidate, string $actorId): string
    {
        return DB::transaction(function () use ($tenantId, $candidate, $actorId): string {
            $existing = DB::table('relationship_recommendations')
                ->where('tenant_id', $tenantId)
                ->where('source_label', $candidate['source_label'])
                ->where('source_id', $candidate['source_id'])
                ->where('target_label', $candidate['target_label'])
                ->where('target_id', $candidate['target_id'])
                ->where('relationship_type', $candidate['type'])
                ->first();

            if ($existing !== null) {
                return (string) $existing->id;
            }

            $id = (string) Str::uuid();
            $now = now();
            $status = (string) ($candidate['status'] ?? RelationshipRecommendationService::STATUS_EVALUATED);

            DB::table('relationship_recommendations')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'source_label' => $candidate['source_label'],
                'source_id' => $candidate['source_id'],
                'target_label' => $candidate['target_label'],
                'target_id' => $candidate['target_id'],
                'relationship_type' => $candidate['type'],
                'status' => $status,
                'confidence' => $candidate['confidence'] ?? 0.0,
                'evidence_valid' => (bool) ($candidate['evidence_valid'] ?? false),
                'evidence_ids' => json_encode($candidate['evidence_ids'] ?? [], JSON_THROW_ON_ERROR),
                'contradictions' => json_encode($candidate['contradictions'] ?? [], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('relationship_recommendation_events')->insert([
                'id' => (string) Str::uuid(),
                'recommendation_id' => $id,
                'tenant_id' => $tenantId,
                'from_status' => null,
                'to_status' => $status,
                'actor_id' => $actorId,
                'reason' => 'Candidate discovered and evaluated',
                'created_at' => $now,
            ]);

            return $id;
        });
    }

    public function transitionStatus(
        string $tenantId,
        string $recommendationId,
        string $expectedCurrentStatus,
        string $newStatus,
        string $actorId,
        string $reason = '',
    ): bool {
        return DB::transaction(function () use (
            $tenantId,
            $recommendationId,
            $expectedCurrentStatus,
            $newStatus,
            $actorId,
            $reason,
        ): bool {
            $now = now();
            $updates = [
                'status' => $newStatus,
                'updated_at' => $now,
            ];

            if (in_array($newStatus, [
                RelationshipRecommendationService::STATUS_APPROVED,
                RelationshipRecommendationService::STATUS_REJECTED,
            ], true)) {
                $updates['reviewed_by'] = $actorId;
                $updates['review_reason'] = $reason;
                $updates['reviewed_at'] = $now;
            }

            $affected = DB::table('relationship_recommendations')
                ->where('id', $recommendationId)
                ->where('tenant_id', $tenantId)
                ->where('status', $expectedCurrentStatus)
                ->update($updates);

            if ($affected !== 1) {
                return false;
            }

            DB::table('relationship_recommendation_events')->insert([
                'id' => (string) Str::uuid(),
                'recommendation_id' => $recommendationId,
                'tenant_id' => $tenantId,
                'from_status' => $expectedCurrentStatus,
                'to_status' => $newStatus,
                'actor_id' => $actorId,
                'reason' => $reason,
                'created_at' => $now,
            ]);

            return true;
        });
    }

    public function findForTenant(string $tenantId, string $recommendationId): ?array
    {
        $row = DB::table('relationship_recommendations')
            ->where('id', $recommendationId)
            ->where('tenant_id', $tenantId)
            ->first();

        return $row !== null ? (array) $row : null;
    }

    public function markPromoted(string $tenantId, string $recommendationId): bool
    {
        $affected = DB::table('relationship_recommendations')
            ->where('id', $recommendationId)
            ->where('tenant_id', $tenantId)
            ->where('status', RelationshipRecommendationService::STATUS_APPROVED)
            ->whereNull('promoted_at')
            ->update([
                'promoted_at' => now(),
                'updated_at' => now(),
            ]);

        return $affected === 1;
    }
}
