<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use App\Domain\EnterpriseSystems\EnterpriseSystemHttpClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Group 4: Enterprise System Connectors (SAP OData, Odoo JSON-RPC, ServiceNow Table API).
 * Uses Http::fake and a faked DNS resolver in NetworkGuard — no real network calls.
 */
final class EnterpriseSystemsTest extends ConnectorTestCase
{
    private const SAP_SECRET = 'sap_secret_value_123';
    private const ODOO_KEY = 'odoo_api_key_456';
    private const SN_SECRET = 'sn_api_pass_789';

    /** @var \Closure(Request): mixed */
    private \Closure $upstream;

    /** @var array<string, array<int, string>> */
    private array $dns = [
        'sap.example.com' => ['93.184.216.34'],
        'odoo.example.com' => ['93.184.216.35'],
        'acme.service-now.com' => ['93.184.216.36'],
        'custom.sn.example.com' => ['93.184.216.37'],
        'internal.example.com' => ['10.1.2.3'],
        'loopback.example.com' => ['127.0.0.1'],
        'rebind.example.com' => ['93.184.216.34', '169.254.169.254'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('hpbrain_esys_connections')) {
            Schema::create('hpbrain_esys_connections', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('service', 24);
                $t->string('name', 150);
                $t->string('base_url', 500);
                $t->string('auth_type', 24)->default('basic');
                $t->string('auth_header_name', 100)->nullable();
                $t->string('username', 150)->nullable();
                $t->text('secret_encrypted')->nullable();
                $t->text('config_json')->nullable();
                $t->text('checkpoint_json')->nullable();
                $t->string('status', 24)->default('untested');
                $t->string('status_message', 500)->nullable();
                $t->dateTime('last_sync_at')->nullable();
                $t->string('last_sync_status', 24)->nullable();
                $t->string('last_sync_message', 500)->nullable();
                $t->integer('record_count')->default(0);
                $t->string('created_by', 64);
                $t->timestamp('created_date')->nullable();
                $t->timestamp('updated_date')->nullable();
                $t->unique(['tenant_id', 'service', 'name']);
            });

            Schema::create('hpbrain_esys_sync_runs', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('connection_id', 36);
                $t->string('service', 24);
                $t->string('trigger_type', 16)->default('manual');
                $t->string('status', 24)->default('queued');
                $t->integer('records_read')->default(0);
                $t->integer('records_imported')->default(0);
                $t->integer('records_updated')->default(0);
                $t->integer('records_skipped')->default(0);
                $t->integer('error_count')->default(0);
                $t->string('error_message', 1000)->nullable();
                $t->dateTime('started_at')->nullable();
                $t->dateTime('finished_at')->nullable();
                $t->integer('duration_ms')->nullable();
                $t->string('started_by', 64);
                $t->timestamp('created_date')->nullable();
            });
        }

        $this->app['config']->set('queue.default', 'sync');
        $this->app['config']->set('brain.enterprise_systems.allow_custom_servicenow_hosts', false);
        $this->app['config']->set('brain.enterprise_systems.max_pages', 50);
        $this->app['config']->set('brain.enterprise_systems.max_records_per_sync', 10000);
        $this->app->instance(NetworkGuard::class, new NetworkGuard(fn (string $h) => $this->dns[$h] ?? []));
        $this->upstream = fn () => Http::response(['value' => []]);
        Http::fake(['*' => fn (Request $r) => ($this->upstream)($r)]);
    }

    private function sapMetadataXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<edmx:Edmx Version="4.0" xmlns:edmx="http://docs.oasis-open.org/odata/ns/edmx">
  <edmx:DataServices>
    <Schema Namespace="API_SALES_ORDER_SRV" xmlns="http://docs.oasis-open.org/odata/ns/edm">
      <EntityType Name="SalesOrderType">
        <Key><PropertyRef Name="SalesOrder" /></Key>
        <Property Name="SalesOrder" Type="Edm.String" />
        <Property Name="TotalNetAmount" Type="Edm.Decimal" />
        <Property Name="LastChangeDateTime" Type="Edm.DateTimeOffset" />
        <Property Name="ApiPassword" Type="Edm.String" />
      </EntityType>
      <EntityContainer Name="Container">
        <EntitySet Name="A_SalesOrder" EntityType="API_SALES_ORDER_SRV.SalesOrderType" />
      </EntityContainer>
    </Schema>
  </edmx:DataServices>
</edmx:Edmx>
XML;
    }

    private function createSap(array $over = [], string $tenant = self::TENANT_A): string
    {
        $r = $this->api('POST', 'enterprise-systems/sap', $over + [
            'name' => 'SAP S4',
            'base_url' => 'https://sap.example.com/sap/opu/odata/sap/API_SALES_ORDER_SRV',
            'auth_type' => 'basic',
            'username' => 'sap_reader',
            'secret' => self::SAP_SECRET,
            'config' => ['entity_sets' => ['A_SalesOrder'], 'watermark' => 'LastChangeDateTime'],
        ], $tenant);
        $r->assertStatus(201);

        return (string) $r->json('connection.id');
    }

    private function createOdoo(array $over = [], string $tenant = self::TENANT_A): string
    {
        $r = $this->api('POST', 'enterprise-systems/odoo', $over + [
            'name' => 'Odoo Prod',
            'base_url' => 'https://odoo.example.com',
            'auth_type' => 'api_key',
            'username' => 'bot@odoo.example.com',
            'secret' => self::ODOO_KEY,
            'config' => ['database' => 'prod_db', 'models' => ['res.partner', 'hr.employee']],
        ], $tenant);
        $r->assertStatus(201);

        return (string) $r->json('connection.id');
    }

    private function createServiceNow(array $over = [], string $tenant = self::TENANT_A): string
    {
        $r = $this->api('POST', 'enterprise-systems/servicenow', $over + [
            'name' => 'ServiceNow ITSM',
            'base_url' => 'https://acme.service-now.com',
            'auth_type' => 'basic',
            'username' => 'eb_readonly',
            'secret' => self::SN_SECRET,
            'config' => ['tables' => ['incident', 'sys_user']],
        ], $tenant);
        $r->assertStatus(201);

        return (string) $r->json('connection.id');
    }

    public function test_auth_permission_unknown_service_and_migration_pending(): void
    {
        $this->json('GET', '/api/v1/enterprise-systems/sap')->assertStatus(401);
        $this->api('GET', 'enterprise-systems/sap', [], self::TENANT_A, 'member')->assertStatus(403);
        $this->api('GET', 'enterprise-systems/unknown')->assertStatus(404);

        Schema::dropIfExists('hpbrain_esys_sync_runs');
        Schema::dropIfExists('hpbrain_esys_connections');

        $this->api('GET', 'enterprise-systems/sap')
            ->assertStatus(409)
            ->assertJsonPath('error', 'migration_pending');
    }

    public function test_cross_tenant_isolation_and_secrets_never_returned(): void
    {
        $id = $this->createSap([], self::TENANT_A);

        $list = $this->api('GET', 'enterprise-systems/sap', [], self::TENANT_A)->assertOk();
        $raw = $list->getContent();
        $this->assertStringNotContainsString(self::SAP_SECRET, (string) $raw);
        $this->assertStringNotContainsString('secret_encrypted', (string) $raw);
        $this->assertTrue($list->json('connections.0.has_secret'));

        // Tenant B cannot see or touch Tenant A's connection
        $this->api('GET', 'enterprise-systems/sap', [], self::TENANT_B)->assertOk()->assertJsonCount(0, 'connections');
        $this->api('PUT', "enterprise-systems/sap/{$id}", ['name' => 'Hijack'], self::TENANT_B)->assertStatus(404);
        $this->api('DELETE', "enterprise-systems/sap/{$id}", [], self::TENANT_B)->assertStatus(404);
        $this->api('POST', "enterprise-systems/sap/{$id}/test", [], self::TENANT_B)->assertStatus(404);
        $this->api('GET', "enterprise-systems/sap/{$id}/discover", [], self::TENANT_B)->assertStatus(404);
        $this->api('POST', "enterprise-systems/sap/{$id}/sync", [], self::TENANT_B)->assertStatus(404);
    }

    public function test_url_ssrf_servicenow_host_redirect_and_size_guards(): void
    {
        // HTTP, userinfo, query string, and non-service-now.com rejected at validation
        $this->api('POST', 'enterprise-systems/sap', [
            'name' => 'Bad1', 'base_url' => 'http://sap.example.com', 'auth_type' => 'basic', 'username' => 'u', 'secret' => 'p', 'config' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['base_url']);

        $this->api('POST', 'enterprise-systems/sap', [
            'name' => 'Bad2', 'base_url' => 'https://u:p@sap.example.com', 'auth_type' => 'basic', 'username' => 'u', 'secret' => 'p', 'config' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['base_url']);

        $this->api('POST', 'enterprise-systems/servicenow', [
            'name' => 'BadSN', 'base_url' => 'https://evil.com', 'auth_type' => 'basic', 'username' => 'u', 'secret' => 'p', 'config' => ['tables' => ['incident']],
        ])->assertStatus(422)->assertJsonValidationErrors(['base_url']);

        // Allowlist enables custom ServiceNow host
        $this->app['config']->set('brain.enterprise_systems.allow_custom_servicenow_hosts', ['custom.sn.example.com']);
        $this->createServiceNow(['name' => 'CustomSN', 'base_url' => 'https://custom.sn.example.com']);

        // Private IP / loopback / DNS rebinding rejected by NetworkGuard during test/discover/sync
        foreach (['internal.example.com', 'loopback.example.com', 'rebind.example.com'] as $i => $host) {
            $id = $this->createSap(['name' => 'SSRF '.$i, 'base_url' => 'https://'.$host.'/odata']);
            $res = $this->api('POST', "enterprise-systems/sap/{$id}/test")->assertOk();
            $this->assertFalse($res->json('ok'));
            $this->assertContains($res->json('error'), ['host_private', 'host_blocked']);
        }

        // Redirect 302 rejected
        $id = $this->createSap(['name' => 'RedirectTest']);
        $this->upstream = fn () => Http::response('', 302, ['Location' => 'https://169.254.169.254/latest/meta-data']);
        $res = $this->api('POST', "enterprise-systems/sap/{$id}/test")->assertOk();
        $this->assertFalse($res->json('ok'));
        $this->assertSame('redirect_blocked', $res->json('error'));

        // Size cap > 5 MB rejected
        $this->app['config']->set('brain.enterprise_systems.max_response_bytes', 1024);
        $this->upstream = fn () => Http::response(str_repeat('A', 2048), 200);
        $res = $this->api('POST', "enterprise-systems/sap/{$id}/test")->assertOk();
        $this->assertFalse($res->json('ok'));
        $this->assertSame('response_too_large', $res->json('error'));
    }

    public function test_sap_xxe_rejection_metadata_discovery_sensitive_column_strip_and_delta_sync(): void
    {
        $id = $this->createSap();

        // XXE payload in $metadata must be rejected
        $this->upstream = fn () => Http::response(
            '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><edmx:Edmx Version="4.0"><DataServices><Schema><EntityContainer><EntitySet Name="&xxe;" EntityType="T"/></EntityContainer></Schema></DataServices></edmx:Edmx>',
            200,
            ['Content-Type' => 'application/xml'],
        );
        $this->api('GET', "enterprise-systems/sap/{$id}/discover")->assertStatus(502)->assertJsonPath('error', 'sap_xxe_rejected');

        // Valid $metadata discovery filters sensitive ApiPassword property
        $this->upstream = fn (Request $r) => str_contains($r->url(), '$metadata')
            ? Http::response($this->sapMetadataXml(), 200, ['Content-Type' => 'application/xml'])
            : Http::response(['value' => []]);

        $disc = $this->api('GET', "enterprise-systems/sap/{$id}/discover")->assertOk();
        $disc->assertJsonPath('odata_version', 'v4');
        $disc->assertJsonPath('entity_sets.0.name', 'A_SalesOrder');
        $props = array_column($disc->json('entity_sets.0.properties'), 'name');
        $this->assertContains('SalesOrder', $props);
        $this->assertNotContains('ApiPassword', $props);

        // Two-page sync with sensitive column stripping + delta $filter on second sync
        $this->app['config']->set('brain.enterprise_systems.page_size', 2);
        $calls = [];
        $this->upstream = function (Request $r) use (&$calls) {
            $calls[] = $r->url();
            if (str_contains($r->url(), '$filter')) {
                return Http::response([
                    'value' => [
                        ['SalesOrder' => 'SO-2', 'TotalNetAmount' => '150.00', 'LastChangeDateTime' => '2026-02-02T12:00:00Z', 'secret_token' => 'BAD'],
                        ['SalesOrder' => 'SO-3', 'TotalNetAmount' => '300.00', 'LastChangeDateTime' => '2026-02-03T12:00:00Z'],
                    ],
                ]);
            }
            if (str_contains($r->url(), '%24skip=2') || str_contains($r->url(), '$skip=2')) {
                return Http::response(['value' => [
                    ['SalesOrder' => 'SO-3', 'TotalNetAmount' => '250.00', 'LastChangeDateTime' => '2026-02-02T10:00:00Z'],
                ]]);
            }
            return Http::response(['value' => [
                ['SalesOrder' => 'SO-1', 'TotalNetAmount' => '100.00', 'LastChangeDateTime' => '2026-02-01T10:00:00Z', 'password_hash' => 'leak'],
                ['SalesOrder' => 'SO-2', 'TotalNetAmount' => '120.00', 'LastChangeDateTime' => '2026-02-02T09:00:00Z', 'api_key' => 'leak2'],
            ]]);
        };

        $this->api('POST', "enterprise-systems/sap/{$id}/sync")->assertStatus(202);
        $recs = $this->records(self::TENANT_A, "esys_sap_{$id}");
        $this->assertCount(3, $recs);
        foreach ($recs as $rec) {
            $this->assertStringNotContainsString('password_hash', (string) $rec['payload']);
            $this->assertStringNotContainsString('api_key', (string) $rec['payload']);
        }

        // Second sync uses $filter watermark and upserts SO-2 without duplicating
        $this->api('POST', "enterprise-systems/sap/{$id}/sync")->assertStatus(202);
        $this->assertTrue(collect($calls)->contains(fn (string $u) => str_contains($u, '%24filter') || str_contains($u, '$filter')));
        $recs2 = $this->records(self::TENANT_A, "esys_sap_{$id}");
        $this->assertCount(3, $recs2);
    }

    public function test_odoo_allowlist_hr_restrictions_readonly_rpc_and_incremental_sync(): void
    {
        // Disallowed Odoo model rejected
        $this->api('POST', 'enterprise-systems/odoo', [
            'name' => 'BadOdoo', 'base_url' => 'https://odoo.example.com', 'auth_type' => 'api_key', 'username' => 'u', 'secret' => 'k',
            'config' => ['database' => 'db', 'models' => ['res.users']],
        ])->assertStatus(422)->assertJsonValidationErrors(['config.models']);

        // Read-only RPC guard rejects write methods
        $client = new EnterpriseSystemHttpClient(new NetworkGuard(fn (string $h) => $this->dns[$h] ?? []));
        try {
            $client->postOdooJsonRpc('https://odoo.example.com', [
                'jsonrpc' => '2.0',
                'params' => ['service' => 'object', 'method' => 'execute_kw', 'args' => ['db', 1, 'k', 'res.partner', 'unlink', [[1]]]],
            ]);
            $this->fail('Expected ConnectorException for non-read Odoo RPC method.');
        } catch (ConnectorException $e) {
            $this->assertSame('readonly_violation', $e->errorCode);

            // Continue test after verifying readonly guard
            $id = $this->createOdoo();
            $rpcPayloads = [];
            $this->upstream = function (Request $r) use (&$rpcPayloads) {
                $body = json_decode($r->body(), true);
                $rpcPayloads[] = $body;
                $method = $body['params']['method'] ?? '';
                if ($method === 'authenticate') {
                    return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => 7]);
                }
                $model = $body['params']['args'][3] ?? '';
                if ($model === 'res.partner') {
                    return Http::response(['jsonrpc' => '2.0', 'id' => 2, 'result' => [
                        ['id' => 10, 'name' => 'Acme Corp', 'email' => 'hi@acme.test', 'write_date' => '2026-03-01 10:00:00'],
                    ]]);
                }
                if ($model === 'hr.employee') {
                    return Http::response(['jsonrpc' => '2.0', 'id' => 2, 'result' => [
                        ['id' => 20, 'name' => 'Jane Doe', 'department_id' => [3, 'Engineering'], 'job_title' => 'Staff Engineer', 'salary' => 999999, 'bank_account_id' => 'IBAN123', 'write_date' => '2026-03-01 11:00:00'],
                    ]]);
                }
                return Http::response(['jsonrpc' => '2.0', 'id' => 2, 'result' => []]);
            };

            $this->api('POST', "enterprise-systems/odoo/{$id}/sync")->assertStatus(202);
            $recs = $this->records(self::TENANT_A, "esys_odoo_{$id}");
            $this->assertCount(2, $recs);

            $hrPayload = json_decode((string) $recs[0]['payload'], true);
            $this->assertSame('Engineering', $hrPayload['department_id']);
            $this->assertArrayNotHasKey('salary', $hrPayload);
            $this->assertArrayNotHasKey('bank_account_id', $hrPayload);

            // Second sync sends write_date domain
            $this->api('POST', "enterprise-systems/odoo/{$id}/sync")->assertStatus(202);
            $hasDomain = collect($rpcPayloads)->contains(fn ($p) => (($p['params']['args'][5][0][0][0] ?? null) === 'write_date'));
            $this->assertTrue($hasDomain);

            return;
        }
    }

    public function test_servicenow_table_allowlist_sys_user_fields_and_incremental_query(): void
    {
        $this->api('POST', 'enterprise-systems/servicenow', [
            'name' => 'BadSNTable', 'base_url' => 'https://acme.service-now.com', 'auth_type' => 'basic', 'username' => 'u', 'secret' => 'p',
            'config' => ['tables' => ['sys_user_has_role']],
        ])->assertStatus(422)->assertJsonValidationErrors(['config.tables']);

        $id = $this->createServiceNow();
        $urls = [];
        $this->upstream = function (Request $r) use (&$urls) {
            $urls[] = $r->url();
            if (str_contains($r->url(), '/api/now/table/incident')) {
                return Http::response(['result' => [
                    ['sys_id' => 'inc1', 'number' => 'INC001', 'short_description' => 'DB down', 'state' => 'Open', 'sys_updated_on' => '2026-04-01 08:00:00'],
                ]]);
            }
            if (str_contains($r->url(), '/api/now/table/sys_user')) {
                return Http::response(['result' => [
                    ['sys_id' => 'usr1', 'name' => 'Alice', 'department' => ['display_value' => 'IT'], 'title' => 'SRE', 'user_password' => 'secret', 'sys_updated_on' => '2026-04-01 09:00:00'],
                ]]);
            }
            return Http::response(['result' => []]);
        };

        $this->api('POST', "enterprise-systems/servicenow/{$id}/sync")->assertStatus(202);
        $recs = $this->records(self::TENANT_A, "esys_servicenow_{$id}");
        $this->assertCount(2, $recs);

        $userRec = collect($recs)->first(fn ($r) => str_contains((string) $r['natural_key'], 'sys_user'));
        $userPayload = json_decode((string) $userRec['payload'], true);
        $this->assertSame('IT', $userPayload['department']);
        $this->assertArrayNotHasKey('user_password', $userPayload);

        // Second sync uses sys_updated_on>checkpoint
        $this->api('POST', "enterprise-systems/servicenow/{$id}/sync")->assertStatus(202);
        $this->assertTrue(collect($urls)->contains(fn (string $u) => str_contains($u, 'sys_updated_on%3E') || str_contains($u, 'sys_updated_on>')));
    }

    public function test_429_sleeper_and_sync_lock_and_cap_truncation(): void
    {
        $slept = [];
        $http = new EnterpriseSystemHttpClient(
            new NetworkGuard(fn (string $h) => $this->dns[$h] ?? []),
            static function (int $seconds) use (&$slept): void {
                $slept[] = $seconds;
            },
        );
        $attempts = 0;
        $this->upstream = function () use (&$attempts) {
            $attempts++;
            if ($attempts === 1) {
                return Http::response([], 429, ['Retry-After' => '3']);
            }
            return Http::response(['result' => [['sys_id' => '1']]]);
        };

        $res = $http->get('servicenow', 'https://acme.service-now.com', '/api/now/table/incident');
        $this->assertSame(200, $res['status']);
        $this->assertSame([3], $slept);

        // Atomic sync lock: active sync returns 409; stale (> 30 min) is reclaimable
        $id = $this->createServiceNow(['name' => 'LockTest']);
        DB::table('hpbrain_esys_connections')->where('id', $id)->update([
            'last_sync_status' => 'running',
            'updated_date' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->api('POST', "enterprise-systems/servicenow/{$id}/sync")->assertStatus(409)->assertJsonPath('error', 'sync_active');

        DB::table('hpbrain_esys_connections')->where('id', $id)->update([
            'updated_date' => gmdate('Y-m-d H:i:s', time() - 2000),
        ]);
        $this->upstream = fn () => Http::response(['result' => [
            ['sys_id' => 'inc99', 'number' => 'INC099', 'short_description' => 'Cap test', 'sys_updated_on' => '2026-05-01 00:00:00'],
        ]]);
        $this->app['config']->set('brain.enterprise_systems.max_pages', 1);
        $this->api('POST', "enterprise-systems/servicenow/{$id}/sync")->assertStatus(202);

        // Truncated by max_pages=1 -> checkpoint must NOT advance
        $row = (array) DB::table('hpbrain_esys_connections')->where('id', $id)->first();
        $this->assertNull($row['checkpoint_json']);
    }
}
