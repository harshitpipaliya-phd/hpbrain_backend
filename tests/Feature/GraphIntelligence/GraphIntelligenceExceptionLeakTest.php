<?php

declare(strict_types=1);

namespace Tests\Feature\GraphIntelligence;

use App\Domain\Graph\GraphQueryPort;
use App\Support\Jwt;
use RuntimeException;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Regression test for a real bug found during the 2026-12 production-readiness
 * audit: GraphIntelligenceController::degraded() used to put $e->getMessage()
 * straight into the `reason` field of a 200 response for `graph.search`/
 * `graph.traverse` on a graph-store outage — the same class of leak
 * G2G's GraphModuleBrowser had (fixed in this same feature, see that
 * repo's GraphModuleBrowserSearchSafetyTest). A Neo4j driver exception can
 * legitimately carry the Bolt URI and connection detail, so this proves the
 * fix: the real message is logged server-side only, never in the response.
 *
 * Binds a throwing GraphQueryPort double the same way
 * tests/Feature/SharedContext/ContextAssemblerTest.php already does —
 * swaps the implementation for this test only, no real Neo4j/MySQL graph
 * read happens.
 */
final class GraphIntelligenceExceptionLeakTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-graph-intel-leak';

    private const SENSITIVE_MESSAGE = 'Connection refused to bolt://neo4j:S3cr3t-Pa55w0rd@db-internal-7.eb.local:7687';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();

        $this->app->bind(GraphQueryPort::class, fn () => new class implements GraphQueryPort {
            public function overview(string $tenant, int $depth = 1, array $include = []): array
            {
                throw new RuntimeException(GraphIntelligenceExceptionLeakTest::SENSITIVE_MESSAGE);
            }

            public function expand(string $tenant, string $label, string $id, array $include = [], int $offset = 0): array
            {
                throw new RuntimeException(GraphIntelligenceExceptionLeakTest::SENSITIVE_MESSAGE);
            }

            public function detail(string $tenant, string $label, string $id): ?array
            {
                throw new RuntimeException(GraphIntelligenceExceptionLeakTest::SENSITIVE_MESSAGE);
            }

            public function search(string $tenant, string $term, array $labels = []): array
            {
                throw new RuntimeException(GraphIntelligenceExceptionLeakTest::SENSITIVE_MESSAGE);
            }

            public function summary(string $tenant): array
            {
                throw new RuntimeException(GraphIntelligenceExceptionLeakTest::SENSITIVE_MESSAGE);
            }

            public function reasoningTrail(string $tenant, string $label, string $id): array
            {
                throw new RuntimeException(GraphIntelligenceExceptionLeakTest::SENSITIVE_MESSAGE);
            }

            public function path(string $tenant, string $fromLabel, string $fromId, string $toLabel, string $toId, int $maxHops = 4): array
            {
                throw new RuntimeException(GraphIntelligenceExceptionLeakTest::SENSITIVE_MESSAGE);
            }

            public function source(): string
            {
                return 'neo4j';
            }
        });
    }

    /** @return array<string, string> */
    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-admin-1', 'tenantId' => self::TENANT, 'role' => 'admin',
        ])];
    }

    public function test_graph_search_never_leaks_the_raw_exception_message_on_a_graph_store_outage(): void
    {
        $response = $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/search', ['term' => 'Fee Shortfall']);

        $response->assertOk()->assertJsonPath('success', true);

        $body = $response->getContent();
        self::assertStringNotContainsString('S3cr3t-Pa55w0rd', $body);
        self::assertStringNotContainsString('bolt://', $body);
        self::assertStringNotContainsString(self::SENSITIVE_MESSAGE, $body);

        $data = $response->json('data');
        self::assertFalse($data['available']);
        self::assertSame('graph_unavailable', $data['reason']);
    }

    public function test_graph_traverse_never_leaks_the_raw_exception_message_on_a_graph_store_outage(): void
    {
        $response = $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/traverse', [
                'from' => ['label' => 'Organization', 'id' => self::TENANT],
            ]);

        $response->assertOk()->assertJsonPath('success', true);

        $body = $response->getContent();
        self::assertStringNotContainsString('S3cr3t-Pa55w0rd', $body);
        self::assertStringNotContainsString('bolt://', $body);
        self::assertStringNotContainsString(self::SENSITIVE_MESSAGE, $body);

        $data = $response->json('data');
        self::assertFalse($data['available']);
        self::assertSame('graph_unavailable', $data['reason']);
    }
}
