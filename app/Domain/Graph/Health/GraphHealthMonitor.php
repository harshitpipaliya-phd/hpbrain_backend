<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

use DateTimeImmutable;

/**
 * Universal Graph Health Monitoring Engine.
 *
 * Identifies orphan nodes, duplicate entities, missing relationships,
 * and outdated knowledge across any graph dataset or Neo4j projection.
 */
final class GraphHealthMonitor
{
    public function __construct(
        private readonly int $defaultStaleDays = 90,
    ) {}

    /**
     * Run a full health scan on a graph snapshot (nodes + edges).
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $edges
     * @param  array<string, mixed>  $options
     * @return array{
     *     orphan_nodes: array<int, array<string, mixed>>,
     *     duplicate_entities: array<int, array<string, mixed>>,
     *     missing_relationships: array<int, array<string, mixed>>,
     *     outdated_knowledge: array<int, array<string, mixed>>,
     *     summary: array{
     *         total_nodes: int,
     *         total_edges: int,
     *         orphan_count: int,
     *         duplicate_group_count: int,
     *         missing_relationship_count: int,
     *         outdated_count: int,
     *         total_issues: int
     *     }
     * }
     */
    public function scan(array $nodes, array $edges, array $options = []): array
    {
        $staleDays = (int) ($options['stale_days'] ?? $this->defaultStaleDays);
        $asOf = isset($options['as_of']) && $options['as_of'] instanceof DateTimeImmutable
            ? $options['as_of']
            : new DateTimeImmutable();
        $expectedRelations = is_array($options['expected_relationships'] ?? null)
            ? $options['expected_relationships']
            : [];

        $orphans = $this->findOrphanNodes($nodes, $edges);
        $duplicates = $this->findDuplicateEntities($nodes);
        $missing = $this->findMissingRelationships($nodes, $edges, $expectedRelations);
        $outdated = $this->findOutdatedKnowledge($nodes, $edges, $staleDays, $asOf);

        return [
            'orphan_nodes' => $orphans,
            'duplicate_entities' => $duplicates,
            'missing_relationships' => $missing,
            'outdated_knowledge' => $outdated,
            'summary' => [
                'total_nodes' => count($nodes),
                'total_edges' => count($edges),
                'orphan_count' => count($orphans),
                'duplicate_group_count' => count($duplicates),
                'missing_relationship_count' => count($missing),
                'outdated_count' => count($outdated),
                'total_issues' => count($orphans) + count($duplicates) + count($missing) + count($outdated),
            ],
        ];
    }

    /**
     * Identify nodes with zero incident edges.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $edges
     * @return array<int, array<string, mixed>>
     */
    public function findOrphanNodes(array $nodes, array $edges): array
    {
        $connected = [];
        foreach ($edges as $edge) {
            $source = (string) ($edge['source_id'] ?? $edge['from'] ?? '');
            $target = (string) ($edge['target_id'] ?? $edge['to'] ?? '');
            if ($source !== '') {
                $connected[$source] = true;
            }
            if ($target !== '') {
                $connected[$target] = true;
            }
        }

        $orphans = [];
        foreach ($nodes as $node) {
            $id = (string) ($node['id'] ?? '');
            if ($id === '' || isset($connected[$id])) {
                continue;
            }
            $orphans[] = [
                'issue_type' => 'orphan_node',
                'severity' => 'medium',
                'node_id' => $id,
                'label' => (string) ($node['label'] ?? 'Unknown'),
                'name' => (string) ($node['name'] ?? $id),
                'product' => (string) ($node['product'] ?? 'default'),
                'reason' => 'Node has no incoming or outgoing relationships.',
            ];
        }

        return $orphans;
    }

    /**
     * Identify duplicate entities sharing the same label and normalized name/key.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @return array<int, array<string, mixed>>
     */
    public function findDuplicateEntities(array $nodes): array
    {
        $groups = [];
        foreach ($nodes as $node) {
            $id = (string) ($node['id'] ?? '');
            $label = strtolower(trim((string) ($node['label'] ?? 'unknown')));
            $name = strtolower(trim((string) ($node['name'] ?? $node['title'] ?? '')));
            if ($id === '' || $name === '') {
                continue;
            }

            $normalized = preg_replace('/\s+/', ' ', $name) ?? $name;
            $key = $label . '::' . $normalized;
            $groups[$key][] = $node;
        }

        $duplicates = [];
        foreach ($groups as $key => $members) {
            if (count($members) < 2) {
                continue;
            }

            $ids = array_values(array_map(static fn (array $n): string => (string) ($n['id'] ?? ''), $members));
            $first = $members[0];

            $duplicates[] = [
                'issue_type' => 'duplicate_entity',
                'severity' => 'high',
                'group_key' => $key,
                'label' => (string) ($first['label'] ?? 'Unknown'),
                'name' => (string) ($first['name'] ?? $first['title'] ?? ''),
                'product' => (string) ($first['product'] ?? 'default'),
                'node_ids' => $ids,
                'count' => count($ids),
                'reason' => sprintf('Found %d entities with matching label and normalized name.', count($ids)),
            ];
        }

        return $duplicates;
    }

    /**
     * Identify missing expected relationships for node labels.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $edges
     * @param  array<string, array<int, string>>  $expectedRelations  Map of source_label => [expected_rel_types]
     * @return array<int, array<string, mixed>>
     */
    public function findMissingRelationships(array $nodes, array $edges, array $expectedRelations = []): array
    {
        if ($expectedRelations === []) {
            return [];
        }

        $outgoingTypes = [];
        foreach ($edges as $edge) {
            $source = (string) ($edge['source_id'] ?? $edge['from'] ?? '');
            $type = strtoupper((string) ($edge['type'] ?? ''));
            if ($source !== '' && $type !== '') {
                $outgoingTypes[$source][$type] = true;
            }
        }

        $missing = [];
        foreach ($nodes as $node) {
            $id = (string) ($node['id'] ?? '');
            $label = (string) ($node['label'] ?? '');
            if ($id === '' || $label === '' || ! isset($expectedRelations[$label])) {
                continue;
            }

            foreach ($expectedRelations[$label] as $expectedType) {
                $normalizedType = strtoupper($expectedType);
                if (! isset($outgoingTypes[$id][$normalizedType])) {
                    $missing[] = [
                        'issue_type' => 'missing_relationship',
                        'severity' => 'medium',
                        'node_id' => $id,
                        'label' => $label,
                        'product' => (string) ($node['product'] ?? 'default'),
                        'expected_relationship' => $normalizedType,
                        'reason' => sprintf('Node %s (%s) is missing expected %s relationship.', $id, $label, $normalizedType),
                    ];
                }
            }
        }

        return $missing;
    }

    /**
     * Identify outdated nodes and edges based on staleness threshold or expired valid_to.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $edges
     * @return array<int, array<string, mixed>>
     */
    public function findOutdatedKnowledge(
        array $nodes,
        array $edges,
        int $staleDays = 90,
        ?DateTimeImmutable $asOf = null,
    ): array {
        $now = $asOf ?? new DateTimeImmutable();
        $cutoff = $now->modify(sprintf('-%d days', max(1, $staleDays)));
        $outdated = [];

        foreach ($nodes as $node) {
            $id = (string) ($node['id'] ?? '');
            $timestamp = $node['verified_at'] ?? $node['updated_at'] ?? null;
            if ($id === '' || ! is_string($timestamp) || $timestamp === '') {
                continue;
            }

            try {
                $dt = new DateTimeImmutable($timestamp);
            } catch (\Throwable) {
                continue;
            }

            if ($dt < $cutoff) {
                $outdated[] = [
                    'issue_type' => 'outdated_knowledge',
                    'entity_kind' => 'node',
                    'severity' => 'low',
                    'node_id' => $id,
                    'label' => (string) ($node['label'] ?? 'Unknown'),
                    'product' => (string) ($node['product'] ?? 'default'),
                    'last_updated' => $dt->format(DateTimeImmutable::ATOM),
                    'reason' => sprintf('Node has not been updated or verified in over %d days.', $staleDays),
                ];
            }
        }

        foreach ($edges as $edge) {
            $source = (string) ($edge['source_id'] ?? $edge['from'] ?? '');
            $target = (string) ($edge['target_id'] ?? $edge['to'] ?? '');
            $type = (string) ($edge['type'] ?? '');
            $validTo = $edge['valid_to'] ?? null;

            if ($source === '' || $target === '' || ! is_string($validTo) || $validTo === '') {
                continue;
            }

            try {
                $dt = new DateTimeImmutable($validTo);
            } catch (\Throwable) {
                continue;
            }

            if ($dt < $now) {
                $outdated[] = [
                    'issue_type' => 'outdated_knowledge',
                    'entity_kind' => 'edge',
                    'severity' => 'medium',
                    'source_id' => $source,
                    'target_id' => $target,
                    'type' => $type,
                    'product' => (string) ($edge['product'] ?? 'default'),
                    'valid_to' => $dt->format(DateTimeImmutable::ATOM),
                    'reason' => 'Relationship validity period (valid_to) has expired.',
                ];
            }
        }

        return $outdated;
    }
}
