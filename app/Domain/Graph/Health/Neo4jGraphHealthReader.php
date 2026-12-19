<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

use App\Domain\Graph\GraphVocabulary;
use App\Domain\Graph\Neo4jClientFactory;
use InvalidArgumentException;
use Laudis\Neo4j\Contracts\ClientInterface;
use Throwable;

/**
 * Bounded, read-only Neo4j health reader.
 *
 * Enforces strict tenantId isolation on both source and target nodes,
 * deterministic pagination, and explicit scan_status reporting without
 * silent fallback to MySQL GraphProjection.
 */
final class Neo4jGraphHealthReader
{
    public const MAX_SCAN_LIMIT = 2000;

    /**
     * Product-to-label mapping grounded in GraphVocabulary::LABEL_FAMILY.
     *
     * @var array<string, array<int, string>>
     */
    private const PRODUCT_LABELS = [
        'EB' => ['Organization', 'Department', 'Person', 'Capability', 'Risk', 'Policy', 'Role'],
        'K-12' => ['Student', 'Standard', 'Subject', 'Dataset', 'Learning', 'Outcome'],
        'G2G' => ['Organization', 'Capability', 'KnowledgeAsset', 'Case', 'Recommendation'],
    ];

    public function __construct(
        private readonly ?ClientInterface $neo4jClient = null,
        private readonly ?Neo4jClientFactory $clientFactory = null,
    ) {}

    /**
     * Fetch a bounded, tenant-scoped graph snapshot from Neo4j.
     *
     * @param  array<string, mixed>  $options
     * @return array{
     *     source: string,
     *     neo4j_available: bool,
     *     scan_status: string,
     *     nodes: array<int, array<string, mixed>>,
     *     edges: array<int, array<string, mixed>>,
     *     pagination: array{offset: int, limit: int, has_more: bool},
     *     error?: string
     * }
     */
    public function fetchSnapshot(string $tenantId, array $options = []): array
    {
        $offset = max(0, (int) ($options['offset'] ?? 0));
        $limit = max(1, min(self::MAX_SCAN_LIMIT, (int) ($options['limit'] ?? 500)));
        $product = isset($options['product']) && is_string($options['product']) && $options['product'] !== ''
            ? $options['product']
            : null;

        if ($product !== null && ! isset(self::PRODUCT_LABELS[$product])) {
            throw new InvalidArgumentException(sprintf('Unsupported product "%s". Expected one of: EB, K-12, G2G.', $product));
        }

        $client = $this->neo4jClient ?? $this->clientFactory?->forProduct($product);

        if ($client === null) {
            return [
                'source' => 'neo4j',
                'neo4j_available' => false,
                'scan_status' => 'unavailable',
                'nodes' => [],
                'edges' => [],
                'pagination' => ['offset' => $offset, 'limit' => $limit, 'has_more' => false],
            ];
        }

        $allowedLabels = $product !== null
            ? self::PRODUCT_LABELS[$product]
            : array_keys(GraphVocabulary::LABEL_FAMILY);

        try {
            $nodeCypher = <<<'CYPHER'
            MATCH (n {tenantId: $tenantId})
            WHERE any(lbl IN labels(n) WHERE lbl IN $allowedLabels)
            RETURN n.id AS id,
                   labels(n)[0] AS label,
                   coalesce(n.name, n.title, n.id) AS name,
                   n.product AS product,
                   n.confidence AS confidence,
                   n.updated_at AS updated_at,
                   n.verified_at AS verified_at,
                   n.evidence AS evidence,
                   n.source_document_id AS source_document_id
            ORDER BY n.id ASC
            SKIP $offset
            LIMIT $fetchLimit
            CYPHER;

            $nodeResult = $client->run($nodeCypher, [
                'tenantId' => $tenantId,
                'allowedLabels' => $allowedLabels,
                'offset' => $offset,
                'fetchLimit' => $limit + 1,
            ]);

            $nodes = [];
            $hasMore = false;
            foreach ($nodeResult as $record) {
                if (count($nodes) >= $limit) {
                    $hasMore = true;
                    break;
                }
                $label = (string) $record->get('label');
                $nodes[] = [
                    'id' => (string) $record->get('id'),
                    'label' => $label,
                    'name' => (string) $record->get('name'),
                    'product' => (string) ($record->get('product') ?: ($product ?? $this->inferProductFromLabel($label))),
                    'confidence' => $record->get('confidence'),
                    'updated_at' => $record->get('updated_at'),
                    'verified_at' => $record->get('verified_at'),
                    'evidence' => $record->get('evidence'),
                    'source_document_id' => $record->get('source_document_id'),
                ];
            }

            $nodeIds = array_values(array_map(static fn (array $n): string => $n['id'], $nodes));
            $edges = [];

            if ($nodeIds !== []) {
                $edgeCypher = <<<'CYPHER'
                MATCH (a {tenantId: $tenantId})-[r]->(b {tenantId: $tenantId})
                WHERE a.id IN $nodeIds
                  AND b.id IN $nodeIds
                  AND any(lbl IN labels(a) WHERE lbl IN $allowedLabels)
                  AND any(lbl IN labels(b) WHERE lbl IN $allowedLabels)
                RETURN a.id AS source_id,
                       b.id AS target_id,
                       type(r) AS type,
                       r.confidence AS confidence,
                       r.valid_to AS valid_to,
                       r.provenance AS provenance
                ORDER BY a.id ASC, b.id ASC, type(r) ASC
                LIMIT $edgeLimit
                CYPHER;

                $edgeResult = $client->run($edgeCypher, [
                    'tenantId' => $tenantId,
                    'nodeIds' => $nodeIds,
                    'allowedLabels' => $allowedLabels,
                    'edgeLimit' => self::MAX_SCAN_LIMIT,
                ]);

                foreach ($edgeResult as $record) {
                    $edges[] = [
                        'source_id' => (string) $record->get('source_id'),
                        'target_id' => (string) $record->get('target_id'),
                        'type' => (string) $record->get('type'),
                        'product' => $product ?? 'default',
                        'confidence' => $record->get('confidence'),
                        'valid_to' => $record->get('valid_to'),
                        'provenance' => $record->get('provenance'),
                    ];
                }
            }

            $scanStatus = $nodes === []
                ? 'empty'
                : ($hasMore ? 'partial' : 'complete');

            return [
                'source' => 'neo4j',
                'neo4j_available' => true,
                'scan_status' => $scanStatus,
                'nodes' => $nodes,
                'edges' => $edges,
                'pagination' => [
                    'offset' => $offset,
                    'limit' => $limit,
                    'has_more' => $hasMore,
                ],
            ];
        } catch (Throwable $e) {
            return [
                'source' => 'neo4j',
                'neo4j_available' => false,
                'scan_status' => 'unavailable',
                'nodes' => [],
                'edges' => [],
                'pagination' => ['offset' => $offset, 'limit' => $limit, 'has_more' => false],
                'error' => $e->getMessage(),
            ];
        }
    }

    private function inferProductFromLabel(string $label): string
    {
        foreach (self::PRODUCT_LABELS as $product => $labels) {
            if (in_array($label, $labels, true)) {
                return $product;
            }
        }

        return 'default';
    }
}
