<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

/**
 * AI-powered Recommendation Engine for graph correction,
 * knowledge enrichment, and relationship improvement.
 */
final class GraphRecommendationEngine
{
    public function __construct(
        private readonly ?GraphRecommendationAiAdvisorInterface $aiAdvisor = null,
    ) {}

    /**
     * Generate prioritized recommendations from a health scan report.
     *
     * @param  array<string, mixed>  $scanReport  Output of GraphHealthMonitor::scan()
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    public function recommend(array $scanReport, array $context = []): array
    {
        $recommendations = [];

        foreach ($scanReport['duplicate_entities'] ?? [] as $dup) {
            $nodeIds = $dup['node_ids'] ?? [];
            if (count($nodeIds) < 2) {
                continue;
            }
            $recommendations[] = [
                'id' => $this->makeId('merge', implode('-', $nodeIds)),
                'category' => 'graph_correction',
                'action' => 'merge_duplicate_entities',
                'priority' => 'high',
                'confidence' => 0.92,
                'product' => (string) ($dup['product'] ?? 'default'),
                'target_ids' => $nodeIds,
                'title' => sprintf('Merge %d duplicate %s entities ("%s")', count($nodeIds), $dup['label'] ?? 'Entity', $dup['name'] ?? ''),
                'rationale' => (string) ($dup['reason'] ?? 'Duplicate entities detected.'),
                'proposed_patch' => [
                    'primary_id' => $nodeIds[0],
                    'merge_ids' => array_slice($nodeIds, 1),
                ],
                'requires_approval' => true,
            ];
        }

        foreach ($scanReport['missing_relationships'] ?? [] as $missing) {
            $nodeId = (string) ($missing['node_id'] ?? '');
            $relType = (string) ($missing['expected_relationship'] ?? 'RELATED_TO');
            $recommendations[] = [
                'id' => $this->makeId('rel', $nodeId . '-' . $relType),
                'category' => 'relationship_improvement',
                'action' => 'add_missing_relationship',
                'priority' => 'medium',
                'confidence' => 0.80,
                'product' => (string) ($missing['product'] ?? 'default'),
                'target_ids' => [$nodeId],
                'title' => sprintf('Add %s relationship for %s', $relType, $nodeId),
                'rationale' => (string) ($missing['reason'] ?? 'Expected relationship is missing.'),
                'proposed_patch' => [
                    'source_id' => $nodeId,
                    'relationship_type' => $relType,
                ],
                'requires_approval' => true,
            ];
        }

        foreach ($scanReport['orphan_nodes'] ?? [] as $orphan) {
            $nodeId = (string) ($orphan['node_id'] ?? '');
            $recommendations[] = [
                'id' => $this->makeId('orphan', $nodeId),
                'category' => 'relationship_improvement',
                'action' => 'connect_or_archive_orphan',
                'priority' => 'medium',
                'confidence' => 0.78,
                'product' => (string) ($orphan['product'] ?? 'default'),
                'target_ids' => [$nodeId],
                'title' => sprintf('Connect or archive orphan %s ("%s")', $orphan['label'] ?? 'Node', $orphan['name'] ?? $nodeId),
                'rationale' => (string) ($orphan['reason'] ?? 'Orphan node has no relationships.'),
                'proposed_patch' => [
                    'node_id' => $nodeId,
                    'suggested_action' => 'link_to_product_root',
                ],
                'requires_approval' => true,
            ];
        }

        foreach ($scanReport['outdated_knowledge'] ?? [] as $stale) {
            $targetId = (string) ($stale['node_id'] ?? (($stale['source_id'] ?? '') . '->' . ($stale['target_id'] ?? '')));
            $recommendations[] = [
                'id' => $this->makeId('stale', $targetId),
                'category' => 'knowledge_enrichment',
                'action' => 'revalidate_or_refresh_knowledge',
                'priority' => 'low',
                'confidence' => 0.85,
                'product' => (string) ($stale['product'] ?? 'default'),
                'target_ids' => [$targetId],
                'title' => sprintf('Revalidate outdated knowledge (%s)', $targetId),
                'rationale' => (string) ($stale['reason'] ?? 'Knowledge is stale or expired.'),
                'proposed_patch' => [
                    'target_id' => $targetId,
                    'entity_kind' => $stale['entity_kind'] ?? 'node',
                ],
                'requires_approval' => true,
            ];
        }

        if ($this->aiAdvisor !== null && $recommendations !== []) {
            $recommendations = $this->aiAdvisor->advise($recommendations, $context);
        }

        usort($recommendations, static function (array $a, array $b): int {
            $order = ['high' => 0, 'medium' => 1, 'low' => 2];
            $pa = $order[$a['priority'] ?? 'low'] ?? 2;
            $pb = $order[$b['priority'] ?? 'low'] ?? 2;

            return $pa <=> $pb ?: (($b['confidence'] ?? 0) <=> ($a['confidence'] ?? 0));
        });

        return $recommendations;
    }

    private function makeId(string $prefix, string $seed): string
    {
        return sprintf('%s_%s', $prefix, substr(sha1($seed), 0, 12));
    }
}
