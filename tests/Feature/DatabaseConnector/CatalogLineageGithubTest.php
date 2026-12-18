<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\CatalogLineageGithub\ClgHttpClient;
use App\Domain\DatabaseConnector\NetworkGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Group 7: Atlan, OpenMetadata, dbt Cloud, OpenLineage webhook, and GitHub connectors.
 * Runs completely offline using Http::fake, a faked DNS resolver, and an injectable sleeper.
 */
final class CatalogLineageGithubTest extends ConnectorTestCase
{
    private const SECRET = 'clg_secret_token_do_not_leak_987';

    /** @var \Closure(Request): mixed */
    private \Closure $upstream;

    /** @var array<string, array<int, string>> */
    private array $dns = [
        'acme.atlan.com' => ['93.184.216.34'],
        'om.example.com' => ['93.184.216.35'],
        'cloud.getdbt.com' => ['93.184.216.36'],
        'metadata.cloud.getdbt.com' => ['93.184.216.37'],
        'api.github.com' => ['93.184.216.38'],
        'github.enterprise.local' => ['93.184.216.39'],
        'internal.example.com' => ['10.1.2.3'],
        'rebind.example.com' => ['93.184.216.34', '169.254.169.254'],
    ];

    /** @var array<int, int> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('hpbrain_clg_connections')) {
            Schema::create('hpbrain_clg_connections', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('service', 24);
                $t->string('name', 150);
                $t->string('base_url', 500)->nullable();
                $t->text('secret_encrypted')->nullable();
                $t->text('webhook_secret_encrypted')->nullable();
                $t->boolean('webhook_enabled')->default(false);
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
        }

        $this->app['config']->set('queue.default', 'sync');
        $guard = new NetworkGuard(fn (string $h) => $this->dns[$h] ?? []);
        $this->app->instance(NetworkGuard::class, $guard);
        $this->sleeps = [];
        $http = (new ClgHttpClient($guard))->withSleeper(function (int $s): void {
            $this->sleeps[] = $s;
        });
        $this->app->instance(ClgHttpClient::class, $http);

        $this->upstream = fn () => Http::response([]);
        Http::fake(['*' => fn (Request $r) => ($this->upstream)($r)]);
    }

    private function createConn(array $over, string $tenant = self::TENANT_A): \Illuminate\Testing\TestResponse
    {
        return $this->api('POST', 'clg-connections', $over + [
            'name' => 'Default',
            'secret' => self::SECRET,
        ], $tenant);
    }

    private function connRow(string $id): array
    {
        return (array) DB::table('hpbrain_clg_connections')->where('id', $id)->first();
    }

    public function test_migration_pending_returns_409_when_table_missing(): void
    {
        Schema::dropIfExists('hpbrain_clg_connections');

        $this->api('GET', 'clg-connections')->assertStatus(409)->assertJsonPath('error', 'migration_pending');
        $this->api('POST', 'clg-connections', [
            'service' => 'atlan',
            'name' => 'Atlan',
            'base_url' => 'https://acme.atlan.com',
            'secret' => self::SECRET,
        ])->assertStatus(409)->assertJsonPath('error', 'migration_pending');
    }

    public function test_tenant_isolation_permission_and_secret_redaction(): void
    {
        $res = $this->createConn([
            'service' => 'atlan',
            'name' => 'Acme Atlan',
            'base_url' => 'https://acme.atlan.com',
        ]);
        $res->assertStatus(201)->assertJsonPath('connection.has_secret', true);
        $this->assertStringNotContainsString(self::SECRET, $res->getContent());

        $id = (string) $res->json('connection.id');
        $stored = $this->connRow($id);
        $this->assertStringNotContainsString(self::SECRET, (string) $stored['secret_encrypted']);
        $this->assertSame(self::SECRET, app('encrypter')->decryptString((string) $stored['secret_encrypted']));

        $this->api('GET', 'clg-connections', [], self::TENANT_B)->assertOk()->assertJsonCount(0, 'connections');
        foreach ([['GET', ''], ['PUT', ''], ['DELETE', ''], ['POST', '/test'], ['POST', '/discover'], ['POST', '/sync'], ['POST', '/webhook/rotate']] as [$m, $sfx]) {
            $payload = $m === 'PUT' ? ['name' => 'X'] : [];
            $this->api($m, "clg-connections/{$id}{$sfx}", $payload, self::TENANT_B)->assertStatus(404);
        }

        // Requires settings.manage permission
        $this->api('GET', 'clg-connections', [], self::TENANT_A, 'viewer')->assertStatus(403);
        $this->api('POST', 'clg-connections', [
            'service' => 'atlan',
            'name' => 'V',
            'base_url' => 'https://acme.atlan.com',
            'secret' => self::SECRET,
        ], self::TENANT_A, 'viewer')->assertStatus(403);
    }

    public function test_url_and_ssrf_guards_across_services(): void
    {
        // Atlan requires https://<tenant>.atlan.com
        foreach (['http://acme.atlan.com', 'https://evil.com', 'https://acme.atlan.com:8443', 'https://acme.atlan.com/sub'] as $badUrl) {
            $this->createConn(['service' => 'atlan', 'name' => 'A-'.$badUrl, 'base_url' => $badUrl])->assertStatus(422)->assertJsonValidationErrors(['base_url']);
        }

        // dbt Cloud requires cloud.getdbt.com or *.getdbt.com
        foreach (['http://cloud.getdbt.com', 'https://evil.com', 'https://cloud.getdbt.com/v2'] as $badUrl) {
            $this->createConn(['service' => 'dbt', 'name' => 'D-'.$badUrl, 'base_url' => $badUrl])->assertStatus(422)->assertJsonValidationErrors(['base_url']);
        }

        // OpenMetadata blocks private IP literals and internal / rebinding DNS
        foreach (['https://10.0.0.1', 'https://169.254.169.254', 'http://om.example.com'] as $badUrl) {
            $this->createConn(['service' => 'openmetadata', 'name' => 'OM-'.$badUrl, 'base_url' => $badUrl])->assertStatus(422);
        }

        foreach (['internal.example.com', 'rebind.example.com'] as $host) {
            $id = (string) $this->createConn([
                'service' => 'openmetadata',
                'name' => 'OM-'.$host,
                'base_url' => 'https://'.$host,
            ])->assertStatus(201)->json('connection.id');

            $test = $this->api('POST', "clg-connections/{$id}/test")->assertOk();
            $test->assertJsonPath('ok', false);
            $this->assertContains($test->json('error'), ['host_private', 'host_blocked']);
        }

        Http::assertNothingSent();
    }

    public function test_atlan_test_and_offset_paged_metadata_sync_with_upsert(): void
    {
        $id = (string) $this->createConn([
            'service' => 'atlan',
            'name' => 'Atlan Prod',
            'base_url' => 'https://acme.atlan.com',
        ])->assertStatus(201)->json('connection.id');

        $this->upstream = function (Request $r) {
            $from = (int) ($r->data()['dsl']['from'] ?? 0);
            $all = [
                [
                    'guid' => 'g-1',
                    'typeName' => 'Table',
                    'attributes' => [
                        'name' => 'orders',
                        'qualifiedName' => 'default/snowflake/db/orders',
                        'description' => 'Order metadata',
                        'ownerUsers' => ['alice'],
                        'certificateStatus' => 'VERIFIED',
                        'columnCount' => 14,
                        'classifications' => [['typeName' => 'PII']],
                        'updateTime' => 1765000001000,
                    ],
                ],
                [
                    'guid' => 'g-2',
                    'typeName' => 'Table',
                    'attributes' => [
                        'name' => 'customers',
                        'qualifiedName' => 'default/snowflake/db/customers',
                        'description' => 'Customer metadata',
                        'ownerUsers' => ['bob'],
                        'certificateStatus' => 'DRAFT',
                        'columnCount' => 9,
                        'updateTime' => 1765000002000,
                    ],
                ],
            ];

            return Http::response(['approximateCount' => 2, 'entities' => $from === 0 ? $all : []]);
        };

        $this->api('POST', "clg-connections/{$id}/test")->assertOk()->assertJsonPath('ok', true)->assertJsonPath('total_found', 2);
        $this->api('POST', "clg-connections/{$id}/sync")->assertStatus(202);

        $row = $this->connRow($id);
        $this->assertSame('success', $row['last_sync_status']);
        $this->assertSame(2, (int) $row['record_count']);
        $this->assertSame(['last_update_ms' => 1765000002000], json_decode((string) $row['checkpoint_json'], true));

        // Second sync is idempotent
        $this->api('POST', "clg-connections/{$id}/sync")->assertStatus(202);
        $this->assertSame(2, (int) $this->connRow($id)['record_count']);
    }

    public function test_openmetadata_cursor_paging_sync(): void
    {
        $id = (string) $this->createConn([
            'service' => 'openmetadata',
            'name' => 'OM Prod',
            'base_url' => 'https://om.example.com',
            'config' => ['entity_types' => ['tables', 'dashboards']],
        ])->assertStatus(201)->json('connection.id');

        $this->upstream = function (Request $r) {
            if (str_contains($r->url(), '/api/v1/tables')) {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                if (! isset($q['after'])) {
                    return Http::response([
                        'data' => [[
                            'id' => 't1',
                            'name' => 'fct_revenue',
                            'fullyQualifiedName' => 'wh.prod.fct_revenue',
                            'description' => 'Revenue table',
                            'owners' => [['displayName' => 'Data Eng']],
                            'tags' => [['tagFQN' => 'Tier.Tier1']],
                            'columns' => [['name' => 'id'], ['name' => 'amount']],
                            'updatedAt' => 1765000001000,
                        ]],
                        'paging' => ['after' => 'cursor-2'],
                    ]);
                }

                return Http::response([
                    'data' => [[
                        'id' => 't2',
                        'name' => 'dim_users',
                        'fullyQualifiedName' => 'wh.prod.dim_users',
                        'description' => 'Users dim',
                        'updatedAt' => 1765000003000,
                    ]],
                    'paging' => [],
                ]);
            }

            return Http::response([
                'data' => [[
                    'id' => 'd1',
                    'name' => 'Executive KPI',
                    'fullyQualifiedName' => 'bi.exec_kpi',
                    'description' => 'Exec dashboard',
                    'updatedAt' => 1765000002000,
                ]],
                'paging' => [],
            ]);
        };

        $this->api('POST', "clg-connections/{$id}/sync")->assertStatus(202);
        $this->assertSame(3, (int) $this->connRow($id)['record_count']);
    }

    public function test_dbt_cloud_syncs_projects_jobs_runs_and_discovery_models(): void
    {
        $id = (string) $this->createConn([
            'service' => 'dbt',
            'name' => 'dbt Cloud Prod',
            'base_url' => 'https://cloud.getdbt.com',
        ])->assertStatus(201)->json('connection.id');

        $this->upstream = function (Request $r) {
            $url = $r->url();
            if (str_contains($url, 'metadata.cloud.getdbt.com/graphql')) {
                return Http::response([
                    'data' => [
                        'environment' => [
                            'applied' => [
                                'models' => [
                                    'edges' => [[
                                        'node' => [
                                            'uniqueId' => 'model.analytics.orders',
                                            'name' => 'orders',
                                            'description' => 'Canonical orders model',
                                            'status' => 'success',
                                            'executionTime' => 12.4,
                                            'runGeneratedAt' => '2026-12-01T10:00:00Z',
                                            'meta' => ['owner' => 'analytics'],
                                            'tests' => [['name' => 'unique_id', 'status' => 'pass'], ['name' => 'not_null_id', 'status' => 'pass']],
                                        ],
                                    ]],
                                ],
                            ],
                        ],
                    ],
                ]);
            }
            if (str_ends_with($url, '/api/v2/accounts/')) {
                return Http::response(['data' => [['id' => 101, 'name' => 'Acme dbt']]]);
            }
            if (str_contains($url, '/projects/')) {
                return Http::response(['data' => [['id' => 10, 'name' => 'Analytics', 'state' => 1]]]);
            }
            if (str_contains($url, '/jobs/')) {
                return Http::response(['data' => [['id' => 20, 'project_id' => 10, 'environment_id' => 300, 'name' => 'Nightly', 'state' => 1]]]);
            }
            if (str_contains($url, '/runs/')) {
                return Http::response(['data' => [['id' => 500, 'project_id' => 10, 'job_definition_id' => 20, 'status' => 10, 'duration_seconds' => 45, 'finished_at' => '2026-12-01T10:05:00Z']]]);
            }

            return Http::response(['data' => []]);
        };

        $this->api('POST', "clg-connections/{$id}/test")->assertOk()->assertJsonPath('ok', true);
        $this->api('POST', "clg-connections/{$id}/sync")->assertStatus(202);
        $this->assertSame(4, (int) $this->connRow($id)['record_count']);
    }

    public function test_openlineage_webhook_hmac_replay_and_validation(): void
    {
        $res = $this->createConn([
            'service' => 'openlineage',
            'name' => 'Airflow OpenLineage',
            'webhook_enabled' => true,
        ]);
        $res->assertStatus(201);
        $id = (string) $res->json('connection.id');
        $secret = (string) $res->json('webhook.secret');
        $this->assertStringStartsWith('olsec_', $secret);
        $this->assertTrue((bool) $res->json('webhook.shown_once'));

        // Secret is never returned again on GET
        $this->assertStringNotContainsString($secret, $this->api('GET', "clg-connections/{$id}")->getContent());

        $event = [
            'eventType' => 'COMPLETE',
            'eventTime' => '2026-12-17T12:00:00Z',
            'run' => ['runId' => '01933f10-1234-7000-8000-000000000001'],
            'job' => ['namespace' => 'airflow.prod', 'name' => 'etl_orders'],
            'inputs' => [['namespace' => 'postgres://db', 'name' => 'raw.orders', 'facets' => ['schema' => ['fields' => [['name' => 'id', 'type' => 'INT']]]]]],
            'outputs' => [['namespace' => 'snowflake://wh', 'name' => 'analytics.orders']],
        ];
        $raw = json_encode($event, JSON_THROW_ON_ERROR);
        $ts = (string) time();
        $sig = 'sha256='.hash_hmac('sha256', $ts.'.'.$raw, $secret);

        // Bad signature, stale timestamp, unknown id -> identical 401 {"error":"unauthorized"}
        $this->call('POST', "/api/v1/webhooks/openlineage/{$id}", [], [], [], [
            'HTTP_X_EB_TIMESTAMP' => $ts,
            'HTTP_X_EB_SIGNATURE' => 'sha256='.str_repeat('0', 64),
            'CONTENT_TYPE' => 'application/json',
        ], $raw)->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);

        $staleTs = (string) (time() - 600);
        $staleSig = 'sha256='.hash_hmac('sha256', $staleTs.'.'.$raw, $secret);
        $this->call('POST', "/api/v1/webhooks/openlineage/{$id}", [], [], [], [
            'HTTP_X_EB_TIMESTAMP' => $staleTs,
            'HTTP_X_EB_SIGNATURE' => $staleSig,
            'CONTENT_TYPE' => 'application/json',
        ], $raw)->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);

        $this->call('POST', '/api/v1/webhooks/openlineage/00000000-0000-4000-8000-000000000099', [], [], [], [
            'HTTP_X_EB_TIMESTAMP' => $ts,
            'HTTP_X_EB_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $raw)->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);

        // Invalid RunEvent JSON -> 422
        $badPayload = json_encode(['eventType' => 'COMPLETE', 'job' => ['namespace' => 'a', 'name' => 'b']], JSON_THROW_ON_ERROR);
        $badSig = 'sha256='.hash_hmac('sha256', $ts.'.'.$badPayload, $secret);
        $this->call('POST', "/api/v1/webhooks/openlineage/{$id}", [], [], [], [
            'HTTP_X_EB_TIMESTAMP' => $ts,
            'HTTP_X_EB_SIGNATURE' => $badSig,
            'CONTENT_TYPE' => 'application/json',
        ], $badPayload)->assertStatus(422)->assertJsonPath('error', 'invalid_payload');

        // Over 1 MB -> 413
        $oversize = str_repeat(' ', 1048577);
        $this->call('POST', "/api/v1/webhooks/openlineage/{$id}", [], [], [], [
            'HTTP_X_EB_TIMESTAMP' => $ts,
            'HTTP_X_EB_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $oversize)->assertStatus(413);

        // Valid RunEvent -> 202
        $this->call('POST', "/api/v1/webhooks/openlineage/{$id}", [], [], [], [
            'HTTP_X_EB_TIMESTAMP' => $ts,
            'HTTP_X_EB_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $raw)->assertStatus(202)->assertJsonPath('accepted', 1);
        $this->assertSame(1, (int) $this->connRow($id)['record_count']);

        // Rotate invalidates old secret immediately
        $rotated = $this->api('POST', "clg-connections/{$id}/webhook/rotate")->assertOk();
        $newSecret = (string) $rotated->json('webhook.secret');
        $this->assertNotSame($secret, $newSecret);
        $this->call('POST', "/api/v1/webhooks/openlineage/{$id}", [], [], [], [
            'HTTP_X_EB_TIMESTAMP' => $ts,
            'HTTP_X_EB_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $raw)->assertStatus(401);
    }

    public function test_github_sync_link_validation_rate_limit_and_20_repo_limit(): void
    {
        // Reject > 20 repos
        $tooMany = array_map(fn ($i) => "acme/repo-{$i}", range(1, 21));
        $this->createConn([
            'service' => 'github',
            'name' => 'GH TooMany',
            'config' => ['repos' => $tooMany],
        ])->assertStatus(422)->assertJsonValidationErrors(['config']);

        $id = (string) $this->createConn([
            'service' => 'github',
            'name' => 'GH Org',
            'config' => ['repos' => ['acme/core']],
        ])->assertStatus(201)->json('connection.id');

        $attempts = 0;
        $this->upstream = function (Request $r) use (&$attempts) {
            $url = $r->url();
            if (str_contains($url, '/user/repos')) {
                return Http::response([['full_name' => 'acme/core', 'name' => 'core', 'private' => true, 'default_branch' => 'main', 'updated_at' => '2026-12-10T00:00:00Z']]);
            }
            if (str_contains($url, '/readme')) {
                return Http::response(['encoding' => 'base64', 'content' => base64_encode('# Core Service\nDocs excerpt.'), 'html_url' => 'https://github.com/acme/core#readme']);
            }
            if (str_contains($url, '/issues')) {
                $attempts++;
                if ($attempts === 1) {
                    return Http::response([], 429, ['Retry-After' => '2', 'X-RateLimit-Remaining' => '0']);
                }

                return Http::response([
                    [
                        'number' => 12,
                        'title' => 'Fix auth race',
                        'state' => 'open',
                        'user' => ['login' => 'alice'],
                        'labels' => [['name' => 'bug']],
                        'created_at' => '2026-12-01T10:00:00Z',
                        'updated_at' => '2026-12-15T10:00:00Z',
                        'body' => 'Details here',
                        'html_url' => 'https://github.com/acme/core/issues/12',
                    ],
                    [
                        'number' => 13,
                        'title' => 'Add lineage check',
                        'state' => 'closed',
                        'pull_request' => ['url' => 'https://api.github.com/repos/acme/core/pulls/13'],
                        'user' => ['login' => 'bob'],
                        'labels' => [],
                        'created_at' => '2026-12-02T10:00:00Z',
                        'updated_at' => '2026-12-16T10:00:00Z',
                        'body' => 'PR summary',
                        'html_url' => 'https://github.com/acme/core/pull/13',
                    ],
                ]);
            }
            if (str_contains($url, '/releases')) {
                return Http::response([
                    ['id' => 99, 'tag_name' => 'v1.4.0', 'name' => 'Release 1.4.0', 'author' => ['login' => 'alice'], 'published_at' => '2026-12-16T12:00:00Z', 'body' => 'Changelog'],
                ]);
            }

            return Http::response([]);
        };

        $this->api('GET', "clg-connections/{$id}/repos")->assertOk()->assertJsonCount(1, 'repos');
        $this->api('POST', "clg-connections/{$id}/sync")->assertStatus(202);

        $this->assertSame([2], $this->sleeps);
        $row = $this->connRow($id);
        $this->assertSame('success', $row['last_sync_status']);
        // 1 README + 1 issue + 1 PR + 1 release = 4 records
        $this->assertSame(4, (int) $row['record_count']);

        // Hostile Link header pointing to a different host must fail safely
        $this->upstream = function (Request $r) {
            if (str_contains($r->url(), '/readme')) {
                return Http::response([], 404);
            }
            if (str_contains($r->url(), '/issues')) {
                return Http::response(
                    [['number' => 1, 'title' => 'x', 'state' => 'open', 'updated_at' => '2026-12-16T00:00:00Z']],
                    200,
                    ['Link' => '<https://evil.attacker.example/steal>; rel="next"'],
                );
            }

            return Http::response([]);
        };

        $this->api('POST', "clg-connections/{$id}/sync")->assertStatus(202);
        $this->assertSame('failed', $this->connRow($id)['last_sync_status']);
    }
}
