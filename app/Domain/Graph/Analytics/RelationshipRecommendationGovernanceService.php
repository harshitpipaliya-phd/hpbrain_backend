<?php

declare(strict_types=1);

namespace App\Domain\Graph\Analytics;

use App\Domain\Graph\Sync\Neo4jWriter;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Self-Evolving KG relationship-ingest — the approval/rollback half. A
 * PENDING_APPROVAL row written by RelationshipIngestService never reaches
 * Neo4j on its own; only an explicit approve() through here does, and only
 * a previously-approved row can be rolled back.
 *
 * DELIBERATELY NOT `Neo4jRecommendationPromoter` (the existing, never-wired
 * 2026-12-19 class) or `GraphChangeGovernanceService`
 * (the Epic-6 health-correction governance): the promoter's MATCH has no
 * label (a Student and a Concept sharing an id would both match), bypasses
 * the `graph.sync.writes_enabled` gate entirely, and was never bound for
 * DI; the governance service has no working write handler for an
 * "add_relationship" action at all (confirmed empty `noop` for anything
 * other than merge_duplicate_entities/revalidate_or_refresh_knowledge) and
 * runs in memory (its repository interface is also unbound). Both are left
 * untouched — this is new, narrowly-scoped code reusing only
 * `EloquentRelationshipRecommendationRepository`'s already-correct
 * compare-and-swap `transitionStatus()` (status + audit event in one
 * transaction) and `Neo4jWriter`'s label-qualified, already-gated
 * merge/delete.
 *
 * WRITES GATE: `Neo4jWriter` is resolved lazily, inside project()/retract(),
 * wrapped in try/catch — never constructor-injected — because this
 * environment's `graph.driver=neo4j` and `graph.sync.writes_enabled=true`
 * are ALREADY live (confirmed 2026-12-22, unlike the dormant-by-default
 * gate the sibling G2G product has). A real write happens the moment
 * approve() is called for real; this class does not add a second gate on
 * top of that live one, it only ever constructs the writer at the one
 * moment it is actually needed, so a resolution failure degrades to
 * `unavailable` rather than crashing the whole request.
 */
final class RelationshipRecommendationGovernanceService
{
    public function __construct(
        private readonly RelationshipRecommendationRepositoryInterface $recommendations,
    ) {
    }

    /**
     * @return array{status: string, projection: array<string, mixed>}
     *
     * @throws InvalidArgumentException when the row is not currently PENDING_APPROVAL
     * @throws RuntimeException when the row does not exist for this tenant, or the transition raced
     */
    public function approve(string $tenantId, string $id, string $actorId, string $reason = ''): array
    {
        $row = $this->requireRow($tenantId, $id);

        if ($row['status'] !== RelationshipRecommendationService::STATUS_PENDING_APPROVAL) {
            throw new InvalidArgumentException(sprintf(
                'Recommendation %s is not pending approval (status: %s).',
                $id,
                $row['status']
            ));
        }

        $transitioned = $this->recommendations->transitionStatus(
            $tenantId,
            $id,
            RelationshipRecommendationService::STATUS_PENDING_APPROVAL,
            RelationshipRecommendationService::STATUS_APPROVED,
            $actorId,
            $reason
        );

        if (! $transitioned) {
            throw new RuntimeException("Recommendation {$id} could not be approved — its status changed concurrently.");
        }

        $projection = $this->project($tenantId, $id, $row, $actorId);

        return ['status' => 'approved', 'projection' => $projection];
    }

    /**
     * @return array{status: string}
     *
     * @throws InvalidArgumentException when the row is not currently PENDING_APPROVAL
     * @throws RuntimeException when the row does not exist for this tenant, or the transition raced
     */
    public function reject(string $tenantId, string $id, string $actorId, string $reason = ''): array
    {
        $row = $this->requireRow($tenantId, $id);

        if ($row['status'] !== RelationshipRecommendationService::STATUS_PENDING_APPROVAL) {
            throw new InvalidArgumentException(sprintf(
                'Recommendation %s is not pending approval (status: %s).',
                $id,
                $row['status']
            ));
        }

        $transitioned = $this->recommendations->transitionStatus(
            $tenantId,
            $id,
            RelationshipRecommendationService::STATUS_PENDING_APPROVAL,
            RelationshipRecommendationService::STATUS_REJECTED,
            $actorId,
            $reason
        );

        if (! $transitioned) {
            throw new RuntimeException("Recommendation {$id} could not be rejected — its status changed concurrently.");
        }

        return ['status' => 'rejected'];
    }

    /**
     * Revert a previously APPROVED edge. Same shape as K-12's/G2G's own
     * rollback() — refuses on anything but APPROVED, so an ordinary
     * never-approved rejection is never mislabelled as a rollback, and
     * retracts the live Neo4j edge if one was actually written.
     *
     * @return array{status: string, retraction: array<string, mixed>}
     *
     * @throws InvalidArgumentException when the row is not currently APPROVED
     * @throws RuntimeException when the row does not exist for this tenant, or the transition raced
     */
    public function rollback(string $tenantId, string $id, string $actorId, string $reason = ''): array
    {
        $row = $this->requireRow($tenantId, $id);

        if ($row['status'] !== RelationshipRecommendationService::STATUS_APPROVED) {
            throw new InvalidArgumentException(sprintf(
                'Recommendation %s is not currently approved (status: %s) — nothing to roll back.',
                $id,
                $row['status']
            ));
        }

        $transitioned = $this->recommendations->transitionStatus(
            $tenantId,
            $id,
            RelationshipRecommendationService::STATUS_APPROVED,
            RelationshipRecommendationService::STATUS_REJECTED,
            $actorId,
            $reason
        );

        if (! $transitioned) {
            throw new RuntimeException("Recommendation {$id} could not be rolled back — its status changed concurrently.");
        }

        $retraction = $this->retract($tenantId, $row);

        return ['status' => 'rolled_back', 'retraction' => $retraction];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{projected: bool, mode: string, reason?: string}
     */
    private function project(string $tenantId, string $id, array $row, string $actorId): array
    {
        $writer = $this->writer();

        if ($writer === null) {
            return ['projected' => false, 'mode' => 'unavailable'];
        }

        try {
            $merged = $writer->mergeRelationship(
                $tenantId,
                (string) $row['relationship_type'],
                (string) $row['source_label'],
                (string) $row['source_id'],
                (string) $row['target_label'],
                (string) $row['target_id'],
                [
                    'confidence' => (float) $row['confidence'],
                    'recommendation_id' => $id,
                    'source_product' => $row['source_product'] ?? null,
                    'discovery_method' => $row['discovery_method'] ?? null,
                    'approved_by' => $actorId,
                ]
            );
        } catch (Throwable $e) {
            Log::warning('RelationshipRecommendationGovernanceService: Neo4j merge failed', [
                'recommendation_id' => $id,
                'message' => $e->getMessage(),
            ]);

            return ['projected' => false, 'mode' => 'error', 'reason' => $e->getMessage()];
        }

        if ($merged) {
            $this->recommendations->markPromoted($tenantId, $id);

            return ['projected' => true, 'mode' => 'neo4j'];
        }

        return ['projected' => false, 'mode' => 'noop', 'reason' => 'one or both endpoints do not exist in Neo4j yet'];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{retracted: bool, mode: string, reason?: string}
     */
    private function retract(string $tenantId, array $row): array
    {
        $writer = $this->writer();

        if ($writer === null) {
            return ['retracted' => false, 'mode' => 'unavailable'];
        }

        try {
            $deleted = $writer->deleteRelationship(
                $tenantId,
                (string) $row['relationship_type'],
                (string) $row['source_label'],
                (string) $row['source_id'],
                (string) $row['target_label'],
                (string) $row['target_id'],
            );
        } catch (Throwable $e) {
            Log::warning('RelationshipRecommendationGovernanceService: Neo4j delete failed', [
                'recommendation_id' => $row['id'] ?? null,
                'message' => $e->getMessage(),
            ]);

            return ['retracted' => false, 'mode' => 'error', 'reason' => $e->getMessage()];
        }

        return ['retracted' => $deleted, 'mode' => $deleted ? 'neo4j' : 'noop'];
    }

    private function writer(): ?Neo4jWriter
    {
        try {
            return app(Neo4jWriter::class);
        } catch (Throwable $e) {
            Log::warning('RelationshipRecommendationGovernanceService: could not build Neo4jWriter', [
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /** @return array<string, mixed> */
    private function requireRow(string $tenantId, string $id): array
    {
        $row = $this->recommendations->findForTenant($tenantId, $id);

        if ($row === null) {
            throw new RuntimeException("Relationship recommendation {$id} not found for this tenant.");
        }

        return $row;
    }
}
