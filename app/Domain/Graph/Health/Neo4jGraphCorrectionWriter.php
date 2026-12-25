<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

use App\Domain\Graph\Neo4jClientFactory;
use Laudis\Neo4j\Contracts\ClientInterface;
use Throwable;

/**
 * Applies and rolls back approved graph health corrections in Neo4j.
 *
 * Strictly gated by `config('graph.sync.writes_enabled')` and tenantId.
 *
 * CRASH DISCIPLINE (confirmed gap, fixed this pass): neither `apply()` nor
 * `rollback()` previously caught anything — a real Neo4j failure (connection
 * drop, constraint violation) threw straight out past the governance
 * service into the controller, instead of degrading to a reported `mode:
 * 'error'` the caller can act on. Both are now wrapped, matching
 * `App\Domain\Graph\Neo4jGraphAdapter`'s own rule elsewhere in this
 * codebase that a Throwable must never reach a controller un-degraded.
 *
 * AFFECTED-COUNT (confirmed gap, fixed this pass): neither write confirmed
 * it actually matched a node before reporting success — a `merge`/
 * `revalidate` proposal for an id that doesn't exist (wrong tenant, already
 * deleted, a stale id) silently reported `mode: 'neo4j'`/`applied: true`
 * with nothing actually changed. Both now `RETURN` what they matched and
 * report `noop_no_match` on zero.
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
     * @return array{applied: bool, mode: string, reason?: string, before?: array<string, mixed>, after?: array<string, mixed>}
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

        try {
            if ($action === 'merge_duplicate_entities' && ! empty($patch['primary_id']) && ! empty($patch['merge_ids'])) {
                $result = $client->run(
                    'MATCH (d {tenantId: $tenantId}) WHERE d.id IN $mergeIds '
                    . 'WITH d, d.id AS nodeId, d.merged_into AS priorMergedInto, d.archived AS priorArchived '
                    . 'SET d.merged_into = $primaryId, d.archived = true '
                    . 'RETURN nodeId, priorMergedInto, priorArchived',
                    [
                        'tenantId' => $tenantId,
                        'primaryId' => (string) $patch['primary_id'],
                        'mergeIds' => array_values((array) $patch['merge_ids']),
                    ],
                );

                $before = [];
                foreach ($result as $row) {
                    $before[(string) $row->get('nodeId')] = [
                        'merged_into' => $row->get('priorMergedInto'),
                        'archived' => $row->get('priorArchived'),
                    ];
                }

                if ($before === []) {
                    return ['applied' => false, 'mode' => 'noop_no_match', 'reason' => 'No matching node(s) found for this tenant.'];
                }

                return [
                    'applied' => true,
                    'mode' => 'neo4j',
                    'before' => $before,
                    'after' => ['merged_into' => (string) $patch['primary_id'], 'archived' => true],
                ];
            }

            if ($action === 'revalidate_or_refresh_knowledge' && ! empty($patch['target_id'])) {
                $verifiedAt = now()->toAtomString();
                $result = $client->run(
                    'MATCH (n {tenantId: $tenantId, id: $targetId}) '
                    . 'WITH n, n.verified_at AS priorVerifiedAt '
                    . 'SET n.verified_at = $verifiedAt '
                    . 'RETURN priorVerifiedAt',
                    [
                        'tenantId' => $tenantId,
                        'targetId' => (string) $patch['target_id'],
                        'verifiedAt' => $verifiedAt,
                    ],
                );

                $matched = false;
                $priorVerifiedAt = null;
                foreach ($result as $row) {
                    $matched = true;
                    $priorVerifiedAt = $row->get('priorVerifiedAt');
                }

                if (! $matched) {
                    return ['applied' => false, 'mode' => 'noop_no_match', 'reason' => 'No matching node found for this tenant.'];
                }

                return [
                    'applied' => true,
                    'mode' => 'neo4j',
                    'before' => ['verified_at' => $priorVerifiedAt],
                    'after' => ['verified_at' => $verifiedAt],
                ];
            }
        } catch (Throwable $exception) {
            report($exception);

            return ['applied' => false, 'mode' => 'error', 'reason' => $exception->getMessage()];
        }

        return ['applied' => false, 'mode' => 'noop', 'reason' => 'No Neo4j write handler for action: ' . $action];
    }

    /**
     * Roll back a previously applied correction in Neo4j.
     *
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>  $before  The applied version's own captured
     *                                        "before" state, needed to restore a
     *                                        value (e.g. a revalidate correction's
     *                                        prior verified_at) rather than guessing one.
     * @return array{rolled_back: bool, mode: string, reason?: string}
     */
    public function rollback(array $proposal, array $before = []): array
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

        try {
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

            if ($action === 'revalidate_or_refresh_knowledge' && ! empty($patch['target_id'])) {
                $priorVerifiedAt = $before['verified_at'] ?? null;

                if ($priorVerifiedAt === null) {
                    $client->run(
                        'MATCH (n {tenantId: $tenantId, id: $targetId}) REMOVE n.verified_at',
                        ['tenantId' => $tenantId, 'targetId' => (string) $patch['target_id']],
                    );
                } else {
                    $client->run(
                        'MATCH (n {tenantId: $tenantId, id: $targetId}) SET n.verified_at = $priorVerifiedAt',
                        ['tenantId' => $tenantId, 'targetId' => (string) $patch['target_id'], 'priorVerifiedAt' => $priorVerifiedAt],
                    );
                }

                return ['rolled_back' => true, 'mode' => 'neo4j'];
            }
        } catch (Throwable $exception) {
            report($exception);

            return ['rolled_back' => false, 'mode' => 'error', 'reason' => $exception->getMessage()];
        }

        return ['rolled_back' => false, 'mode' => 'noop', 'reason' => 'No Neo4j rollback handler for action: ' . $action];
    }

    private function writesEnabled(): bool
    {
        return function_exists('config') && (bool) config('graph.sync.writes_enabled', false);
    }
}
