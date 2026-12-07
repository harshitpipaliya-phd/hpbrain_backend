<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Jwt;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * The Neo4j health check must report what is actually true, not a hardcoded
 * "deferred by ADR-008" string — this installation can genuinely have
 * graph.neo4j.uri provisioned, and an operator relying on this endpoint to
 * decide whether the sync pipeline is trustworthy deserves a real answer.
 */
final class ObservabilityNeo4jHealthTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-observability';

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

    private function seedOutboxRow(string $status): void
    {
        $id = Uuid::uuid4()->toString();

        DB::table('hpbrain_kg_graph_outbox')->insert([
            'id'              => $id,
            'tenant_id'       => self::TENANT,
            'kind'            => 'node',
            'label'           => 'Signal',
            'entity_id'       => Uuid::uuid4()->toString(),
            'properties'      => json_encode([]),
            'idempotency_key' => md5($id),
            'status'          => $status,
            'attempts'        => 0,
            'created_date'    => now()->format('Y-m-d H:i:s'),
            'updated_date'    => now()->format('Y-m-d H:i:s'),
        ]);
    }

    public function test_reports_not_configured_honestly_when_no_uri_is_set(): void
    {
        config(['graph.neo4j.uri' => '']);
        $this->seedOutboxRow('PENDING');
        $this->seedOutboxRow('SENT');

        $body = $this->withHeaders($this->auth())
            ->getJson('/api/v1/observability/health/neo4j')
            ->assertOk()
            ->json();

        self::assertSame('not_configured', $body['status']);
        self::assertSame(1, $body['details']['sync']['pending']);
        self::assertSame(1, $body['details']['sync']['sent']);
    }

    public function test_reports_unhealthy_with_a_real_error_when_configured_but_unreachable(): void
    {
        config(['graph.neo4j.uri' => 'bolt://127.0.0.1:1']);

        $body = $this->withHeaders($this->auth())
            ->getJson('/api/v1/observability/health/neo4j')
            ->assertOk()
            ->json();

        self::assertSame('unhealthy', $body['status']);
        self::assertArrayHasKey('error', $body['details']);
    }

    public function test_overall_health_stays_healthy_when_neo4j_is_merely_not_configured(): void
    {
        config(['graph.neo4j.uri' => '']);

        $this->withHeaders($this->auth())
            ->getJson('/api/v1/observability/health')
            ->assertOk()
            ->assertJsonPath('status', 'healthy')
            ->assertJsonPath('checks.neo4j.status', 'not_configured');
    }

    public function test_overall_health_turns_unhealthy_when_neo4j_is_configured_but_broken(): void
    {
        config(['graph.neo4j.uri' => 'bolt://127.0.0.1:1']);

        $this->withHeaders($this->auth())
            ->getJson('/api/v1/observability/health')
            ->assertOk()
            ->assertJsonPath('status', 'unhealthy')
            ->assertJsonPath('checks.neo4j.status', 'unhealthy');
    }
}
