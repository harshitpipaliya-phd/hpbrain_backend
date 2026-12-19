<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\Analytics\GraphAnalyticsService;
use App\Domain\Graph\Analytics\RelationshipDiscoveryService;
use Laudis\Neo4j\Contracts\ClientInterface;
use Tests\TestCase;
use Throwable;

final class GraphAnalyticsNeo4jIntegrationTest extends TestCase
{
    public function test_live_neo4j_discovery_and_analytics_read_only(): void
    {
        try {
            $client = $this->app->make(ClientInterface::class);
            $client->run('RETURN 1 AS ok');
        } catch (Throwable $e) {
            $this->markTestSkipped('BLOCKED: Live Neo4j Bolt endpoint unreachable: ' . $e->getMessage());
        }

        $discovery = $this->app->make(RelationshipDiscoveryService::class);
        $analytics = $this->app->make(GraphAnalyticsService::class);

        $indirect = $discovery->discoverIndirectRelationships('test-tenant', 'Person', 5);
        $centrality = $analytics->degreeCentrality('test-tenant', 'Person', 5);

        $this->assertIsArray($indirect);
        $this->assertIsArray($centrality);
    }
}
