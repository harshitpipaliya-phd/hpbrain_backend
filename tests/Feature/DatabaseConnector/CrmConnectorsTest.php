<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\Crm\CrmClient;
use App\Domain\Crm\CrmRules;
use App\Domain\Crm\CrmService;
use App\Domain\DatabaseConnector\NetworkGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Group 3 CRM Connectors (Salesforce, HubSpot, Zoho CRM) with upstream APIs & DNS fully faked.
 * No real network requests or real databases are used.
 */
final class CrmConnectorsTest extends ConnectorTestCase
{
    /** @var array<int, array{0: string, 1: \Closure}> */
    private array $handlers = [];

    /** @var array<int, int> */
    private array $sleeps = [];

    /** @var array<string, array<int, string>> */
    private array $dns = [
        'login.salesforce.com' => ['13.108.242.1'],
        'test.salesforce.com' => ['13.108.242.2'],
        'acme.my.salesforce.com' => ['13.108.242.10'],
        'other.my.salesforce.com' => ['13.108.242.11'],
        'app.hubspot.com' => ['104.16.1.1'],
        'api.hubapi.com' => ['104.16.1.2'],
        'accounts.zoho.com' => ['136.143.186.1'],
        'accounts.zoho.in' => ['169.148.130.1'],
        'accounts.zoho.eu' => ['185.20.209.1'],
        'www.zohoapis.com' => ['136.143.186.2'],
        'www.zohoapis.in' => ['169.148.130.2'],
        'www.zohoapis.eu' => ['185.20.209.2'],
        'internal.my.salesforce.com' => ['10.0.0.5'],
        'rebind.my.salesforce.com' => ['13.108.242.10', '169.254.169.254'],
    ];

    private string $sfInstance = 'https://acme.my.salesforce.com';

    private string $zohoApiDomain = 'https://www.zohoapis.com';

    private int $oauthCalls = 0;

    private int $sfStatus = 200;

    /** @var array<int, array<string, mixed>> */
    private array $sfPage2 = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $sfRecords = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $hsRecords = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $zohoRecords = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('hpbrain_crm_settings')) {
            Schema::create('hpbrain_crm_settings', function ($t) {
                $t->string('tenant_id', 36);
                $t->string('service', 16);
                $t->string('client_id', 255);
                $t->text('client_secret_encrypted');
                $t->text('options_json')->nullable();
                $t->string('updated_by', 64);
                $t->timestamp('created_date')->nullable();
                $t->timestamp('updated_date')->nullable();
                $t->primary(['tenant_id', 'service']);
            });

            Schema::create('hpbrain_crm_connections', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('service', 16);
                $t->string('instance_url', 500)->nullable();
                $t->string('account_name', 255)->nullable();
                $t->string('account_email', 255)->nullable();
                $t->text('refresh_token_encrypted')->nullable();
                $t->text('scope_json')->nullable();
                $t->text('sync_state_encrypted')->nullable();
                $t->string('status', 24)->default('connected');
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

        config([
            'brain.crm.redirect_uri' => 'http://localhost/api/v1/crm/callback',
            'brain.crm.frontend_url' => 'http://app.test',
            'brain.crm.text_excerpt_chars' => 200,
        ]);
        $this->app['config']->set('queue.default', 'sync');

        $guard = new NetworkGuard(fn (string $h) => $this->dns[$h] ?? []);
        $this->app->instance(NetworkGuard::class, $guard);
        $this->app->instance(CrmClient::class, (new CrmClient($guard))->withSleeper(function (int $s): void {
            $this->sleeps[] = $s;
        }));

        $this->seedFixtures();
        $this->installHandlers();

        Http::fake(['*' => function (Request $req) {
            $url = rawurldecode($req->url());

            foreach ($this->handlers as [$pattern, $fn]) {
                if (preg_match($pattern, $url) === 1) {
                    return $fn($req);
                }
            }

            return Http::response(['error' => 'unmocked_url', 'url' => $url], 500);
        }]);
    }

    private function on(string $pattern, \Closure $fn): void
    {
        array_unshift($this->handlers, [$pattern, $fn]);
    }

    /** @return array<string, string> */
    private function queryOf(Request $req): array
    {
        parse_str((string) parse_url(rawurldecode($req->url()), PHP_URL_QUERY), $q);

        return $q;
    }

    private function seedFixtures(): void
    {
        $this->sfRecords = [
            'Opportunity' => [
                [
                    'Id' => '006SF001',
                    'Name' => 'Acme Enterprise Renewal',
                    'StageName' => 'Negotiation',
                    'Owner' => ['Name' => 'Alice Rep'],
                    'Amount' => 45000,
                    'LastModifiedDate' => '2026-12-10T10:00:00Z',
                    'Description' => '<p>Annual <b>renewal</b> for HQ</p>',
                ],
                [
                    'Id' => '006SF002',
                    'Name' => 'Beta Expansion',
                    'StageName' => 'Closed Won',
                    'Owner' => ['Name' => 'Bob Rep'],
                    'Amount' => 12000.5,
                    'LastModifiedDate' => '2026-12-11T12:00:00Z',
                    'Description' => str_repeat('X', 350),
                ],
            ],
            'Contact' => [
                [
                    'Id' => '003SF001',
                    'Title' => 'VP Operations',
                    'Department' => 'Operations',
                    'Account' => ['Name' => 'Acme Corp'],
                    'Owner' => ['Name' => 'Alice Rep'],
                    'LastModifiedDate' => '2026-12-10T09:00:00Z',
                    // Even if upstream unexpectedly includes PII, CrmNormalizer drops it.
                    'Email' => 'private.person@acme.example',
                    'Phone' => '+1-555-0100',
                ],
            ],
        ];

        $this->hsRecords = [
            'deals' => [
                [
                    'id' => 'hs-deal-1',
                    'properties' => [
                        'dealname' => 'Q4 Platform Deal',
                        'dealstage' => 'qualifiedtobuy',
                        'hubspot_owner_id' => 'owner-9',
                        'amount' => '32000',
                        'hs_lastmodifieddate' => '2026-12-12T08:00:00Z',
                        'description' => 'Multi-year platform subscription',
                        'email' => 'should.never.store@example.com',
                    ],
                ],
                [
                    'id' => 'hs-deal-2',
                    'properties' => [
                        'dealname' => 'Support Add-on',
                        'dealstage' => 'closedwon',
                        'hubspot_owner_id' => 'owner-10',
                        'amount' => '5000',
                        'hs_lastmodifieddate' => '2026-12-13T09:00:00Z',
                        'description' => '24x7 SLA',
                    ],
                ],
            ],
            'contacts' => [
                [
                    'id' => 'hs-contact-1',
                    'properties' => [
                        'jobtitle' => 'Director of IT',
                        'lifecyclestage' => 'customer',
                        'hubspot_owner_id' => 'owner-9',
                        'hs_lastmodifieddate' => '2026-12-12T08:30:00Z',
                        'email' => 'hidden@example.com',
                        'phone' => '999-888-7777',
                    ],
                ],
            ],
        ];

        $this->zohoRecords = [
            'Deals' => [
                [
                    'id' => 'zoho-deal-1',
                    'Deal_Name' => 'APAC Rollout',
                    'Stage' => 'Proposal',
                    'Owner' => ['name' => 'Priya', 'id' => 'z-u1'],
                    'Amount' => 75000,
                    'Modified_Time' => '2026-12-14T06:00:00+00:00',
                    'Description' => 'Regional CRM rollout',
                ],
            ],
            'Contacts' => [
                [
                    'id' => 'zoho-contact-1',
                    'Title' => 'Head of Procurement',
                    'Department' => 'Procurement',
                    'Account_Name' => ['name' => 'Zeta Ltd'],
                    'Owner' => ['name' => 'Priya'],
                    'Modified_Time' => '2026-12-14T07:00:00+00:00',
                    'Email' => 'do.not.store@zeta.example',
                ],
            ],
        ];
    }

    private function installHandlers(): void
    {
        $this->handlers = [
            // Salesforce OAuth token & revoke
            ['#https://(login|test)\.salesforce\.com/services/oauth2/token#', function (Request $req) {
                $this->oauthCalls++;

                if (($req['grant_type'] ?? '') === 'refresh_token') {
                    return Http::response([
                        'access_token' => 'sf-ACCESS-REFRESHED',
                        'instance_url' => $this->sfInstance,
                    ]);
                }

                return Http::response([
                    'access_token' => 'sf-ACCESS-TOKEN-1',
                    'refresh_token' => 'sf-REFRESH-TOKEN-1',
                    'instance_url' => $this->sfInstance,
                    'expires_in' => 7200,
                ]);
            }],
            ['#https://(login|test)\.salesforce\.com/services/oauth2/revoke#', fn () => Http::response('', 200)],

            // Salesforce SOQL query & queryMore
            ['#https://[a-z0-9.-]+salesforce\.com/services/data/v\d+\.\d+/query#', function (Request $req) {
                if ($this->sfStatus !== 200) {
                    return Http::response([['errorCode' => 'INVALID_SESSION_ID', 'message' => 'Session expired']], $this->sfStatus);
                }

                $url = rawurldecode($req->url());

                if (str_contains($url, '/query/cursor-page-2')) {
                    return Http::response([
                        'done' => true,
                        'records' => $this->sfPage2,
                    ]);
                }

                $q = $this->queryOf($req)['q'] ?? '';

                if (preg_match('/FROM\s+([A-Za-z]+)\s+WHERE\s+LastModifiedDate\s*>=\s*(\S+)/i', $q, $m) !== 1) {
                    return Http::response(['done' => true, 'records' => []]);
                }

                $obj = $m[1];
                $since = strtotime($m[2]) ?: 0;
                $list = array_values(array_filter(
                    $this->sfRecords[$obj] ?? [],
                    fn ($r) => (strtotime((string) ($r['LastModifiedDate'] ?? '')) ?: 0) >= $since
                ));

                if ($obj === 'Opportunity' && count($list) === 2) {
                    $this->sfPage2 = [$list[1]];

                    return Http::response([
                        'done' => false,
                        'nextRecordsUrl' => '/services/data/v60.0/query/cursor-page-2',
                        'records' => [$list[0]],
                    ]);
                }

                return Http::response(['done' => true, 'records' => $list]);
            }],

            // HubSpot OAuth token
            ['#https://api\.hubapi\.com/oauth/v1/token#', function (Request $req) {
                $this->oauthCalls++;

                if (($req['grant_type'] ?? '') === 'refresh_token') {
                    return Http::response([
                        'access_token' => 'hs-ACCESS-REFRESHED',
                        'refresh_token' => 'hs-REFRESH-NEW',
                        'expires_in' => 1800,
                    ]);
                }

                return Http::response([
                    'access_token' => 'hs-ACCESS-TOKEN-1',
                    'refresh_token' => 'hs-REFRESH-TOKEN-1',
                    'expires_in' => 1800,
                ]);
            }],

            // HubSpot CRM v3 search
            ['#https://api\.hubapi\.com/crm/v3/objects/([a-z]+)/search#', function (Request $req) {
                preg_match('#/crm/v3/objects/([a-z]+)/search#', $req->url(), $m);
                $obj = $m[1] ?? '';
                $body = $req->data();
                $sinceMs = (int) ($body['filterGroups'][0]['filters'][0]['value'] ?? 0);
                $after = $body['after'] ?? null;

                $all = array_values(array_filter($this->hsRecords[$obj] ?? [], function ($r) use ($sinceMs) {
                    $ts = strtotime((string) ($r['properties']['hs_lastmodifieddate'] ?? '')) ?: 0;

                    return ($ts * 1000) >= $sinceMs;
                }));

                if ($obj === 'deals' && count($all) > 1 && $after === null) {
                    return Http::response([
                        'results' => [$all[0]],
                        'paging' => ['next' => ['after' => 'hs-page-2']],
                    ]);
                }

                if ($obj === 'deals' && $after === 'hs-page-2') {
                    return Http::response(['results' => array_slice($all, 1)]);
                }

                return Http::response(['results' => $all]);
            }],

            // Zoho OAuth token & revoke
            ['#https://accounts\.zoho\.[a-z.]+/oauth/v2/token/revoke#', fn () => Http::response(['status' => 'success'])],
            ['#https://accounts\.zoho\.[a-z.]+/oauth/v2/token#', function (Request $req) {
                $this->oauthCalls++;

                if (($req['grant_type'] ?? '') === 'refresh_token') {
                    return Http::response([
                        'access_token' => 'zoho-ACCESS-REFRESHED',
                        'expires_in' => 3600,
                    ]);
                }

                return Http::response([
                    'access_token' => 'zoho-ACCESS-TOKEN-1',
                    'refresh_token' => 'zoho-REFRESH-TOKEN-1',
                    'api_domain' => $this->zohoApiDomain,
                    'expires_in' => 3600,
                ]);
            }],

            // Zoho CRM v6 records
            ['#https://www\.zohoapis\.[a-z.]+/crm/v6/([A-Za-z]+)#', function (Request $req) {
                preg_match('#/crm/v6/([A-Za-z]+)#', $req->url(), $m);
                $module = $m[1] ?? '';
                $q = $this->queryOf($req);
                $sinceHdr = $req->header('If-Modified-Since')[0] ?? '';
                $since = $sinceHdr !== '' ? (strtotime($sinceHdr) ?: 0) : 0;

                $all = array_values(array_filter(
                    $this->zohoRecords[$module] ?? [],
                    fn ($r) => (strtotime((string) ($r['Modified_Time'] ?? '')) ?: 0) >= $since
                ));

                if ($module === 'Deals' && count($all) > 0 && ($q['page_token'] ?? '') === '') {
                    return Http::response([
                        'data' => [$all[0]],
                        'info' => ['more_records' => count($all) > 1, 'next_page_token' => count($all) > 1 ? 'z-next-2' : null],
                    ]);
                }

                if ($module === 'Deals' && ($q['page_token'] ?? '') === 'z-next-2') {
                    return Http::response([
                        'data' => array_slice($all, 1),
                        'info' => ['more_records' => false],
                    ]);
                }

                return Http::response([
                    'data' => $all,
                    'info' => ['more_records' => false],
                ]);
            }],
        ];
    }

    private function saveCreds(string $service, array $extra = [], string $tenant = self::TENANT_A): void
    {
        $this->api('PUT', "crm/{$service}/credentials", $extra + [
            'client_id' => 'cid-'.$service,
            'client_secret' => 'CrmSecret!12345',
        ], $tenant)->assertOk();
    }

    private function connectService(string $service, array $extra = [], string $tenant = self::TENANT_A): string
    {
        $this->saveCreds($service, $extra, $tenant);
        $state = app('encrypter')->encryptString(json_encode([
            't' => $tenant,
            'u' => 'user-'.$tenant,
            's' => $service,
            'n' => 'nonce1',
            'exp' => time() + 300,
        ]));

        $this->get('/api/v1/crm/callback?code=authcode&state='.urlencode($state))
            ->assertRedirect("http://app.test/?crm=connected&service={$service}");

        return (string) DB::table('hpbrain_crm_connections')
            ->where('tenant_id', $tenant)
            ->where('service', $service)
            ->value('id');
    }

    /** @return array<string, array<string, mixed>> */
    private function payloads(string $service, string $tenant = self::TENANT_A): array
    {
        $out = [];

        foreach (DB::table('hpbrain_operational_records')->where('tenant_id', $tenant)->where('dataset', 'like', "crm_{$service}_%")->get() as $r) {
            $p = json_decode((string) $r->payload, true);
            $out[$p['_src_key']] = $p;
        }

        return $out;
    }

    // ---- Auth, permissions, tenant isolation, migration_pending -------------

    public function test_authenticated_routes_require_settings_manage_and_unknown_service_is_404(): void
    {
        $routes = [
            ['GET', 'crm'],
            ['PUT', 'crm/salesforce/credentials'],
            ['DELETE', 'crm/salesforce/credentials'],
            ['POST', 'crm/salesforce/connect'],
            ['PUT', 'crm/salesforce/scope'],
            ['POST', 'crm/salesforce/sync'],
            ['DELETE', 'crm/salesforce'],
        ];

        foreach ($routes as [$method, $uri]) {
            $this->api($method, $uri, [], self::TENANT_A, 'viewer')->assertStatus(403);
        }

        $this->assertContains($this->json('GET', '/api/v1/crm')->status(), [401, 403]);
        $this->api('POST', 'crm/pipedrive/connect')->assertStatus(404)->assertJsonPath('error', 'unknown_service');
    }

    public function test_missing_tables_degrade_to_409_migration_pending_without_sql_leak(): void
    {
        Schema::drop('hpbrain_crm_connections');
        Schema::drop('hpbrain_crm_settings');

        $this->api('GET', 'crm')->assertOk()
            ->assertJsonPath('ready', false)
            ->assertJsonPath('services.salesforce.credentials.can_save', false);

        $r = $this->api('PUT', 'crm/salesforce/credentials', ['client_id' => 'cid', 'client_secret' => 'CrmSecret!12345'])
            ->assertStatus(409)->assertJsonPath('error', 'migration_pending');
        $this->assertStringNotContainsStringIgnoringCase('sql', $r->getContent());

        $this->api('POST', 'crm/hubspot/connect')->assertStatus(409)->assertJsonPath('error', 'migration_pending');
        $this->api('PUT', 'crm/zohocrm/scope', ['objects' => ['Deals'], 'days_back' => 90])->assertStatus(409)->assertJsonPath('error', 'migration_pending');
        $this->api('DELETE', 'crm/salesforce')->assertOk();
    }

    public function test_credentials_encryption_options_and_tenant_isolation(): void
    {
        // Validation guards
        $this->api('PUT', 'crm/salesforce/credentials', ['client_id' => 'bad id!', 'client_secret' => 'CrmSecret!12345'])->assertStatus(422);
        $this->api('PUT', 'crm/salesforce/credentials', ['client_id' => 'cid', 'client_secret' => 'short'])->assertStatus(422);
        $this->api('PUT', 'crm/salesforce/credentials', ['client_id' => 'cid', 'client_secret' => 'CrmSecret!12345', 'env' => 'evil'])->assertStatus(422);
        $this->api('PUT', 'crm/zohocrm/credentials', ['client_id' => 'cid', 'client_secret' => 'CrmSecret!12345', 'dc' => 'ru'])->assertStatus(422);

        $res = $this->api('PUT', 'crm/salesforce/credentials', [
            'client_id' => 'sf-client-1',
            'client_secret' => 'SfSuperSecret!99',
            'env' => 'test',
        ])->assertOk();

        $res->assertJsonPath('services.salesforce.configured', true)
            ->assertJsonPath('services.salesforce.credentials.client_id', 'sf-client-1')
            ->assertJsonPath('services.salesforce.credentials.options.env', 'test');
        $this->assertStringNotContainsString('SfSuperSecret', $res->getContent());

        $stored = DB::table('hpbrain_crm_settings')->where('tenant_id', self::TENANT_A)->where('service', 'salesforce')->first();
        $this->assertStringNotContainsString('SfSuperSecret', (string) $stored->client_secret_encrypted);
        $this->assertSame('SfSuperSecret!99', app('encrypter')->decryptString($stored->client_secret_encrypted));

        // Authorize URL respects Salesforce sandbox 'test' env and HubSpot / Zoho DC hosts
        $sfUrl = (string) $this->api('POST', 'crm/salesforce/connect')->assertOk()->json('url');
        $this->assertStringStartsWith('https://test.salesforce.com/services/oauth2/authorize?', $sfUrl);
        $this->assertStringContainsString('scope=api+refresh_token', $sfUrl);
        $this->assertStringNotContainsString('SfSuperSecret', $sfUrl);

        $this->saveCreds('zohocrm', ['dc' => 'in']);
        $zohoUrl = (string) $this->api('POST', 'crm/zohocrm/connect')->assertOk()->json('url');
        $this->assertStringStartsWith('https://accounts.zoho.in/oauth/v2/auth?', $zohoUrl);
        $this->assertStringContainsString('scope=ZohoCRM.modules.READ', $zohoUrl);

        $this->saveCreds('hubspot');
        $hsUrl = (string) $this->api('POST', 'crm/hubspot/connect')->assertOk()->json('url');
        $this->assertStringStartsWith('https://app.hubspot.com/oauth/authorize?', $hsUrl);

        // Tenant B sees nothing and cannot disconnect Tenant A
        $this->connectService('hubspot', [], self::TENANT_A);
        $this->api('GET', 'crm', [], self::TENANT_B)
            ->assertOk()
            ->assertJsonPath('services.salesforce.configured', false)
            ->assertJsonPath('services.hubspot.connection', null);
        $this->api('DELETE', 'crm/hubspot', [], self::TENANT_B)->assertOk();
        $this->assertSame(1, DB::table('hpbrain_crm_connections')->where('tenant_id', self::TENANT_A)->count());
    }

    // ---- OAuth state & SSRF guards ------------------------------------------

    public function test_oauth_state_binding_expiry_and_denial_handling(): void
    {
        $this->saveCreds('hubspot');

        $forge = fn (array $o) => urlencode(app('encrypter')->encryptString(json_encode($o + [
            't' => self::TENANT_A,
            'u' => 'user-4',
            's' => 'hubspot',
            'n' => 'nonce',
            'exp' => time() + 300,
        ])));

        foreach (['state=garbage', 'state='.$forge(['exp' => time() - 10]), 'state='.$forge(['s' => 'unknown'])] as $bad) {
            $res = $this->get('/api/v1/crm/callback?code=abc&'.$bad);
            $loc = (string) $res->headers->get('Location');
            $this->assertStringContainsString('crm=error', $loc);
            $this->assertStringContainsString('reason=bad_state', $loc);
        }

        $this->assertSame(0, $this->oauthCalls);
        $this->get('/api/v1/crm/callback?error=access_denied')->assertRedirect('http://app.test/?crm=denied');
    }

    public function test_ssrf_guards_reject_bad_salesforce_instance_url_zoho_api_domain_and_bad_cursors(): void
    {
        $this->saveCreds('salesforce');
        $sfState = urlencode(app('encrypter')->encryptString(json_encode([
            't' => self::TENANT_A, 'u' => 'user-4', 's' => 'salesforce', 'n' => 'n', 'exp' => time() + 300,
        ])));

        foreach ([
            'http://acme.my.salesforce.com',
            'https://user:pass@acme.my.salesforce.com',
            'https://evil.example.com',
            'https://10.0.0.1',
            'https://internal.my.salesforce.com', // resolves to 10.0.0.5
            'https://rebind.my.salesforce.com',   // one IP is 169.254.169.254
        ] as $badInstance) {
            $this->sfInstance = $badInstance;
            $res = $this->get('/api/v1/crm/callback?code=abc&state='.$sfState);
            $this->assertStringContainsString('crm=error&service=salesforce&reason=invalid_instance_url', (string) $res->headers->get('Location'));
        }
        $this->assertSame(0, DB::table('hpbrain_crm_connections')->count());

        // Zoho api_domain rejection
        $this->saveCreds('zohocrm', ['dc' => 'com']);
        $zohoState = urlencode(app('encrypter')->encryptString(json_encode([
            't' => self::TENANT_A, 'u' => 'user-4', 's' => 'zohocrm', 'n' => 'n', 'exp' => time() + 300,
        ])));
        $this->zohoApiDomain = 'https://evil.zoho-phish.example';
        $res = $this->get('/api/v1/crm/callback?code=abc&state='.$zohoState);
        $this->assertStringContainsString('crm=error&service=zohocrm&reason=invalid_instance_url', (string) $res->headers->get('Location'));

        // Bad Salesforce queryMore cursor host is rejected
        $this->sfInstance = 'https://acme.my.salesforce.com';
        $this->expectException(\App\Domain\Crm\CrmException::class);
        CrmRules::validateSalesforceNextUrl('https://evil.salesforce.com/services/data/v60.0/query/123', 'https://acme.my.salesforce.com');
    }

    // ---- Scope, privacy-first sync, incremental checkpoints, idempotency ----

    public function test_salesforce_sync_paginates_enforces_privacy_and_is_idempotent(): void
    {
        $this->connectService('salesforce');
        $this->api('POST', 'crm/salesforce/sync')->assertStatus(422)->assertJsonPath('error', 'no_scope');
        $this->api('PUT', 'crm/salesforce/scope', ['objects' => ['CustomObject__c'], 'days_back' => 90])->assertStatus(422);

        $this->api('PUT', 'crm/salesforce/scope', ['objects' => ['Opportunity', 'Contact'], 'days_back' => 90])->assertOk();
        $this->api('POST', 'crm/salesforce/sync')->assertStatus(202);

        $conn = $this->api('GET', 'crm')->json('services.salesforce.connection');
        $this->assertSame('success', $conn['last_sync_status']);
        $this->assertSame(3, $conn['record_count']);

        $payloads = $this->payloads('salesforce');
        $this->assertCount(3, $payloads);

        $opp = $payloads['salesforce:Opportunity:006SF001'];
        $this->assertSame('Acme Enterprise Renewal', $opp['name_or_title']);
        $this->assertSame('Negotiation', $opp['stage_or_status']);
        $this->assertSame('Alice Rep', $opp['owner']);
        $this->assertSame('45000', $opp['amount']);
        $this->assertSame('Annual renewal for HQ', $opp['description_excerpt']);

        $opp2 = $payloads['salesforce:Opportunity:006SF002'];
        $this->assertSame(200, mb_strlen($opp2['description_excerpt']), 'description_excerpt is capped');

        // Privacy-first: no email/phone/address stored, even if upstream returned it
        $contact = $payloads['salesforce:Contact:003SF001'];
        $this->assertSame('VP Operations', $contact['name_or_title']);
        $this->assertArrayNotHasKey('email', $contact);
        $this->assertArrayNotHasKey('phone', $contact);
        $this->assertStringNotContainsString('private.person@acme.example', json_encode($payloads));

        // Incremental sync & idempotency: no duplicate records, new record gets added
        $this->api('POST', 'crm/salesforce/sync')->assertStatus(202);
        $this->assertSame(3, $this->api('GET', 'crm')->json('services.salesforce.connection.record_count'));

        $this->sfRecords['Opportunity'][] = [
            'Id' => '006SF003',
            'Name' => 'New Q1 Deal',
            'StageName' => 'Prospecting',
            'Owner' => ['Name' => 'Alice Rep'],
            'Amount' => 9000,
            'LastModifiedDate' => '2026-12-15T10:00:00Z',
            'Description' => 'Fresh opp',
        ];
        $this->api('POST', 'crm/salesforce/sync')->assertStatus(202);
        $this->assertSame(4, $this->api('GET', 'crm')->json('services.salesforce.connection.record_count'));

        // Tokens never appear in URLs or API responses
        foreach (Http::recorded() as [$req]) {
            $this->assertStringNotContainsString('sf-ACCESS', $req->url());
            $this->assertStringNotContainsString('sf-REFRESH', $req->url());
        }
    }

    public function test_hubspot_and_zoho_sync_paginate_and_enforce_privacy(): void
    {
        // HubSpot
        $this->connectService('hubspot');
        $this->api('PUT', 'crm/hubspot/scope', ['objects' => ['deals', 'contacts'], 'days_back' => 90])->assertOk();
        $this->api('POST', 'crm/hubspot/sync')->assertStatus(202);

        $hsConn = $this->api('GET', 'crm')->json('services.hubspot.connection');
        $this->assertSame('success', $hsConn['last_sync_status']);
        $this->assertSame(3, $hsConn['record_count']);

        $hsPayloads = $this->payloads('hubspot');
        $this->assertSame('Q4 Platform Deal', $hsPayloads['hubspot:deals:hs-deal-1']['name_or_title']);
        $this->assertSame('Director of IT', $hsPayloads['hubspot:contacts:hs-contact-1']['name_or_title']);
        $this->assertStringNotContainsString('hidden@example.com', json_encode($hsPayloads));
        $this->assertStringNotContainsString('999-888-7777', json_encode($hsPayloads));

        // Zoho CRM (EU DC)
        $this->zohoApiDomain = 'https://www.zohoapis.eu';
        $this->connectService('zohocrm', ['dc' => 'eu']);
        $this->api('PUT', 'crm/zohocrm/scope', ['objects' => ['Deals', 'Contacts'], 'days_back' => 180])->assertOk();
        $this->api('POST', 'crm/zohocrm/sync')->assertStatus(202);

        $zConn = $this->api('GET', 'crm')->json('services.zohocrm.connection');
        $this->assertSame('success', $zConn['last_sync_status']);
        $this->assertSame(2, $zConn['record_count']);

        $zPayloads = $this->payloads('zohocrm');
        $this->assertSame('APAC Rollout', $zPayloads['zohocrm:Deals:zoho-deal-1']['name_or_title']);
        $this->assertSame('Priya', $zPayloads['zohocrm:Deals:zoho-deal-1']['owner']);
        $this->assertStringNotContainsString('do.not.store@zeta.example', json_encode($zPayloads));
    }

    public function test_rate_limit_retry_token_refresh_overlap_refusal_and_disconnect(): void
    {
        $this->connectService('salesforce');
        $this->api('PUT', 'crm/salesforce/scope', ['objects' => ['Opportunity'], 'days_back' => 90])->assertOk();

        // 429 honoring Retry-After via injectable sleeper
        $left = 1;
        $this->on('#acme\.my\.salesforce\.com/services/data#', function () use (&$left) {
            if ($left-- > 0) {
                return Http::response('', 429, ['Retry-After' => '5']);
            }

            return Http::response(['done' => true, 'records' => [$this->sfRecords['Opportunity'][0]]]);
        });
        $this->api('POST', 'crm/salesforce/sync')->assertStatus(202);
        $this->assertSame([5], $this->sleeps);

        // Expired token triggers refresh and re-seals
        $sealed = json_decode(app('encrypter')->decryptString((string) DB::table('hpbrain_crm_connections')->value('refresh_token_encrypted')), true);
        DB::table('hpbrain_crm_connections')->update([
            'refresh_token_encrypted' => app('encrypter')->encryptString(json_encode(['a' => $sealed['a'], 'r' => $sealed['r'], 'e' => time() - 10])),
        ]);
        $this->api('POST', 'crm/salesforce/sync')->assertStatus(202);
        $reSealed = json_decode(app('encrypter')->decryptString((string) DB::table('hpbrain_crm_connections')->value('refresh_token_encrypted')), true);
        $this->assertSame('sf-ACCESS-REFRESHED', $reSealed['a']);

        // Overlapping sync refused with 409 sync_active
        DB::table('hpbrain_crm_connections')->update(['last_sync_status' => 'running', 'updated_date' => gmdate('Y-m-d H:i:s')]);
        $this->api('POST', 'crm/salesforce/sync')->assertStatus(409)->assertJsonPath('error', 'sync_active');
        $this->assertSame('syncing', $this->api('GET', 'crm')->json('services.salesforce.connection.status'));

        // Disconnect removes connection, keeps imported records
        DB::table('hpbrain_crm_connections')->update(['last_sync_status' => 'success']);
        $this->api('DELETE', 'crm/salesforce')->assertOk()->assertJsonPath('disconnected', true);
        $this->assertSame(0, DB::table('hpbrain_crm_connections')->count());
        $this->assertGreaterThanOrEqual(1, DB::table('hpbrain_operational_records')->where('dataset', 'like', 'crm_salesforce_%')->count());
    }
}
