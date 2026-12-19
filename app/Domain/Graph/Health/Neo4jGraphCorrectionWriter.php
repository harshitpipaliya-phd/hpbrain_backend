<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

use App\Domain\Graph\Neo4jClientFactory;
use Laudis\Neo4j\Contracts\ClientInterface;

/**
 * Applies and rolls back approved graph health corrections in Neo4j.
 *
 * Strictly gated by `config('graph.sync.writes_enabled')` and tenantId.
 */
final class Neo4jGraphCorrectionWriter
{
    public function __construct(
        private readonly ?ClientInterface $neo4jClient = null,
        private readonly ?Neo4jClientFactory $clientFactory = null,
    ) {}

    /**
     * Apply an approved correction proposal to Neo4j.
     *
     * @param  array<string, mixed>  $proposal
     * @return array{applied: bool, mode: string, reason?: string}
     */
    public function apply(array $proposal): array
    {
        if (! $this->writesEnabled()) {
            return ['applied' => false, 'mode' => 'dry_run', 'reason' => 'graph.sync.writes_enabled is false'];
        }

        $product = (string) ($proposal['product'] ?? 'EB');
        $client = $this->neo4jClient ?? $this->clientFactory?->forProduct($product);
        if ($client === null) {
            return ['applied' => false, 'mode' => 'unavailable', 'reason' => 'Neo4j client unavailable'];
        }

        $tenantId = (string) ($proposal['tenant_id'] ?? 'default');
        $action = (string) ($proposal['action'] ?? '');
        $patch = is_array($proposal['proposed_patch'] ?? null) ? $proposal['proposed_patch'] : [];

        if ($action === 'merge_duplicate_entities' && ! empty($patch['primary_id']) && ! empty($patch['merge_ids'])) {
            $client->run(
                'MATCH (d {tenantId: $tenantId}) WHERE d.id IN $mergeIds SET d.merged_into = $primaryId, d.archived = true',
                [
                    'tenantId' => $tenantId,
                    'primaryId' => (string) $patch['primary_id'],
                    'mergeIds' => array_values((array) $patch['merge_ids']),
                ],
            );

            return ['applied' => true, 'mode' => 'neo4j'];
        }

        if ($action === 'revalidate_or_refresh_knowledge' && ! empty($patch['target_id'])) {
            $client->run(
                'MATCH (n {tenantId: $tenantId, id: $targetId}) SET n.verified_at = $verifiedAt',
                [
                    'tenantId' => $tenantId,
                    'targetId' => (string) $patch['target_id'],
                    'verifiedAt' => now()->toAtomString(),
                ],
            );

            return ['applied' => true, 'mode' => 'neo4j'];
        }

        return ['applied' => false, 'mode' => 'noop', 'reason' => 'No Neo4j write handler for action: ' . $action];
    }

    /**
     * Roll back a previously applied correction in Neo4j.
     *
     * @param  array<string, mixed>  $proposal
     * @return array{rolled_back: bool, mode: string, reason?: string}
     */
    public function rollback(array $proposal): array
    {
        if (! $this->writesEnabled()) {
            return ['rolled_back' => false, 'mode' => 'dry_run', 'reason' => 'graph.sync.writes_enabled is false'];
        }

        $product = (string) ($proposal['product'] ?? 'EB');
        $client = $this->neo4jClient ?? $this->clientFactory?->forProduct($product);
        if ($client === null) {
            return ['rolled_back' => false, 'mode' => 'unavailable', 'reason' => 'Neo4j client unavailable'];
        }

        $tenantId = (string) ($proposal['tenant_id'] ?? 'default');
        $action = (string) ($proposal['action'] ?? '');
        $patch = is_array($proposal['proposed_patch'] ?? null) ? $proposal['proposed_patch'] : [];

        if ($action === 'merge_duplicate_entities' && ! empty($patch['merge_ids'])) {
            $client->run(
                'MATCH (d {tenantId: $tenantId}) WHERE d.id IN $mergeIds REMOVE d.merged_into, d.archived',
                [
                    'tenantId' => $tenantId,
                    'mergeIds' => array_values((array) $patch['merge_ids']),
                ],
            );

            return ['rolled_back' => true, 'mode' => 'neo4j'];
        }

        return ['rolled_back' => false, 'mode' => 'noop', 'reason' => 'No Neo4j rollback handler for action: ' . $action];
    }

    private function writesEnabled(): bool
    {
        return function_exists('config') && (bool) config('graph.sync.writes_enabled', false);
    }
}
