<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Jwt;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Phase 3 Centralized KG — two requirements verified end-to-end over real
 * HTTP, against this installation's actual default (graph.driver=mysql):
 *
 *   1. Every graph response says which store answered it (`source`), so a
 *      caller can never mistake a MySQL-backed result for a Neo4j one.
 *   2. Path-finding on the MySQL side is an honest "not supported" — never a
 *      relational approximation dressed up as graph traversal (see
 *      GraphProjection::path()'s own docblock for why).
 */
final class GraphPathAndSourceTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-graph-path';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-1', 'tenantId' => self::TENANT, 'role' => 'admin',
        ])];
    }

    public function test_graph_summary_identifies_mysql_as_its_source(): void
    {
        $this->withHeaders($this->auth())
            ->getJson('/api/v1/graph/'.self::TENANT.'/summary')
            ->assertOk()
            ->assertJsonPath('source', 'mysql');
    }

    public function test_path_requires_all_four_endpoints(): void
    {
        $this->withHeaders($this->auth())
            ->getJson('/api/v1/graph/'.self::TENANT.'/path?fromLabel=Signal&fromId=s1')
            ->assertStatus(422)
            ->assertJson(['error' => 'from_and_to_required']);
    }

    public function test_path_on_mysql_is_an_honest_not_supported_not_a_fake_route(): void
    {
        $body = $this->withHeaders($this->auth())
            ->getJson('/api/v1/graph/'.self::TENANT.'/path?fromLabel=Signal&fromId=s1&toLabel=Case&toId=c1')
            ->assertOk()
            ->json();

        self::assertFalse($body['found']);
        self::assertFalse($body['supported']);
        self::assertSame('mysql', $body['source']);
        self::assertSame([], $body['nodes']);
    }
}
