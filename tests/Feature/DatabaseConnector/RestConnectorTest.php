<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\DatabaseConnector\NetworkGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/** Generic REST connector + inbound webhook. Http::fake only and a faked DNS resolver: no network, no real host. */
final class RestConnectorTest extends ConnectorTestCase
{
    private const SECRET = 'sk_live_SUPERSECRET_value_123';

    /** @var \Closure(Request): mixed */
    private \Closure $upstream;

    /** @var array<string, array<int, string>> */
    private array $dns = [
        'api.example.com' => ['93.184.216.34'],
        'internal.example.com' => ['10.1.2.3'],
        'rebind.example.com' => ['93.184.216.34', '169.254.169.254'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('hpbrain_rest_connections')) {
            Schema::create('hpbrain_rest_connections', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('name', 150);
                $t->string('base_url', 500);
                $t->string('auth_type', 20)->default('none');
                $t->text('auth_secret_encrypted')->nullable();
                $t->string('auth_header_name', 100)->nullable();
                $t->string('request_path', 500)->default('/');
                $t->text('query_params_json')->nullable();
                $t->string('records_path', 200)->default('');
                $t->string('id_field', 100);
                $t->string('updated_field', 100)->nullable();
                $t->string('pagination_type', 12)->default('none');
                $t->text('pagination_params_json')->nullable();
                $t->text('field_map_json')->nullable();
                $t->text('webhook_secret_encrypted')->nullable();
                $t->boolean('webhook_enabled')->default(false);
                $t->string('status', 24)->default('untested');
                $t->string('status_message', 500)->nullable();
                $t->dateTime('last_sync_at')->nullable();
                $t->string('last_sync_status', 24)->nullable();
                $t->string('last_sync_message', 500)->nullable();
                $t->integer('record_count')->default(0);
                $t->text('checkpoint_json')->nullable();
                $t->string('created_by', 64);
                $t->timestamp('created_date')->nullable();
                $t->timestamp('updated_date')->nullable();
                $t->unique(['tenant_id', 'name']);
            });
            Schema::create('hpbrain_rest_sync_runs', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('connection_id', 36);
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
        $this->app->instance(NetworkGuard::class, new NetworkGuard(fn (string $h) => $this->dns[$h] ?? []));
        $this->upstream = fn () => Http::response(['data' => []]);
        Http::fake(['*' => fn (Request $r) => ($this->upstream)($r)]);
    }

    // ---- helpers ---------------------------------------------------------------

    /** @return array<string, mixed> */
    private function payload(array $over = []): array
    {
        return $over + [
            'name' => 'CRM', 'base_url' => 'https://api.example.com/v1', 'auth_type' => 'bearer', 'auth_secret' => self::SECRET,
            'request_path' => '/contacts', 'records_path' => 'data', 'id_field' => 'id',
            'field_map' => ['id' => 'ext_id', 'name' => 'name', 'notes' => 'notes'],
        ];
    }

    private function create(array $over = [], string $tenant = self::TENANT_A): \Illuminate\Testing\TestResponse
    {
        return $this->api('POST', 'rest-connections', $this->payload($over), $tenant);
    }

    private function newId(array $over = [], string $tenant = self::TENANT_A): string
    {
        $r = $this->create($over, $tenant);
        $r->assertStatus(201);

        return (string) $r->json('connection.id');
    }

    /** @return array<int, array<string, mixed>> */
    private function recs(int $from, int $to): array
    {
        return array_map(fn ($i) => ['id' => $i, 'name' => 'Person '.$i, 'notes' => 'n'.$i, 'updated' => sprintf('2026-01-%02d', $i), 'ignored' => 'drop-me'], range($from, $to));
    }

    private function sync(string $id, string $tenant = self::TENANT_A): \Illuminate\Testing\TestResponse
    {
        return $this->api('POST', "rest-connections/{$id}/sync", [], $tenant);
    }

    private function conn(string $id): array
    {
        return (array) DB::table('hpbrain_rest_connections')->where('id', $id)->first();
    }

    // ---- CRUD, validation, secrets, isolation ----------------------------------

    public function test_validation_errors_are_per_field_and_secrets_are_never_returned(): void
    {
        foreach ([
            ['base_url' => 'http://api.example.com', 'base_url_err' => 'base_url'],
            ['base_url' => 'https://user:pw@api.example.com/', 'base_url_err' => 'base_url'],
            ['base_url' => 'https://api.example.com/v1?key=1', 'base_url_err' => 'base_url'],
            ['auth_type' => 'api_key_header', 'auth_header_name' => "X-Key\r\nHost: evil", 'base_url_err' => 'auth_header_name'],
            ['auth_type' => 'api_key_header', 'auth_header_name' => 'Host', 'base_url_err' => 'auth_header_name'],
            ['auth_type' => 'api_key_header', 'auth_header_name' => 'X-EB-Signature', 'base_url_err' => 'auth_header_name'],
            ['records_path' => 'data..items', 'base_url_err' => 'records_path'],
            ['id_field' => 'id; drop', 'base_url_err' => 'id_field'],
            ['request_path' => '//evil.com/x', 'base_url_err' => 'request_path'],
            ['field_map' => array_fill_keys(array_map(fn ($i) => "f$i", range(1, 41)), 'c'), 'base_url_err' => 'field_map'],
        ] as $case) {
            $field = $case['base_url_err'];
            unset($case['base_url_err']);
            $this->create($case)->assertStatus(422)->assertJsonValidationErrors([$field]);
        }

        $r = $this->create(['auth_type' => 'api_key_header', 'auth_header_name' => 'X-Api-Key']);
        $r->assertStatus(201);
        $id = (string) $r->json('connection.id');
        $this->assertTrue($r->json('connection.has_secret'));
        $this->assertStringNotContainsString(self::SECRET, $r->getContent());

        $this->assertStringNotContainsString(self::SECRET, $this->conn($id)['auth_secret_encrypted']);
        $this->assertSame(self::SECRET, app('encrypter')->decryptString($this->conn($id)['auth_secret_encrypted']));

        foreach (['GET rest-connections', "GET rest-connections/{$id}"] as $call) {
            [$m, $u] = explode(' ', $call);
            $this->assertStringNotContainsString(self::SECRET, $this->api($m, $u)->getContent());
        }

        // PUT without a secret keeps the stored one; a duplicate name is refused.
        $this->api('PUT', "rest-connections/{$id}", ['name' => 'CRM renamed'])->assertOk()->assertJsonPath('connection.has_secret', true);
        $this->assertSame(self::SECRET, app('encrypter')->decryptString($this->conn($id)['auth_secret_encrypted']));
        $this->create(['name' => 'CRM renamed'])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->api('DELETE', "rest-connections/{$id}")->assertOk();
        $this->api('GET', "rest-connections/{$id}")->assertStatus(404);
    }

    public function test_tenant_isolation_and_permission(): void
    {
        $id = $this->newId();

        $this->api('GET', 'rest-connections', [], self::TENANT_B)->assertOk()->assertJsonCount(0, 'connections');

        foreach ([['GET', ''], ['PUT', ''], ['DELETE', ''], ['POST', '/test'], ['POST', '/sync'], ['POST', '/webhook/rotate']] as [$m, $suffix]) {
            $this->api($m, "rest-connections/{$id}{$suffix}", $m === 'PUT' ? $this->payload(['name' => 'x']) : [], self::TENANT_B)->assertStatus(404);
        }

        $this->assertNotNull(DB::table('hpbrain_rest_connections')->where('id', $id)->first());
        $this->api('GET', 'rest-connections', [], self::TENANT_A, 'viewer')->assertStatus(403);
        $this->api('POST', 'rest-connections', $this->payload(['name' => 'v']), self::TENANT_A, 'viewer')->assertStatus(403);
    }

    // ---- SSRF ------------------------------------------------------------------

    public function test_the_host_guard_blocks_private_loopback_metadata_and_rebinding_destinations(): void
    {
        foreach (['https://10.0.0.5/', 'https://192.168.1.10/', 'https://127.0.0.1/', 'https://169.254.169.254/latest', 'https://[::1]/'] as $i => $url) {
            $this->create(['name' => 'lit'.$i, 'base_url' => $url])->assertStatus(422);
        }

        foreach (['internal.example.com', 'rebind.example.com'] as $host) {
            $id = $this->newId(['name' => $host, 'base_url' => 'https://'.$host]);
            $res = $this->api('POST', "rest-connections/{$id}/test");
            $res->assertOk()->assertJsonPath('ok', false);
            $this->assertContains($res->json('error'), ['host_private', 'host_blocked']);
            $this->assertSame('error', $this->conn($id)['status']);
            $this->sync($id)->assertStatus(202);
            $this->assertSame('failed', $this->conn($id)['last_sync_status']);
        }

        Http::assertNothingSent();
    }

    public function test_redirects_are_not_followed_and_requests_are_get_only_with_server_side_auth(): void
    {
        $id = $this->newId();
        $this->upstream = fn () => Http::response('', 302, ['Location' => 'https://169.254.169.254/latest/meta-data']);

        $this->api('POST', "rest-connections/{$id}/test")->assertOk()->assertJsonPath('ok', false)->assertJsonPath('error', 'rest_redirect');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === 'https://api.example.com/v1/contacts'
            && $r->header('Authorization') === ['Bearer '.self::SECRET]);
    }

    // ---- Test endpoint ---------------------------------------------------------

    public function test_the_test_endpoint_returns_a_truncated_mapped_sample_and_detected_fields(): void
    {
        $id = $this->newId();
        $rows = $this->recs(1, 5);
        $rows[0]['notes'] = str_repeat('x', 500);
        $rows[0]['nested'] = ['a' => 1];
        $this->upstream = fn () => Http::response(['data' => $rows]);

        $res = $this->api('POST', "rest-connections/{$id}/test")->assertOk();
        $res->assertJsonPath('ok', true)->assertJsonPath('status', 200);
        $this->assertCount(3, $res->json('sample'));
        $this->assertSame(200, mb_strlen($res->json('sample.0.notes')));
        $this->assertSame(['ext_id', 'name', 'notes'], array_keys($res->json('sample.0')));   // unmapped fields are dropped
        $this->assertEqualsCanonicalizing(['id', 'name', 'notes', 'updated', 'ignored', 'nested'], $res->json('detected_fields'));
        $this->assertStringNotContainsString(self::SECRET, $res->getContent());
        $this->assertSame('connected', $this->conn($id)['status']);
    }

    // ---- Sync ------------------------------------------------------------------

    public function test_sync_pages_maps_fields_and_upserts_without_duplicates(): void
    {
        $id = $this->newId(['pagination_type' => 'page', 'pagination_params' => ['page_param' => 'page', 'size_param' => 'per_page', 'page_size' => 2]]);
        $all = $this->recs(1, 5);
        $this->upstream = fn (Request $r) => Http::response(['data' => array_slice($all, ((int) ($r->data()['page'] ?? 1) - 1) * 2, 2)]);

        $this->sync($id)->assertStatus(202);
        $c = $this->conn($id);
        $this->assertSame('success', $c['last_sync_status']);
        $this->assertSame(5, (int) $c['record_count']);
        $recs = $this->records(self::TENANT_A, 'rest_%');
        $this->assertCount(5, $recs);
        $this->assertStringNotContainsString('drop-me', json_encode($recs));
        $this->assertSame(1, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->where('natural_key', 'rest:3')->count());

        $this->sync($id)->assertStatus(202);   // same data again: upsert, no duplicates
        $this->assertCount(5, $this->records(self::TENANT_A, 'rest_%'));
        $this->assertCount(0, $this->records(self::TENANT_B));
    }

    public function test_offset_and_cursor_pagination_and_a_nested_records_path(): void
    {
        $all = $this->recs(1, 5);
        $off = $this->newId(['name' => 'off', 'records_path' => 'result.items', 'pagination_type' => 'offset', 'pagination_params' => ['offset_param' => 'skip', 'limit_param' => 'take', 'page_size' => 2]]);
        $this->upstream = fn (Request $r) => Http::response(['result' => ['items' => array_slice($all, (int) ($r->data()['skip'] ?? 0), 2)]]);
        $this->sync($off);
        $this->assertSame(5, (int) $this->conn($off)['record_count']);

        $cur = $this->newId(['name' => 'cur', 'pagination_type' => 'cursor', 'pagination_params' => ['cursor_param' => 'after', 'next_cursor_path' => 'meta.next']]);
        $this->upstream = function (Request $r) use ($all) {
            $after = (int) ($r->data()['after'] ?? 0);

            return Http::response(['data' => array_slice($all, $after, 2), 'meta' => ['next' => $after + 2 < 5 ? (string) ($after + 2) : null]]);
        };
        $this->sync($cur);
        $this->assertSame('success', $this->conn($cur)['last_sync_status']);
        $this->assertSame(5, (int) $this->conn($cur)['record_count']);
    }

    public function test_incremental_sync_sends_the_since_param_and_stores_the_checkpoint(): void
    {
        $id = $this->newId(['updated_field' => 'updated', 'since_param' => 'updated_since']);
        $seen = [];
        $this->upstream = function (Request $r) use (&$seen) {
            $seen[] = $r->data()['updated_since'] ?? null;

            return Http::response(['data' => $this->recs(1, 3)]);
        };

        $this->sync($id);
        $this->assertSame('2026-01-03', json_decode($this->conn($id)['checkpoint_json'], true)['value']);
        $this->sync($id);
        $this->assertSame([null, '2026-01-03'], $seen);
        $this->assertCount(3, $this->records(self::TENANT_A, 'rest_%'));
    }

    public function test_caps_stop_the_read_honestly_and_do_not_advance_the_checkpoint(): void
    {
        config(['brain.rest_connector.max_records_per_sync' => 3, 'brain.rest_connector.max_pages' => 2]);
        $id = $this->newId(['updated_field' => 'updated', 'since_param' => 's']);
        $this->upstream = fn () => Http::response(['data' => $this->recs(1, 5)]);
        $this->sync($id);
        $c = $this->conn($id);
        $this->assertStringContainsString('limit of 3 records', $c['last_sync_message']);
        $this->assertNull($c['checkpoint_json']);
        $this->assertSame(3, (int) $c['record_count']);

        config(['brain.rest_connector.max_records_per_sync' => 100]);
        $p = $this->newId(['name' => 'pages', 'pagination_type' => 'page', 'pagination_params' => ['page_param' => 'p']]);
        $n = 0;
        $this->upstream = function () use (&$n) {
            $n++;

            return Http::response(['data' => $this->recs($n * 10 + 1, $n * 10 + 1)]);   // always a fresh record: endless feed
        };
        $this->sync($p);
        $this->assertSame(2, $n);
        $this->assertStringContainsString('limit of 2 pages', $this->conn($p)['last_sync_message']);

        config(['brain.rest_connector.max_response_bytes' => 100]);
        $big = $this->newId(['name' => 'big']);
        $this->upstream = fn () => Http::response(['data' => $this->recs(1, 5)]);
        $this->sync($big);
        $this->assertStringContainsString('larger than the', $this->conn($big)['last_sync_message']);
        $this->assertSame('failed', $this->conn($big)['last_sync_status']);
    }

    public function test_failures_are_safe_and_never_leak_the_credential(): void
    {
        $id = $this->newId();

        $this->upstream = fn () => Http::response('<html>oops</html>', 200, ['Content-Type' => 'text/html']);
        $this->sync($id);
        $this->assertStringContainsString('JSON', $this->conn($id)['last_sync_message']);

        $this->upstream = function () {
            throw new ConnectionException('cURL error 28: Operation timed out Authorization: Bearer '.self::SECRET);
        };
        $this->sync($id);
        $c = $this->conn($id);
        $this->assertStringContainsString('could not be reached', $c['last_sync_message']);
        $this->assertSame('failed', $c['last_sync_status']);
        $test = $this->api('POST', "rest-connections/{$id}/test");
        $this->assertStringNotContainsString(self::SECRET, $test->getContent().json_encode($c).json_encode(DB::table('hpbrain_rest_sync_runs')->get()));
    }

    // ---- Webhook ---------------------------------------------------------------

    /** @return array{0: string, 1: string} [connection id, webhook secret] */
    private function hookConn(string $tenant = self::TENANT_A): array
    {
        $r = $this->create(['name' => 'hook'.$tenant, 'webhook_enabled' => true], $tenant);
        $r->assertStatus(201);
        $this->assertStringContainsString('/api/v1/webhooks/rest/'.$r->json('connection.id'), (string) $r->json('webhook.url'));
        $this->assertStringNotContainsString($r->json('webhook.secret'), $this->api('GET', 'rest-connections/'.$r->json('connection.id'), [], $tenant)->getContent());

        return [(string) $r->json('connection.id'), (string) $r->json('webhook.secret')];
    }

    private function hook(string $id, string $body, ?string $secret, ?int $ts = null, ?string $sig = null): \Illuminate\Testing\TestResponse
    {
        $ts ??= time();
        $headers = ['X-EB-Timestamp' => (string) $ts, 'Content-Type' => 'application/json'];

        if ($secret !== null || $sig !== null) {
            $headers['X-EB-Signature'] = $sig ?? 'sha256='.hash_hmac('sha256', $ts.'.'.$body, (string) $secret);
        }

        return $this->call('POST', "/api/v1/webhooks/rest/{$id}", [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    public function test_a_signed_webhook_is_ingested_under_the_connections_own_tenant(): void
    {
        [$id, $secret] = $this->hookConn();
        $body = json_encode([['id' => 7, 'name' => 'Ann', 'notes' => 'n', 'tenant_id' => self::TENANT_B, 'ignored' => 'x'], ['id' => 8, 'name' => 'Bob']]);

        $this->hook($id, $body, $secret)->assertStatus(202)->assertExactJson(['accepted' => 2]);
        $this->assertCount(2, $this->records(self::TENANT_A, 'rest_%'));
        $this->assertCount(0, $this->records(self::TENANT_B));
        $this->assertStringNotContainsString('"x"', json_encode($this->records(self::TENANT_A)));

        $this->hook($id, json_encode(['id' => 7, 'name' => 'Ann 2']), $secret)->assertStatus(202);   // single object, upsert
        $this->assertCount(2, $this->records(self::TENANT_A, 'rest_%'));
        $this->hook($id, json_encode(['name' => 'no id']), $secret)->assertStatus(422);
    }

    public function test_every_unauthenticated_delivery_gets_the_same_401(): void
    {
        [$id, $secret] = $this->hookConn();
        $body = json_encode(['id' => 1, 'name' => 'A']);
        $off = $this->newId(['name' => 'off']);
        $disabledSecret = 'whatever';

        $responses = [
            $this->hook($id, $body, 'wrong-secret'),
            $this->hook($id, $body, null),                                                   // missing signature
            $this->hook($id, $body, $secret, time() - 3600),                                 // old timestamp, validly signed
            $this->hook($id, $body, $secret, time(), 'sha256='.hash_hmac('sha256', $body, $secret)),   // signed without the timestamp
            $this->hook($off, $body, $disabledSecret),                                       // webhook disabled
            $this->hook('00000000-0000-4000-8000-000000000000', $body, $secret),             // unknown id
            $this->hook('not-an-id', $body, $secret),
        ];

        foreach ($responses as $r) {
            $r->assertStatus(401);
            $this->assertSame('{"error":"unauthorized"}', $r->getContent());
        }

        $this->assertCount(0, $this->records(self::TENANT_A, 'rest_%'));
        $this->hook($id, str_repeat('a', 1024 * 1024 + 1), $secret)->assertStatus(413);
    }

    public function test_rotating_the_secret_invalidates_the_old_one_and_shows_the_new_one_once(): void
    {
        [$id, $old] = $this->hookConn();
        $r = $this->api('POST', "rest-connections/{$id}/webhook/rotate")->assertOk();
        $new = (string) $r->json('webhook.secret');
        $this->assertNotSame($old, $new);

        $body = json_encode(['id' => 1, 'name' => 'A']);
        $this->hook($id, $body, $old)->assertStatus(401);
        $this->hook($id, $body, $new)->assertStatus(202);
        $this->assertStringNotContainsString($new, $this->api('GET', "rest-connections/{$id}")->getContent());

        // Disabling stops deliveries; the stored secret is sealed, not plain.
        $this->api('PUT', "rest-connections/{$id}", ['webhook_enabled' => false])->assertOk()->assertJsonPath('connection.webhook_url', null);
        $this->hook($id, $body, $new)->assertStatus(401);
        $this->assertStringNotContainsString($new, $this->conn($id)['webhook_secret_encrypted']);
    }
}
