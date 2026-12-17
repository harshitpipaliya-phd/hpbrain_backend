<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\DatabaseConnector\NetworkGuard;
use App\Domain\HrIdentity\EntraClient;
use App\Domain\HrIdentity\HrHttpClient;
use App\Domain\HrIdentity\HrIdentityException;
use App\Domain\HrIdentity\HrIdentityRules;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Group 5: HR & Identity Connectors (Workday, Darwinbox, Okta, Microsoft Entra ID).
 * Uses Http::fake and a faked DNS resolver in NetworkGuard — no real network calls.
 */
final class HrIdentityConnectorsTest extends ConnectorTestCase
{
    private const WORKDAY_SECRET = 'wd_isu_password_secret';
    private const DARWIN_API_KEY = 'dbx_api_key_123';
    private const DARWIN_DATASET_KEY = 'dbx_dataset_key_456';
    private const OKTA_TOKEN = 'okta_ssws_token_789';
    private const ENTRA_CLIENT_ID = 'entra-client-id-111';
    private const ENTRA_CLIENT_SECRET = 'entra_client_secret_222';

    /** @var \Closure(Request): mixed */
    private \Closure $upstream;

    /** @var array<string, array<int, string>> */
    private array $dns = [
        'wd2-impl.workday.com' => ['93.184.216.40'],
        'acme.myworkday.com' => ['93.184.216.41'],
        'acme.darwinbox.in' => ['93.184.216.42'],
        'acme.darwinbox.com' => ['93.184.216.43'],
        'acme.okta.com' => ['93.184.216.44'],
        'acme.oktapreview.com' => ['93.184.216.45'],
        'acme.okta-emea.com' => ['93.184.216.46'],
        'internal.workday.com' => ['10.0.0.5'],
        'loopback.darwinbox.in' => ['127.0.0.1'],
        'rebind.okta.com' => ['93.184.216.44', '169.254.169.254'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('hpbrain_hr_connections')) {
            Schema::create('hpbrain_hr_connections', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('service', 24);
                $t->string('base_url', 500)->nullable();
                $t->string('auth_type', 24)->default('bearer');
                $t->string('username_or_key', 255)->nullable();
                $t->text('secret_encrypted')->nullable();
                $t->string('account_name', 255)->nullable();
                $t->text('scope_json')->nullable();
                $t->text('field_map_json')->nullable();
                $t->text('sync_state_encrypted')->nullable();
                $t->string('status', 24)->default('untested');
                $t->string('status_message', 500)->nullable();
                $t->dateTime('last_sync_at')->nullable();
                $t->string('last_sync_status', 24)->nullable();
                $t->string('last_sync_message', 500)->nullable();
                $t->integer('record_count')->default(0);
                $t->string('created_by', 64);
                $t->timestamp('created_date')->nullable();
                $t->timestamp('updated_date')->nullable();
                $t->unique(['tenant_id', 'service']);
            });
        }

        $this->app['config']->set('queue.default', 'sync');
        $this->app['config']->set('brain.hr_identity.frontend_url', 'http://localhost:5173');
        $this->app['config']->set('brain.hr_identity.max_pages', 50);
        $this->app['config']->set('brain.hr_identity.max_records_per_sync', 10000);
        $this->app->instance(NetworkGuard::class, new NetworkGuard(fn (string $h) => $this->dns[$h] ?? []));
        $this->upstream = fn () => Http::response(['Report_Entry' => []]);
        Http::fake(['*' => fn (Request $r) => ($this->upstream)($r)]);
    }

    public function test_auth_permissions_service_validation_and_tenant_isolation(): void
    {
        $this->getJson('/api/v1/hr-identity')->assertStatus(401);
        $this->api('GET', 'hr-identity', [], self::TENANT_A, 'viewer')->assertStatus(403);
        $this->api('PUT', 'hr-identity/workday', ['base_url' => 'https://wd2-impl.workday.com/ccx/service/customreport2/r', 'auth_type' => 'bearer', 'secret' => 'x'], self::TENANT_A, 'viewer')->assertStatus(403);

        // Unknown service returns 404 after permission check (no route regex).
        $this->api('PUT', 'hr-identity/bamboohr', ['base_url' => 'https://x.com'])->assertStatus(404)->assertJsonPath('error', 'unknown_service');
        $this->api('POST', 'hr-identity/bamboohr/test')->assertStatus(404);
        $this->api('DELETE', 'hr-identity/bamboohr')->assertStatus(404);

        // Tenant A saves Workday; Tenant B cannot see or trigger it.
        $this->api('PUT', 'hr-identity/workday', [
            'base_url' => 'https://wd2-impl.workday.com/ccx/service/customreport2/acme/isu/Workers?format=json',
            'auth_type' => 'basic',
            'username' => 'isu_reader',
            'secret' => self::WORKDAY_SECRET,
        ], self::TENANT_A)->assertOk();

        $aState = $this->api('GET', 'hr-identity', [], self::TENANT_A)->assertOk();
        $this->assertNotNull($aState->json('services.workday'));
        $this->assertStringNotContainsString(self::WORKDAY_SECRET, $aState->getContent());
        $this->assertArrayNotHasKey('secret_encrypted', $aState->json('services.workday'));

        $bState = $this->api('GET', 'hr-identity', [], self::TENANT_B)->assertOk();
        $this->assertNull($bState->json('services.workday'));
        $this->api('POST', 'hr-identity/workday/test', [], self::TENANT_B)->assertStatus(404);
    }

    public function test_missing_table_degrades_gracefully_to_migration_pending_409(): void
    {
        Schema::drop('hpbrain_hr_connections');

        $r = $this->api('GET', 'hr-identity')->assertOk()->assertJsonPath('ready', false);
        $this->assertStringNotContainsString('SQLSTATE', $r->getContent());

        foreach ([
            ['PUT', 'hr-identity/workday', ['base_url' => 'https://wd2-impl.workday.com/ccx/r', 'auth_type' => 'bearer', 'secret' => 'tok']],
            ['POST', 'hr-identity/workday/test', []],
            ['POST', 'hr-identity/entra/connect', []],
            ['POST', 'hr-identity/okta/sync', []],
        ] as [$method, $uri, $body]) {
            $resp = $this->api($method, $uri, $body)->assertStatus(409)->assertJsonPath('error', 'migration_pending');
            $this->assertStringNotContainsString('SQLSTATE', $resp->getContent());
        }

        $this->api('DELETE', 'hr-identity/workday')->assertOk()->assertJsonPath('disconnected', true);
    }

    public function test_ssrf_and_strict_host_allowlist_guards(): void
    {
        // Workday host & SSRF checks
        foreach ([
            'http://wd2-impl.workday.com/ccx/r',
            'https://user:pass@wd2-impl.workday.com/ccx/r',
            'https://workday.com.evil.com/ccx/r',
            'https://internal.workday.com/ccx/r',
        ] as $badUrl) {
            $this->api('PUT', 'hr-identity/workday', [
                'base_url' => $badUrl,
                'auth_type' => 'bearer',
                'secret' => 'tok',
            ])->assertStatus(422);
        }

        // Darwinbox host & SSRF checks
        foreach ([
            'http://acme.darwinbox.in',
            'https://acme.darwinbox.in/custom/path?x=1',
            'https://darwinbox.in.evil.com',
            'https://loopback.darwinbox.in',
        ] as $badUrl) {
            $this->api('PUT', 'hr-identity/darwinbox', [
                'base_url' => $badUrl,
                'api_key' => self::DARWIN_API_KEY,
                'dataset_key' => self::DARWIN_DATASET_KEY,
            ])->assertStatus(422);
        }

        // Okta host & DNS rebinding checks
        foreach ([
            'http://acme.okta.com',
            'https://acme.okta.com/api/v1/users',
            'https://evil.com',
            'https://rebind.okta.com',
        ] as $badUrl) {
            $this->api('PUT', 'hr-identity/okta', [
                'base_url' => $badUrl,
                'secret' => self::OKTA_TOKEN,
            ])->assertStatus(422);
        }

        // Okta Link header cross-host hijack must be refused
        $this->expectException(HrIdentityException::class);
        HrHttpClient::parseNextLink(
            ['Link' => ['<https://evil.okta.com/api/v1/users?after=1>; rel="next"']],
            'acme.okta.com',
        );
    }

    public function test_workday_preview_column_mapping_privacy_filter_and_idempotent_sync(): void
    {
        $this->upstream = fn (Request $r) => Http::response([
            'Report_Entry' => [
                [
                    'Worker_ID' => 'WD-101',
                    'Full_Name' => 'Asha Rao',
                    'Dept' => 'Engineering',
                    'Job_Title' => 'Staff Engineer',
                    'Office_Location' => 'Bengaluru',
                    'Worker_Status' => 'Active',
                    'Hire_Date' => '2023-04-15',
                    'Work_Email' => 'asha@acme.example',
                    'Base_Salary' => '180000',
                    'SSN' => '999-00-1111',
                ],
                [
                    'Worker_ID' => 'WD-102',
                    'Full_Name' => 'Rohan Mehta',
                    'Dept' => 'Operations',
                    'Job_Title' => 'Ops Lead',
                    'Office_Location' => 'Mumbai',
                    'Worker_Status' => 'Active',
                    'Hire_Date' => '2024-01-10',
                    'Work_Email' => 'rohan@acme.example',
                    'Base_Salary' => '140000',
                ],
            ],
        ]);

        $this->api('PUT', 'hr-identity/workday', [
            'base_url' => 'https://wd2-impl.workday.com/ccx/service/customreport2/acme/isu/Workers?format=json',
            'auth_type' => 'basic',
            'username' => 'isu_reader',
            'secret' => self::WORKDAY_SECRET,
        ])->assertOk();

        // Test returns non-PII columns and strips PII columns from sample
        $test = $this->api('POST', 'hr-identity/workday/test')->assertOk()->assertJsonPath('ok', true);
        $columns = $test->json('columns');
        $this->assertContains('Worker_ID', $columns);
        $this->assertContains('Full_Name', $columns);
        $this->assertNotContains('Work_Email', $columns);
        $this->assertNotContains('Base_Salary', $columns);
        $this->assertNotContains('SSN', $columns);
        $this->assertStringNotContainsString('asha@acme.example', $test->getContent());
        $this->assertStringNotContainsString('999-00-1111', $test->getContent());

        // Mapping a PII column or unknown target key is refused
        $this->api('PUT', 'hr-identity/workday', [
            'base_url' => 'https://wd2-impl.workday.com/ccx/service/customreport2/acme/isu/Workers?format=json',
            'auth_type' => 'basic',
            'field_map' => ['worker_id' => 'Worker_ID', 'salary' => 'Base_Salary'],
        ])->assertStatus(422);

        $this->api('PUT', 'hr-identity/workday', [
            'base_url' => 'https://wd2-impl.workday.com/ccx/service/customreport2/acme/isu/Workers?format=json',
            'auth_type' => 'basic',
            'field_map' => ['worker_id' => 'Worker_ID', 'name' => 'Work_Email'],
        ])->assertStatus(422)->assertJsonPath('error', 'pii_column_forbidden');

        // Valid minimal field mapping
        $this->api('PUT', 'hr-identity/workday', [
            'base_url' => 'https://wd2-impl.workday.com/ccx/service/customreport2/acme/isu/Workers?format=json',
            'auth_type' => 'basic',
            'field_map' => [
                'worker_id' => 'Worker_ID',
                'name' => 'Full_Name',
                'department' => 'Dept',
                'job_title' => 'Job_Title',
                'location' => 'Office_Location',
                'status' => 'Worker_Status',
                'hire_date' => 'Hire_Date',
            ],
        ])->assertOk();

        $this->api('POST', 'hr-identity/workday/sync')->assertStatus(202);
        $recs = $this->records(self::TENANT_A, 'hr_workday_%');
        $this->assertCount(2, $recs);
        $this->assertSame('worker:WD-101', $recs[0]['natural_key']);
        $this->assertSame('Asha Rao', $recs[0]['subject_ref']);
        $this->assertStringNotContainsString('asha@acme.example', (string) $recs[0]['payload']);
        $this->assertStringNotContainsString('180000', (string) $recs[0]['payload']);

        // Second sync upserts without duplicating
        $this->api('POST', 'hr-identity/workday/sync')->assertStatus(202);
        $this->assertCount(2, $this->records(self::TENANT_A, 'hr_workday_%'));
    }

    public function test_darwinbox_posts_only_to_hardcoded_endpoint_and_syncs_minimal_fields(): void
    {
        $seenUrls = [];
        $this->upstream = function (Request $r) use (&$seenUrls) {
            $seenUrls[] = [$r->method(), $r->url()];

            return Http::response([
                'status' => 1,
                'employee_data' => [
                    [
                        'emp_id' => 'DBX-1',
                        'full_name' => 'Kavya Nair',
                        'dept_name' => 'People Ops',
                        'designation_name' => 'HR Partner',
                        'office_city' => 'Hyderabad',
                        'employment_status' => 'Active',
                        'joining_date' => '2022-07-01',
                        'personal_email' => 'kavya@private.example',
                        'ctc' => '2200000',
                        'pan_number' => 'ABCDE1234F',
                    ],
                ],
            ]);
        };

        $this->api('PUT', 'hr-identity/darwinbox', [
            'base_url' => 'https://acme.darwinbox.in',
            'api_key' => self::DARWIN_API_KEY,
            'dataset_key' => self::DARWIN_DATASET_KEY,
            'field_map' => [
                'employee_id' => 'emp_id',
                'name' => 'full_name',
                'department' => 'dept_name',
                'designation' => 'designation_name',
                'location' => 'office_city',
                'status' => 'employment_status',
                'date_of_joining' => 'joining_date',
            ],
        ])->assertOk();

        $this->api('POST', 'hr-identity/darwinbox/test')->assertOk()->assertJsonPath('ok', true);
        $this->api('POST', 'hr-identity/darwinbox/sync')->assertStatus(202);

        foreach ($seenUrls as [$method, $url]) {
            $this->assertSame('POST', $method);
            $this->assertSame('https://acme.darwinbox.in/masterapi/employee', $url);
        }

        $recs = $this->records(self::TENANT_A, 'hr_darwinbox_%');
        $this->assertCount(1, $recs);
        $this->assertSame('worker:DBX-1', $recs[0]['natural_key']);
        $this->assertSame('Kavya Nair', $recs[0]['subject_ref']);
        $this->assertStringNotContainsString('kavya@private.example', (string) $recs[0]['payload']);
        $this->assertStringNotContainsString('ABCDE1234F', (string) $recs[0]['payload']);
    }

    public function test_okta_reads_minimal_users_and_groups_with_same_host_link_pagination(): void
    {
        $this->upstream = function (Request $r) {
            if (str_contains($r->url(), '/api/v1/users') && ! str_contains($r->url(), 'after=u2')) {
                return Http::response([
                    [
                        'id' => '00u1',
                        'status' => 'ACTIVE',
                        'lastLogin' => '2026-12-10T10:00:00.000Z',
                        'lastUpdated' => '2026-12-10T10:00:00.000Z',
                        'profile' => [
                            'displayName' => 'Dev One',
                            'department' => 'Platform',
                            'title' => 'Architect',
                            'email' => 'dev1@acme.example',
                            'mobilePhone' => '+919999999999',
                            'login' => 'dev1@acme.example',
                        ],
                        'credentials' => ['recovery_question' => ['question' => 'secret']],
                    ],
                ], 200, ['Link' => '<https://acme.okta.com/api/v1/users?after=u2>; rel="next"']);
            }

            if (str_contains($r->url(), 'after=u2')) {
                return Http::response([
                    [
                        'id' => '00u2',
                        'status' => 'ACTIVE',
                        'lastLogin' => '2026-12-11T12:00:00.000Z',
                        'lastUpdated' => '2026-12-11T12:00:00.000Z',
                        'profile' => [
                            'displayName' => 'Dev Two',
                            'department' => 'Security',
                            'title' => 'SecOps Lead',
                            'email' => 'dev2@acme.example',
                        ],
                    ],
                ]);
            }

            return Http::response([
                [
                    'id' => '00g1',
                    'profile' => ['name' => 'Engineering-All'],
                    '_embedded' => ['stats' => ['usersCount' => 42]],
                ],
            ]);
        };

        $this->api('PUT', 'hr-identity/okta', [
            'base_url' => 'https://acme.okta.com',
            'secret' => self::OKTA_TOKEN,
            'scope' => ['sync_users' => true, 'sync_groups' => true],
        ])->assertOk();

        $test = $this->api('POST', 'hr-identity/okta/test')->assertOk()->assertJsonPath('ok', true);
        $this->assertStringNotContainsString('dev1@acme.example', $test->getContent());
        $this->assertStringNotContainsString('9999999999', $test->getContent());

        $this->api('POST', 'hr-identity/okta/sync')->assertStatus(202);
        $recs = $this->records(self::TENANT_A, 'hr_okta_%');
        $this->assertCount(3, $recs);

        $allPayloads = implode(' ', array_map(fn ($r) => (string) $r['payload'], $recs));
        $this->assertStringNotContainsString('dev1@acme.example', $allPayloads);
        $this->assertStringNotContainsString('9999999999', $allPayloads);
        $this->assertStringContainsString('Engineering-All', $allPayloads);
        $this->assertStringContainsString('"member_count":"42"', $allPayloads);
    }

    public function test_entra_supports_direct_credentials_and_ms_settings_reuse_with_strict_select(): void
    {
        // 1. Direct Entra credentials saved on hr-identity/entra + OAuth + sync
        $this->api('PUT', 'hr-identity/entra', [
            'client_id' => self::ENTRA_CLIENT_ID,
            'client_secret' => self::ENTRA_CLIENT_SECRET,
            'directory' => 'organizations',
        ])->assertOk();

        $stateResp = $this->api('GET', 'hr-identity')->assertOk();
        $this->assertTrue($stateResp->json('entra.configured'));
        $this->assertSame('entra', $stateResp->json('entra.credentials.source'));
        $this->assertStringNotContainsString(self::ENTRA_CLIENT_SECRET, $stateResp->getContent());

        $connectUrl = $this->api('POST', 'hr-identity/entra/connect')->assertOk()->json('url');
        $this->assertStringStartsWith('https://login.microsoftonline.com/organizations/oauth2/v2.0/authorize?', $connectUrl);
        $this->assertStringContainsString('User.Read.All', $connectUrl);
        $this->assertStringContainsString('Group.Read.All', $connectUrl);
        $this->assertStringContainsString('Directory.Read.All', $connectUrl);

        parse_str((string) parse_url($connectUrl, PHP_URL_QUERY), $q);
        $oauthState = (string) ($q['state'] ?? '');

        $graphUrls = [];
        $this->upstream = function (Request $r) use (&$graphUrls) {
            if (str_contains($r->url(), '/oauth2/v2.0/token')) {
                return Http::response([
                    'access_token' => 'entra_access_1',
                    'refresh_token' => 'entra_refresh_1',
                    'expires_in' => 3600,
                ]);
            }

            $graphUrls[] = $r->url();

            if (str_contains($r->url(), '/v1.0/organization')) {
                return Http::response(['value' => [['id' => 'org-1', 'displayName' => 'Acme Corp']]]);
            }

            if (str_contains($r->url(), '/v1.0/users')) {
                return Http::response([
                    'value' => [[
                        'id' => 'u-100',
                        'displayName' => 'Meera Patel',
                        'department' => 'Finance',
                        'jobTitle' => 'Controller',
                        'accountEnabled' => true,
                    ]],
                ]);
            }

            return Http::response([
                'value' => [[
                    'id' => 'g-200',
                    'displayName' => 'Finance-Leadership',
                ]],
            ]);
        };

        // Public callback
        $cb = $this->get('/api/v1/hr-identity/entra/callback?code=auth_code_1&state='.urlencode($oauthState));
        $cb->assertRedirect('http://localhost:5173/?hr=connected&service=entra');

        // Denied & tampered callback states
        $this->get('/api/v1/hr-identity/entra/callback?error=access_denied')->assertRedirect('http://localhost:5173/?hr=denied&service=entra');
        $this->get('/api/v1/hr-identity/entra/callback?code=x&state=tampered')->assertRedirect('http://localhost:5173/?hr=error&service=entra&reason=bad_state');

        $this->api('POST', 'hr-identity/entra/sync')->assertStatus(202);
        $recs = $this->records(self::TENANT_A, 'hr_entra_%');
        $this->assertCount(2, $recs);

        $userUrls = array_values(array_filter($graphUrls, fn (string $u) => str_contains($u, '/v1.0/users')));
        $this->assertNotEmpty($userUrls);
        $this->assertStringContainsString('id%2CdisplayName%2Cdepartment%2CjobTitle%2CaccountEnabled', $userUrls[0]);
        $this->assertStringNotContainsString('mail', $userUrls[0]);
        $this->assertStringNotContainsString('mobilePhone', $userUrls[0]);
        $this->assertStringNotContainsString('businessPhones', $userUrls[0]);
        $this->assertStringNotContainsString('userPrincipalName', $userUrls[0]);

        // 2. Reuse hpbrain_ms_settings for Tenant B when present
        if (! Schema::hasTable('hpbrain_ms_settings')) {
            Schema::create('hpbrain_ms_settings', function ($t) {
                $t->string('tenant_id', 36)->primary();
                $t->string('client_id', 255);
                $t->text('client_secret_encrypted');
                $t->string('directory', 255)->default('organizations');
                $t->string('updated_by', 64);
                $t->timestamp('created_date')->nullable();
                $t->timestamp('updated_date')->nullable();
            });
        }

        DB::table('hpbrain_ms_settings')->insert([
            'tenant_id' => self::TENANT_B,
            'client_id' => 'ms-shared-client-id',
            'client_secret_encrypted' => app('encrypter')->encryptString('ms_shared_secret'),
            'directory' => 'contoso.onmicrosoft.com',
            'updated_by' => 'admin',
        ]);

        $bState = $this->api('GET', 'hr-identity', [], self::TENANT_B)->assertOk();
        $this->assertTrue($bState->json('entra.configured'));
        $this->assertSame('microsoft_settings', $bState->json('entra.credentials.source'));
        $this->assertSame('ms-shared-client-id', $bState->json('entra.credentials.client_id'));
    }

    public function test_atomic_sync_lock_and_429_retry_after_sleeper(): void
    {
        $this->api('PUT', 'hr-identity/okta', [
            'base_url' => 'https://acme.okta.com',
            'secret' => self::OKTA_TOKEN,
        ])->assertOk();

        // Simulate active running sync lock
        DB::table('hpbrain_hr_connections')
            ->where('tenant_id', self::TENANT_A)
            ->where('service', 'okta')
            ->update(['last_sync_status' => 'running', 'updated_date' => gmdate('Y-m-d H:i:s')]);

        $this->api('POST', 'hr-identity/okta/sync')->assertStatus(409)->assertJsonPath('error', 'sync_active');

        // Verify injectable sleeper handles 429 Retry-After without real sleeping
        $slept = [];
        $attempts = 0;
        $this->upstream = function () use (&$attempts) {
            $attempts++;

            if ($attempts === 1) {
                return Http::response(['error' => 'rate_limited'], 429, ['Retry-After' => '4']);
            }

            return Http::response([]);
        };

        $client = app(HrHttpClient::class)->withSleeper(function (int $s) use (&$slept): void {
            $slept[] = $s;
        });
        $res = $client->get('https://acme.okta.com/api/v1/users');
        $this->assertSame(200, $res['status']);
        $this->assertSame([4], $slept);

        // Verify EntraClient rejects off-host @odata.nextLink
        $this->expectException(HrIdentityException::class);
        HrIdentityRules::validatePaginationUrl('https://evil.example.com/v1.0/users', EntraClient::GRAPH_HOST);
    }
}
