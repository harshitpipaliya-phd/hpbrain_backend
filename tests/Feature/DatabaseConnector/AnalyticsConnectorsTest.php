<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\AnalyticsConnectors\AnalyticsHttpClient;
use App\Domain\AnalyticsConnectors\AnalyticsRules;
use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Group 6: Analytics Connectors (Snowflake, Google BigQuery, Power BI, Tableau).
 * Uses Http::fake, a faked DNS resolver in NetworkGuard, and ephemeral RSA keys — no real network calls.
 */
final class AnalyticsConnectorsTest extends ConnectorTestCase
{
    /** @var array<string, array<int, string>> */
    private array $dns = [
        '10ax.online.tableau.com' => ['93.184.216.40'],
        'tableau.acme.example.com' => ['93.184.216.41'],
        'internal.example.com' => ['10.1.2.3'],
        'loopback.example.com' => ['127.0.0.1'],
        'rebind.example.com' => ['93.184.216.40', '169.254.169.254'],
    ];

    /** @var \Closure(Request): mixed */
    private \Closure $upstream;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('hpbrain_analytics_connections')) {
            Schema::create('hpbrain_analytics_connections', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('service', 20);
                $t->string('name', 150);
                $t->string('account_or_url', 500);
                $t->string('auth_type', 24);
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
        }

        $this->app['config']->set('queue.default', 'sync');
        $this->app['config']->set('brain.analytics.bigquery_max_bytes', 1073741824);
        $this->app['config']->set('brain.analytics.frontend_url', 'http://localhost:5173');
        $this->app['config']->set('brain.analytics.tableau_api_version', '3.22');

        $this->app->instance(NetworkGuard::class, new NetworkGuard(fn (string $host) => $this->dns[$host] ?? []));
        $this->upstream = fn (Request $req) => Http::response(['unexpected' => $req->url()], 500);

        Http::preventStrayRequests();
        Http::fake(fn (Request $req) => ($this->upstream)($req));
    }

    public function test_migration_pending_degrades_to_409(): void
    {
        Schema::dropIfExists('hpbrain_analytics_connections');

        $this->api('GET', 'analytics-connectors/snowflake')->assertStatus(409)->assertJsonPath('error', 'migration_pending');
        $this->api('GET', 'analytics-connectors/summary')->assertOk()->assertJsonPath('ready', false);
    }

    public function test_rbac_and_cross_tenant_isolation_and_secret_encryption(): void
    {
        // Viewer lacks settings.manage permission
        $this->api('GET', 'analytics-connectors/snowflake', [], self::TENANT_A, 'viewer')->assertStatus(403);

        $create = $this->api('POST', 'analytics-connectors/snowflake', [
            'name' => 'Tenant A Snowflake',
            'account_or_url' => 'xy12345.us-east-1',
            'auth_type' => 'pat',
            'secret' => 'sf_pat_super_secret_token',
            'config' => ['role' => 'BRAIN_RO', 'warehouse' => 'ANALYTICS_WH'],
        ], self::TENANT_A);

        $create->assertStatus(201);
        $id = (string) $create->json('connection.id');
        $this->assertTrue($create->json('connection.has_secret'));
        $this->assertStringNotContainsString('sf_pat_super_secret_token', $create->getContent());

        // Secret is encrypted at rest
        $row = DB::table('hpbrain_analytics_connections')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertNotSame('sf_pat_super_secret_token', $row->secret_encrypted);
        $this->assertSame('sf_pat_super_secret_token', app('encrypter')->decryptString((string) $row->secret_encrypted));

        // Tenant B cannot see, edit, test, discover, sync, or delete Tenant A's connection
        $this->api('GET', 'analytics-connectors/snowflake', [], self::TENANT_B)->assertOk()->assertJsonCount(0, 'connections');
        $this->api('PUT', "analytics-connectors/snowflake/{$id}", ['name' => 'Hijack'], self::TENANT_B)->assertStatus(404);
        $this->api('POST', "analytics-connectors/snowflake/{$id}/test", [], self::TENANT_B)->assertStatus(404);
        $this->api('GET', "analytics-connectors/snowflake/{$id}/discover", [], self::TENANT_B)->assertStatus(404);
        $this->api('POST', "analytics-connectors/snowflake/{$id}/sync", [], self::TENANT_B)->assertStatus(404);
        $this->api('DELETE', "analytics-connectors/snowflake/{$id}", [], self::TENANT_B)->assertStatus(404);
    }

    public function test_snowflake_account_regex_and_readonly_sql_enforcement(): void
    {
        // Reject evil account identifiers
        foreach (['evil.com/path', 'user@xy12345', '127.0.0.1', 'xy12345.snowflakecomputing.com'] as $bad) {
            $this->api('POST', 'analytics-connectors/snowflake', [
                'name' => 'Bad SF '.$bad,
                'account_or_url' => $bad,
                'auth_type' => 'pat',
                'secret' => 'tok_12345',
                'config' => ['role' => 'BRAIN_RO', 'warehouse' => 'WH'],
            ])->assertStatus(422);
        }

        $this->assertSame('xy12345.us-east-1.snowflakecomputing.com', AnalyticsRules::snowflakeHost('XY12345.us-east-1'));

        // Reject non-SELECT / multi-statement / DDL / DML / comments
        foreach ([
            'DELETE FROM users',
            'DROP TABLE metrics',
            'INSERT INTO t VALUES (1)',
            'UPDATE t SET a = 1',
            'SELECT 1; DROP TABLE users',
            'SELECT * FROM t -- comment',
            'SELECT * FROM t /* block */',
        ] as $sql) {
            try {
                AnalyticsRules::assertReadOnlySelectSql($sql);
                $this->fail('Expected readonly_sql_violation for: '.$sql);
            } catch (ConnectorException $e) {
                $this->assertSame('readonly_sql_violation', $e->errorCode);
            }
        }

        $this->assertSame('SELECT id, val FROM metrics', AnalyticsRules::assertReadOnlySelectSql('  SELECT id, val FROM metrics  '));
    }

    public function test_snowflake_discover_sync_idempotency_and_429_sleeper(): void
    {
        $sleeps = [];
        $guard = $this->app->make(NetworkGuard::class);
        $this->app->instance(AnalyticsHttpClient::class, new AnalyticsHttpClient($guard, function (int $sec) use (&$sleeps): void {
            $sleeps[] = $sec;
        }));

        $calls = 0;
        $this->upstream = function (Request $req) use (&$calls) {
            $this->assertStringStartsWith('https://xy12345.us-east-1.snowflakecomputing.com/api/v2/statements', $req->url());
            $calls++;
            if ($calls === 1) {
                return Http::response(['message' => 'rate limited'], 429, ['Retry-After' => '2']);
            }
            $sql = (string) ($req['statement'] ?? '');
            if (str_contains($sql, 'INFORMATION_SCHEMA.TABLES')) {
                return Http::response([
                    'resultSetMetaData' => [
                        'rowType' => [['name' => 'TABLE_CATALOG'], ['name' => 'TABLE_SCHEMA'], ['name' => 'TABLE_NAME'], ['name' => 'TABLE_TYPE']],
                    ],
                    'data' => [['DW', 'PUBLIC', 'KPI_FACTS', 'BASE TABLE']],
                ], 200);
            }
            if (str_contains($sql, 'INFORMATION_SCHEMA.COLUMNS')) {
                return Http::response([
                    'resultSetMetaData' => [
                        'rowType' => [['name' => 'COLUMN_NAME'], ['name' => 'DATA_TYPE'], ['name' => 'IS_NULLABLE']],
                    ],
                    'data' => [['ROW_ID', 'TEXT', 'NO'], ['DEPT', 'TEXT', 'NO'], ['SCORE', 'NUMBER', 'YES'], ['UPDATED_AT', 'TIMESTAMP_NTZ', 'YES']],
                ], 200);
            }
            if (str_contains($sql, 'CURRENT_USER()')) {
                return Http::response([
                    'resultSetMetaData' => ['rowType' => [['name' => 'CURRENT_USER']]],
                    'data' => [['SVC_BRAIN']],
                ], 200);
            }

            // Data query (SELECT ... LIMIT 10000)
            $this->assertStringContainsString('LIMIT 10000', $sql);

            return Http::response([
                'resultSetMetaData' => [
                    'rowType' => [['name' => 'ROW_ID'], ['name' => 'DEPT'], ['name' => 'SCORE'], ['name' => 'UPDATED_AT']],
                ],
                'data' => [
                    ['kpi-1', 'Engineering', '92.5', '2026-12-01T00:00:00Z'],
                    ['kpi-2', 'Support', '88.0', '2026-12-02T00:00:00Z'],
                ],
            ], 200);
        };

        $create = $this->api('POST', 'analytics-connectors/snowflake', [
            'name' => 'Snowflake DW',
            'account_or_url' => 'xy12345.us-east-1',
            'auth_type' => 'pat',
            'secret' => 'sf_pat_12345',
            'config' => [
                'role' => 'BRAIN_RO',
                'warehouse' => 'ANALYTICS_WH',
                'database' => 'DW',
                'schema' => 'PUBLIC',
                'table' => 'KPI_FACTS',
                'watermark_column' => 'UPDATED_AT',
                'column_map' => ['external_ref' => 'ROW_ID', 'subject_ref' => 'DEPT', 'measure' => 'SCORE'],
            ],
        ]);
        $create->assertStatus(201);
        $id = (string) $create->json('connection.id');

        $this->api('POST', "analytics-connectors/snowflake/{$id}/test")->assertOk()->assertJsonPath('ok', true);
        $this->assertSame([2], $sleeps);

        $this->api('GET', "analytics-connectors/snowflake/{$id}/discover?schema=PUBLIC&table=KPI_FACTS")
            ->assertOk()
            ->assertJsonPath('tables.0.name', 'KPI_FACTS')
            ->assertJsonPath('columns.0.name', 'ROW_ID');

        $this->api('POST', "analytics-connectors/snowflake/{$id}/sync")->assertStatus(202);
        $rows = $this->records(self::TENANT_A, 'snowflake_%');
        $this->assertCount(2, $rows);

        // Second sync is idempotent (upsert, no duplicates)
        $this->api('POST', "analytics-connectors/snowflake/{$id}/sync")->assertStatus(202);
        $this->assertCount(2, $this->records(self::TENANT_A, 'snowflake_%'));
    }

    public function test_bigquery_service_account_dry_run_limit_and_paginated_sync(): void
    {
        $pem = $this->ephemeralPrivateKey();
        $saJson = json_encode([
            'type' => 'service_account',
            'project_id' => 'acme-analytics-prod',
            'private_key' => $pem,
            'client_email' => 'brain-ro@acme-analytics-prod.iam.gserviceaccount.com',
        ]);

        $this->api('POST', 'analytics-connectors/bigquery', [
            'name' => 'Bad SA',
            'secret' => '{"project_id":"only-proj"}',
        ])->assertStatus(422);

        $create = $this->api('POST', 'analytics-connectors/bigquery', [
            'name' => 'GCP BigQuery',
            'secret' => $saJson,
            'config' => [
                'dataset' => 'ops',
                'table' => 'daily_kpis',
                'column_map' => ['external_ref' => 'row_id', 'subject_ref' => 'unit'],
            ],
        ]);
        $create->assertStatus(201)->assertJsonPath('connection.account_or_url', 'acme-analytics-prod');
        $id = (string) $create->json('connection.id');

        // 1) Dry-run exceeds 1 GB -> rejected BEFORE /queries is ever called
        $queriesCalled = false;
        $this->upstream = function (Request $req) use (&$queriesCalled) {
            if ($req->url() === 'https://oauth2.googleapis.com/token') {
                return Http::response(['access_token' => 'gcp_tok_123', 'expires_in' => 3600], 200);
            }
            if (str_contains($req->url(), '/jobs') && ($req['configuration']['dryRun'] ?? false) === true) {
                return Http::response(['statistics' => ['totalBytesProcessed' => '2147483648']], 200);
            }
            if (str_contains($req->url(), '/queries')) {
                $queriesCalled = true;
            }

            return Http::response([], 500);
        };

        $this->api('POST', "analytics-connectors/bigquery/{$id}/sync")->assertStatus(202);
        $this->assertFalse($queriesCalled, 'Dry-run exceeding cap must block /queries execution.');
        $connAfterFail = DB::table('hpbrain_analytics_connections')->where('id', $id)->first();
        $this->assertSame('failed', $connAfterFail->last_sync_status);

        // 2) Dry-run within cap + paginated getQueryResults sync
        $this->upstream = function (Request $req) {
            if ($req->url() === 'https://oauth2.googleapis.com/token') {
                $parts = explode('.', (string) ($req['assertion'] ?? ''));
                $claims = json_decode((string) base64_decode(strtr($parts[1] ?? '', '-_', '+/')), true);
                $this->assertStringContainsString('bigquery.readonly', (string) ($claims['scope'] ?? ''));

                return Http::response(['access_token' => 'gcp_tok_456', 'expires_in' => 3600], 200);
            }
            if (str_contains($req->url(), '/datasets?')) {
                return Http::response(['datasets' => [['datasetReference' => ['datasetId' => 'ops'], 'location' => 'US']]], 200);
            }
            if (str_contains($req->url(), '/datasets/ops/tables?')) {
                return Http::response(['tables' => [['tableReference' => ['tableId' => 'daily_kpis'], 'type' => 'TABLE']]], 200);
            }
            if (str_contains($req->url(), '/datasets/ops/tables/daily_kpis')) {
                return Http::response(['schema' => ['fields' => [['name' => 'row_id', 'type' => 'STRING'], ['name' => 'unit', 'type' => 'STRING']]]], 200);
            }
            if (str_contains($req->url(), '/jobs')) {
                return Http::response(['statistics' => ['totalBytesProcessed' => '1048576']], 200);
            }
            if (str_ends_with($req->url(), '/queries')) {
                return Http::response([
                    'jobComplete' => true,
                    'jobReference' => ['jobId' => 'job-1', 'location' => 'US'],
                    'schema' => ['fields' => [['name' => 'row_id'], ['name' => 'unit']]],
                    'rows' => [['f' => [['v' => 'bq-1'], ['v' => 'ICU']]]],
                    'pageToken' => 'page-2',
                ], 200);
            }
            if (str_contains($req->url(), '/queries/job-1') && str_contains($req->url(), 'pageToken=page-2')) {
                return Http::response([
                    'jobComplete' => true,
                    'rows' => [['f' => [['v' => 'bq-2'], ['v' => 'ER']]]],
                ], 200);
            }

            return Http::response([], 404);
        };

        $this->api('POST', "analytics-connectors/bigquery/{$id}/test")->assertOk()->assertJsonPath('ok', true);
        $this->api('GET', "analytics-connectors/bigquery/{$id}/discover?dataset=ops&table=daily_kpis")
            ->assertOk()
            ->assertJsonPath('tables.0.name', 'daily_kpis');

        $this->api('POST', "analytics-connectors/bigquery/{$id}/sync")->assertStatus(202);
        $this->assertCount(2, $this->records(self::TENANT_A, 'bigquery_%'));
    }

    public function test_powerbi_oauth_ms_settings_and_metadata_only_sync(): void
    {
        // Optional hpbrain_ms_settings table exists and supplies Entra app creds
        Schema::create('hpbrain_ms_settings', function ($t) {
            $t->string('tenant_id', 36)->primary();
            $t->string('client_id', 255);
            $t->text('client_secret_encrypted');
            $t->string('directory', 128)->default('organizations');
            $t->string('updated_by', 64)->nullable();
            $t->timestamp('created_date')->nullable();
            $t->timestamp('updated_date')->nullable();
        });

        DB::table('hpbrain_ms_settings')->insert([
            'tenant_id' => self::TENANT_A,
            'client_id' => 'ms-client-id-123',
            'client_secret_encrypted' => app('encrypter')->encryptString('ms-secret-xyz'),
            'directory' => 'organizations',
        ]);

        $connect = $this->api('POST', 'analytics-connectors/powerbi/connect', ['name' => 'Corp Power BI']);
        $connect->assertOk();
        $authUrl = (string) $connect->json('url');
        $this->assertStringContainsString('login.microsoftonline.com/organizations/oauth2/v2.0/authorize', $authUrl);
        parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $qs);
        $state = (string) ($qs['state'] ?? '');
        $connId = (string) $connect->json('connection.id');

        // Denied callback
        $this->get('/api/v1/analytics-connectors/powerbi/callback?error=access_denied')
            ->assertRedirect('http://localhost:5173/?analytics=denied&service=powerbi');

        // Bad state callback
        $this->get('/api/v1/analytics-connectors/powerbi/callback?code=c1&state=tampered')
            ->assertRedirect('http://localhost:5173/?analytics=error&service=powerbi&reason=bad_state');

        $executeQueriesCalled = false;
        $this->upstream = function (Request $req) use (&$executeQueriesCalled) {
            if (str_contains($req->url(), 'login.microsoftonline.com') && str_contains($req->url(), '/token')) {
                return Http::response(['access_token' => 'pbi_access_1', 'refresh_token' => 'pbi_refresh_1', 'expires_in' => 3600], 200);
            }
            if (str_contains($req->url(), 'executeQueries')) {
                $executeQueriesCalled = true;
            }
            if (str_starts_with($req->url(), 'https://api.powerbi.com/v1.0/myorg/groups?')) {
                return Http::response(['value' => [['id' => 'ws-1', 'name' => 'Executive BI', 'type' => 'Workspace', 'state' => 'Active']]], 200);
            }
            if (str_contains($req->url(), '/groups/ws-1/reports')) {
                return Http::response(['value' => [['id' => 'rep-1', 'name' => 'Monthly Ops', 'reportType' => 'PowerBIReport', 'modifiedBy' => 'alice@acme.com', 'modifiedDateTime' => '2026-12-01T10:00:00Z']]], 200);
            }
            if (str_contains($req->url(), '/groups/ws-1/datasets?')) {
                return Http::response(['value' => [['id' => 'ds-1', 'name' => 'Finance Model', 'configuredBy' => 'bob@acme.com', 'isRefreshable' => true, 'endorsementDetails' => ['endorsement' => 'Certified']]]], 200);
            }
            if (str_contains($req->url(), '/groups/ws-1/datasets/ds-1/refreshes')) {
                return Http::response(['value' => [['status' => 'Completed', 'endTime' => '2026-12-02T08:30:00Z']]], 200);
            }
            if (str_contains($req->url(), '/groups/ws-1/dashboards')) {
                return Http::response(['value' => [['id' => 'db-1', 'displayName' => 'Board Overview', 'isReadOnly' => true]]], 200);
            }

            return Http::response([], 404);
        };

        $this->get('/api/v1/analytics-connectors/powerbi/callback?code=auth_code_1&state='.urlencode($state))
            ->assertRedirect('http://localhost:5173/?analytics=connected&service=powerbi');

        $this->api('POST', "analytics-connectors/powerbi/{$connId}/test")->assertOk()->assertJsonPath('workspace_count', 1);
        $this->api('POST', "analytics-connectors/powerbi/{$connId}/sync")->assertStatus(202);

        $this->assertFalse($executeQueriesCalled, 'Power BI must ingest metadata only, never dataset rows.');
        $this->assertCount(4, $this->records(self::TENANT_A, 'powerbi_%'));
    }

    public function test_tableau_ssrf_guard_pat_signin_and_metadata_sync(): void
    {
        // Reject HTTP, userinfo, and private/metadata/rebind hosts
        $this->api('POST', 'analytics-connectors/tableau', [
            'name' => 'Insecure',
            'account_or_url' => 'http://10ax.online.tableau.com',
            'secret' => 'pat_sec',
            'config' => ['token_name' => 'pat'],
        ])->assertStatus(422);

        $this->api('POST', 'analytics-connectors/tableau', [
            'name' => 'Literal Private',
            'account_or_url' => 'https://127.0.0.1',
            'secret' => 'pat_sec',
            'config' => ['token_name' => 'pat'],
        ])->assertStatus(422);

        $rebindConn = $this->api('POST', 'analytics-connectors/tableau', [
            'name' => 'Rebind Server',
            'account_or_url' => 'https://rebind.example.com',
            'secret' => 'pat_sec',
            'config' => ['token_name' => 'pat'],
        ])->assertStatus(201);
        $rebindId = (string) $rebindConn->json('connection.id');

        $testRebind = $this->api('POST', "analytics-connectors/tableau/{$rebindId}/test");
        $testRebind->assertOk()->assertJsonPath('ok', false)->assertJsonPath('error', 'host_blocked');

        // Valid Tableau Cloud PAT sign-in + metadata-only sync
        $signedOut = false;
        $this->upstream = function (Request $req) use (&$signedOut) {
            if (str_ends_with($req->url(), '/api/3.22/auth/signin')) {
                return Http::response([
                    'credentials' => ['token' => 'tab_tok_1', 'site' => ['id' => 'site-1', 'contentUrl' => 'acme']],
                ], 200);
            }
            if (str_ends_with($req->url(), '/api/3.22/auth/signout')) {
                $signedOut = true;

                return Http::response('', 204);
            }
            if (str_ends_with($req->url(), '/sites/site-1')) {
                return Http::response(['site' => ['id' => 'site-1', 'name' => 'Acme Site', 'state' => 'Active']], 200);
            }
            if (str_contains($req->url(), '/projects?')) {
                return Http::response(['projects' => ['project' => [['id' => 'proj-1', 'name' => 'Finance', 'updatedAt' => '2026-12-01T00:00:00Z']]]], 200);
            }
            if (str_contains($req->url(), '/workbooks?')) {
                return Http::response(['workbooks' => ['workbook' => [['id' => 'wb-1', 'name' => 'Revenue Deck', 'project' => ['name' => 'Finance'], 'owner' => ['name' => 'Carol'], 'updatedAt' => '2026-12-02T00:00:00Z']]]], 200);
            }
            if (str_contains($req->url(), '/views?')) {
                return Http::response(['views' => ['view' => [['id' => 'vw-1', 'name' => 'Q4 Summary', 'workbook' => ['name' => 'Revenue Deck'], 'owner' => ['name' => 'Carol'], 'updatedAt' => '2026-12-02T00:00:00Z']]]], 200);
            }
            if (str_contains($req->url(), '/datasources?')) {
                return Http::response(['datasources' => ['datasource' => [['id' => 'ds-1', 'name' => 'ERP Extract', 'type' => 'snowflake', 'isCertified' => true, 'owner' => ['name' => 'Dave'], 'updatedAt' => '2026-12-03T00:00:00Z']]]], 200);
            }

            return Http::response([], 404);
        };

        $create = $this->api('POST', 'analytics-connectors/tableau', [
            'name' => 'Tableau Cloud',
            'account_or_url' => 'https://10ax.online.tableau.com',
            'secret' => 'pat_secret_abc',
            'config' => ['token_name' => 'brain-ro', 'site_content_url' => 'acme', 'api_version' => '3.22'],
        ]);
        $create->assertStatus(201);
        $id = (string) $create->json('connection.id');

        $this->api('POST', "analytics-connectors/tableau/{$id}/test")->assertOk()->assertJsonPath('ok', true);
        $this->assertTrue($signedOut);

        $this->api('POST', "analytics-connectors/tableau/{$id}/sync")->assertStatus(202);
        $this->assertCount(5, $this->records(self::TENANT_A, 'tableau_%'));

        // Atomic sync claim rejects concurrent sync
        DB::table('hpbrain_analytics_connections')->where('id', $id)->update([
            'last_sync_status' => 'running',
            'updated_date' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->api('POST', "analytics-connectors/tableau/{$id}/sync")->assertStatus(409)->assertJsonPath('error', 'sync_active');
    }

    private function ephemeralPrivateKey(): string
    {
        $opts = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $cnf = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'extras'.DIRECTORY_SEPARATOR.'ssl'.DIRECTORY_SEPARATOR.'openssl.cnf';
        if (is_file($cnf)) {
            $opts['config'] = $cnf;
        }
        $res = openssl_pkey_new($opts);
        $this->assertNotFalse($res);
        $out = '';
        openssl_pkey_export($res, $out, null, $opts);

        return $out;
    }
}
