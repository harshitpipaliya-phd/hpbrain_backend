<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Support\Jwt;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBrainSchema;
use Tests\Support\BuildsConnectorFixture;
use Tests\TestCase;

/** Shared harness: in-memory Brain schema + an isolated SQLite "customer" database. */
abstract class ConnectorTestCase extends TestCase
{
    use BuildsBrainSchema;
    use BuildsConnectorFixture;

    protected const TENANT_A = '4';
    protected const TENANT_B = '5';

    protected \PDO $external;

    protected function setUp(): void
    {
        parent::setUp();

        // A throwaway application key: credentials are sealed with it in these tests.
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC']);
        $this->app->forgetInstance('encrypter');
        config(['brain.db_connector.allow_loopback' => false, 'brain.db_connector.allowed_cidrs' => [], 'brain.db_connector.allowed_hosts' => []]);

        // Throttling is exercised on its own; these tests hammer endpoints on purpose.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        $this->buildBrainSchema();
        $this->buildConnectorTables();
        $this->external = $this->buildExternalDatabase();
    }

    protected function tearDown(): void
    {
        $this->cleanupExternalDatabase();
        parent::tearDown();
    }

    protected function token(string $tenant = self::TENANT_A, string $role = 'tenant_admin'): string
    {
        return Jwt::issueAccess(['id' => 'user-'.$tenant, 'tenantId' => $tenant, 'role' => $role]);
    }

    protected function api(string $method, string $uri, array $data = [], string $tenant = self::TENANT_A, string $role = 'tenant_admin'): \Illuminate\Testing\TestResponse
    {
        return $this->withToken($this->token($tenant, $role))->json($method, '/api/v1/'.$uri, $data);
    }

    protected function createConnection(string $tenant = self::TENANT_A, ?string $name = null): string
    {
        $r = $this->api('POST', 'db-connections', $this->connectionPayload($name ?? 'ABC ERP'), $tenant);
        $r->assertStatus(201);

        return (string) $r->json('connection.id');
    }

    /** Discover → save mapping → preview → approve. Returns the connection id. */
    protected function approvedConnection(string $tenant = self::TENANT_A, ?array $mapping = null, string $name = 'ABC ERP'): string
    {
        $id = $this->createConnection($tenant, $name);
        $this->api('POST', "db-connections/{$id}/discover", [], $tenant)->assertOk();
        $save = $this->api('PUT', "db-connections/{$id}/mapping", ['mapping' => $mapping ?? $this->abcMapping()], $tenant);
        $save->assertOk();
        $this->assertTrue($save->json('validation.valid'), json_encode($save->json('validation.errors')));
        $preview = $this->api('POST', "db-connections/{$id}/preview", [], $tenant);
        $preview->assertOk();
        $this->assertTrue($preview->json('approvable'), json_encode($preview->json('errors')));
        $this->api('POST', "db-connections/{$id}/approve", ['confirm' => true, 'mapping_hash' => $preview->json('mapping_hash')], $tenant)->assertOk();

        return $id;
    }

    /** @return array<int, array<string, mixed>> */
    protected function records(string $tenant, ?string $like = null): array
    {
        $q = DB::table('hpbrain_operational_records')->where('tenant_id', $tenant);

        if ($like !== null) {
            $q->where('dataset', 'like', $like);
        }

        return $q->orderBy('natural_key')->get()->map(fn ($r) => (array) $r)->all();
    }
}
