<?php

declare(strict_types=1);

namespace App\Domain\Graph\Sync;

use App\Domain\Graph\GraphUnavailableException;
use App\Domain\Graph\GraphVocabulary;
use InvalidArgumentException;
use Laudis\Neo4j\Authentication\Authenticate;
use Laudis\Neo4j\ClientBuilder;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\ParameterHelper;

/**
 * THE WRITE SIDE Neo4jGraphAdapter DELIBERATELY DOES NOT HAVE.
 *
 * GraphQueryPort — and both of its implementations, GraphProjection and
 * Neo4jGraphAdapter — are read-only by design (both classes' own docblocks
 * say so). GraphDrain needs something that can actually MERGE a node or
 * relationship into Neo4j, which is a different contract from "answer a
 * graph read", so it gets its own class rather than growing a write method
 * onto a port built to not have one.
 *
 * SAME LAZY-CLIENT, SAME VOCABULARY GUARD, SAME TENANT-SCOPING DISCIPLINE AS
 * Neo4jGraphAdapter — deliberately duplicated rather than shared, so this
 * class can be read, reviewed and tested on its own without touching the
 * already-tested read adapter.
 *
 * LABEL/TYPE ARE RE-VALIDATED HERE, NOT TRUSTED FROM THE CALLER.
 * GraphOutbox already validates against GraphVocabulary before a fact is
 * queued, but Cypher gives no way to parameterize a label or relationship
 * type — they are interpolated into the query string — so this class checks
 * again immediately before interpolating. Trust does not cross a class
 * boundary for the one kind of injection parameterization cannot prevent.
 *
 * NEVER CALLED UNLESS BOTH GATES ARE OPEN. GraphDrain only constructs this
 * class when config('graph.driver') === 'neo4j' AND
 * config('graph.sync.writes_enabled') is true — this class itself does not
 * re-check those flags, the same division of responsibility
 * Neo4jGraphAdapter already has with IntelligenceServiceProvider's driver
 * switch.
 */
final class Neo4jWriter
{
    private ?ClientInterface $builtClient = null;

    public function __construct(private readonly ?ClientInterface $injectedClient = null)
    {
    }

    /**
     * @param  array<string, mixed>  $properties  scalar, display-safe — same contract
     *         GraphBuilder::node() documents, never a row dump
     * @return bool  true if the node was merged
     */
    public function mergeNode(string $tenant, string $label, string $id, array $properties): bool
    {
        $this->assertKnownLabel($label);

        $rows = $this->client()->run(
            "MERGE (n:{$label} {tenantId: \$tenant, id: \$id}) SET n += \$properties RETURN n",
            ['tenant' => $tenant, 'id' => $id, 'properties' => ParameterHelper::asMap($this->scalarOnly($properties))],
        )->list();

        return $rows !== [];
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return bool  true only if BOTH endpoints already existed and the
     *         relationship was merged; false means at least one endpoint is
     *         not in the graph yet — GraphDrain re-queues the row for a
     *         later pass rather than treating that as an error.
     */
    public function mergeRelationship(
        string $tenant,
        string $type,
        string $fromLabel,
        string $fromId,
        string $toLabel,
        string $toId,
        array $properties,
    ): bool {
        $this->assertKnownLabel($fromLabel);
        $this->assertKnownLabel($toLabel);

        if (! array_key_exists($type, GraphVocabulary::RELATIONSHIPS)) {
            throw new InvalidArgumentException("Neo4jWriter::mergeRelationship() given unknown type \"{$type}\".");
        }

        $rows = $this->client()->run(
            "MATCH (a:{$fromLabel} {tenantId: \$tenant, id: \$fromId}), (b:{$toLabel} {tenantId: \$tenant, id: \$toId}) "
            ."MERGE (a)-[r:{$type}]->(b) SET r += \$properties RETURN r",
            ['tenant' => $tenant, 'fromId' => $fromId, 'toId' => $toId, 'properties' => ParameterHelper::asMap($this->scalarOnly($properties))],
        )->list();

        return $rows !== [];
    }

    /**
     * Self-Evolving KG relationship-ingest rollback — there was no delete
     * counterpart to mergeRelationship() in this class before this method:
     * GraphDrain's outbox only ever dispatches 'node'/'relationship' MERGE
     * events, never a delete. Added for the same reason
     * RelationshipRecommendationGovernanceService's rollback needs a real
     * retraction, not just a status flip — mirrors mergeRelationship()'s
     * exact label/type validation and tenant-scoped MATCH.
     *
     * @return bool  true if a matching relationship existed and was deleted
     */
    public function deleteRelationship(
        string $tenant,
        string $type,
        string $fromLabel,
        string $fromId,
        string $toLabel,
        string $toId,
    ): bool {
        $this->assertKnownLabel($fromLabel);
        $this->assertKnownLabel($toLabel);

        if (! array_key_exists($type, GraphVocabulary::RELATIONSHIPS)) {
            throw new InvalidArgumentException("Neo4jWriter::deleteRelationship() given unknown type \"{$type}\".");
        }

        $rows = $this->client()->run(
            "MATCH (a:{$fromLabel} {tenantId: \$tenant, id: \$fromId})-[r:{$type}]->(b:{$toLabel} {tenantId: \$tenant, id: \$toId}) "
            .'DELETE r RETURN count(r) AS deleted',
            ['tenant' => $tenant, 'fromId' => $fromId, 'toId' => $toId],
        )->list();

        return $rows !== [] && (int) $rows[0]->get('deleted') > 0;
    }

    /**
     * Which of $ids already exist as a $label node for this tenant —
     * graph:reconcile's own building block, not used by the drain path.
     *
     * @param  array<int, string>  $ids
     * @return array<int, string>
     */
    public function existingIds(string $tenant, string $label, array $ids): array
    {
        $this->assertKnownLabel($label);

        if ($ids === []) {
            return [];
        }

        $rows = $this->client()->run(
            "MATCH (n:{$label} {tenantId: \$tenant}) WHERE n.id IN \$ids RETURN n.id AS id",
            ['tenant' => $tenant, 'ids' => $ids],
        )->list();

        return array_map(static fn ($row): string => (string) $row->get('id'), $rows);
    }

    private function assertKnownLabel(string $label): void
    {
        if (! GraphVocabulary::isKnownLabel($label)) {
            throw new InvalidArgumentException("Neo4jWriter given unknown label \"{$label}\".");
        }
    }

    /** @param array<string, mixed> $properties */
    private function scalarOnly(array $properties): array
    {
        return array_filter($properties, static fn ($v): bool => is_scalar($v) || $v === null);
    }

    private function client(): ClientInterface
    {
        return $this->injectedClient ?? ($this->builtClient ??= $this->buildClient());
    }

    private function buildClient(): ClientInterface
    {
        $uri = (string) config('graph.neo4j.uri', '');

        if ($uri === '') {
            throw new GraphUnavailableException(
                'Neo4jWriter has no graph.neo4j.uri configured. GraphDrain only builds this '
                .'class when graph.driver=neo4j and graph.sync.writes_enabled are both set '
                .'(config/graph.php) — reaching this means one of those flipped without '
                .'NEO4J_URI also being provisioned.',
            );
        }

        return ClientBuilder::create()
            ->withDriver('neo4j', $uri, Authenticate::basic(
                (string) config('graph.neo4j.username', ''),
                (string) config('graph.neo4j.password', ''),
            ))
            ->build();
    }
}
