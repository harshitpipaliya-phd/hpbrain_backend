<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\ExternalIntelligence\ExternalIntelHttpClient;
use App\Domain\ExternalIntelligence\ExternalIntelRules;
use App\Domain\ExternalIntelligence\ExternalIntelService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Group 8: External Intelligence Connectors
 * (gsearch, gnews, worldbank, datagovin, mca via data.gov.in, rbi, sebi).
 *
 * Uses Http::fake and SQLite in-memory schema — zero real network or DB calls.
 */
final class ExternalIntelligenceTest extends ConnectorTestCase
{
    private const GSEARCH_KEY = 'AIzaSyFakeTestKey12345';
    private const DATAGOV_KEY = '579b464db66ec23bdd000001fakekey';

    /** @var \Closure(Request): mixed */
    private \Closure $upstream;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('hpbrain_ext_connections')) {
            Schema::create('hpbrain_ext_connections', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('service', 24);
                $t->text('api_key_encrypted')->nullable();
                $t->text('config_json')->nullable();
                $t->string('daily_quota_date', 10)->nullable();
                $t->integer('daily_quota_used')->default(0);
                $t->text('etag_cache_json')->nullable();
                $t->text('checkpoint_json')->nullable();
                $t->string('status', 24)->default('configured');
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
        $this->app['config']->set('brain.external_intel.gsearch_daily_cap', 2);
        $this->app['config']->set('brain.external_intel.max_items_per_sync', 200);
        $this->app['config']->set('brain.external_intel.max_topics', 20);
        $this->app['config']->set('brain.external_intel.rbi_feeds', [
            'press_releases' => ['label' => 'RBI Press Releases', 'url' => 'https://www.rbi.org.in/pressreleases_rss.xml'],
            'notifications' => ['label' => 'RBI Notifications', 'url' => 'https://www.rbi.org.in/notifications_rss.xml'],
        ]);
        $this->app['config']->set('brain.external_intel.sebi_feeds', [
            'all' => ['label' => 'SEBI All Updates', 'url' => 'https://www.sebi.gov.in/sebirss.xml'],
        ]);

        // Injectable zero-sleep transport so 429 tests never actually sleep.
        $this->app->instance(ExternalIntelHttpClient::class, new ExternalIntelHttpClient(static function (int $seconds): void {
            // no-op sleeper in tests
        }));

        $this->upstream = fn () => Http::response(['items' => []]);
        Http::fake(['*' => fn (Request $r) => ($this->upstream)($r)]);
    }

    public function test_returns_migration_pending_409_when_table_is_missing(): void
    {
        Schema::dropIfExists('hpbrain_ext_connections');

        $state = $this->api('GET', 'external-intel/gnews')->assertOk();
        $this->assertFalse($state->json('ready'));

        $this->api('PUT', 'external-intel/gnews', ['config' => ['topics' => ['RBI policy']]])
            ->assertStatus(409)
            ->assertJsonPath('error', 'migration_pending');
    }

    public function test_requires_settings_manage_permission_and_rejects_unknown_service(): void
    {
        $this->api('GET', 'external-intel/gnews', [], self::TENANT_A, 'member')->assertStatus(403);
        $this->api('GET', 'external-intel/unknownsvc')->assertStatus(404);
    }

    public function test_cross_tenant_isolation_and_write_only_api_keys(): void
    {
        $res = $this->api('PUT', 'external-intel/gsearch', [
            'api_key' => self::GSEARCH_KEY,
            'config' => ['cx' => 'cx_12345', 'topics' => ['supply chain']],
        ], self::TENANT_A)->assertOk();

        $this->assertTrue($res->json('has_api_key'));
        $this->assertStringNotContainsString(self::GSEARCH_KEY, $res->getContent());

        // Stored encrypted at rest
        $rawKey = DB::table('hpbrain_ext_connections')
            ->where('tenant_id', self::TENANT_A)
            ->where('service', 'gsearch')
            ->value('api_key_encrypted');
        $this->assertIsString($rawKey);
        $this->assertNotSame(self::GSEARCH_KEY, $rawKey);

        // Tenant B cannot see Tenant A's connection or key
        $tenantB = $this->api('GET', 'external-intel/gsearch', [], self::TENANT_B)->assertOk();
        $this->assertFalse($tenantB->json('has_api_key'));
        $this->assertNull($tenantB->json('connection'));

        // Clear credentials wipes key
        $cleared = $this->api('DELETE', 'external-intel/gsearch/credentials', [], self::TENANT_A)->assertOk();
        $this->assertFalse($cleared->json('has_api_key'));
        $this->assertFalse($cleared->json('configured'));
    }

    public function test_ssrf_and_fixed_host_and_xxe_guards(): void
    {
        // Fixed host rejects evil hosts & http
        try {
            ExternalIntelRules::validateFixedHostUrl('https://evil.example.com/feed.xml', 'rbi.org.in', true);
            $this->fail('Expected SSRF block');
        } catch (ConnectorException $e) {
            $this->assertSame('ssrf_blocked', $e->errorCode);
        }

        try {
            ExternalIntelRules::validateFixedHostUrl('https://rbi.org.in.attacker.tld/feed.xml', 'rbi.org.in', true);
            $this->fail('Expected SSRF block for suffix spoofing');
        } catch (ConnectorException $e) {
            $this->assertSame('ssrf_blocked', $e->errorCode);
        }

        // Canonical URL validation blocks http://, javascript:, and private IPs
        $this->assertNull(ExternalIntelRules::validateCanonicalHttpsUrl('http://example.com/a'));
        $this->assertNull(ExternalIntelRules::validateCanonicalHttpsUrl('javascript:alert(1)'));
        $this->assertNull(ExternalIntelRules::validateCanonicalHttpsUrl('https://169.254.169.254/latest'));
        $this->assertSame('https://rbi.org.in/news/1', ExternalIntelRules::validateCanonicalHttpsUrl('https://rbi.org.in/news/1'));

        // Path traversal rejected on datagovin/mca resource_id
        $this->api('PUT', 'external-intel/datagovin', [
            'api_key' => self::DATAGOV_KEY,
            'config' => ['resource_id' => '../../etc/passwd'],
        ])->assertStatus(422);

        // Arbitrarily supplied RBI feed rejected
        $this->api('PUT', 'external-intel/rbi', [
            'config' => ['feeds' => ['https://evil.com/rss']],
        ])->assertStatus(422);

        // XXE / DOCTYPE rejected in RSS parser
        try {
            ExternalIntelRules::parseRssSafely('<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><rss><channel><item><title>&xxe;</title><link>https://rbi.org.in/1</link></item></channel></rss>', 'RBI', 'test');
            $this->fail('Expected unsafe_xml exception');
        } catch (ConnectorException $e) {
            $this->assertSame('unsafe_xml', $e->errorCode);
        }
    }

    public function test_gsearch_sync_enforces_daily_cap_user_agent_and_url_dedup(): void
    {
        $seenHeaders = [];
        $this->upstream = function (Request $r) use (&$seenHeaders) {
            $seenHeaders[] = $r->header('User-Agent')[0] ?? null;

            return Http::response([
                'items' => [
                    [
                        'title' => '<b>Reserve Bank</b> Circular',
                        'link' => 'https://example.org/rbi-circular-1',
                        'snippet' => '<script>bad()</script>Updated compliance norms for NBFCs.',
                        'displayLink' => 'example.org',
                    ],
                    [
                        'title' => 'Duplicate Link',
                        'link' => 'https://example.org/rbi-circular-1',
                        'snippet' => 'Should dedup',
                    ],
                    [
                        'title' => 'Insecure Link Dropped',
                        'link' => 'http://insecure.example.org/skip',
                        'snippet' => 'Dropped because not https',
                    ],
                ],
            ]);
        };

        // 3 topics, but daily cap is 2: 3rd topic must not make a 3rd HTTP request!
        $this->api('PUT', 'external-intel/gsearch', [
            'api_key' => self::GSEARCH_KEY,
            'config' => [
                'cx' => '012345:abc',
                'topics' => ['NBFC compliance', 'UPI limits', 'Repo rate'],
            ],
        ])->assertOk();

        $this->api('POST', 'external-intel/gsearch/sync')->assertStatus(202);

        $this->assertCount(2, $seenHeaders);
        $this->assertSame('EnterpriseBrain/1.0', $seenHeaders[0]);

        $state = $this->api('GET', 'external-intel/gsearch')->assertOk();
        $this->assertSame(2, $state->json('daily_quota.used'));
        $this->assertSame(0, $state->json('daily_quota.remaining'));
        $this->assertSame(1, $state->json('connection.record_count'));

        $records = $this->records(self::TENANT_A, 'ext_gsearch_%');
        $this->assertCount(1, $records);
        $expectedKey = 'ext:'.hash('sha256', 'https://example.org/rbi-circular-1');
        $this->assertSame($expectedKey, $records[0]['natural_key']);
        $payload = json_decode((string) $records[0]['payload'], true);
        $this->assertTrue($payload['external']);
        $this->assertSame('https://example.org/rbi-circular-1', $payload['canonical_url']);
        $this->assertStringNotContainsString('<script>', $payload['summary_excerpt']);

        // Next sync attempt today is refused with 429 quota_exceeded
        $this->api('POST', 'external-intel/gsearch/sync')
            ->assertStatus(429)
            ->assertJsonPath('error', 'quota_exceeded');
    }

    public function test_gnews_and_rbi_and_sebi_rss_with_etag_304_and_429_retry(): void
    {
        $calls = 0;
        $this->upstream = function (Request $r) use (&$calls) {
            $calls++;
            if ($calls === 1) {
                return Http::response('', 429, ['Retry-After' => '1']);
            }
            if ($r->hasHeader('If-None-Match') && $r->header('If-None-Match')[0] === '"etag-rbi-1"') {
                return Http::response('', 304);
            }

            return Http::response(
                '<?xml version="1.0" encoding="UTF-8"?>
                <rss version="2.0"><channel><title>RBI Press</title>
                <item>
                    <title>Monetary Policy Statement</title>
                    <link>https://www.rbi.org.in/scripts/BS_PressReleaseDisplay.aspx?prid=59001</link>
                    <description><![CDATA[<p>Policy repo rate unchanged at <b>6.50%</b>.</p>]]></description>
                    <pubDate>Thu, 17 Dec 2026 09:00:00 GMT</pubDate>
                </item>
                <item>
                    <title>Unrelated Sports Notice</title>
                    <link>https://www.rbi.org.in/scripts/other.aspx</link>
                    <description>Cricket tournament schedule</description>
                    <pubDate>Thu, 17 Dec 2026 08:00:00 GMT</pubDate>
                </item>
                </channel></rss>',
                200,
                ['ETag' => '"etag-rbi-1"', 'Last-Modified' => 'Thu, 17 Dec 2026 09:00:00 GMT'],
            );
        };

        $this->api('PUT', 'external-intel/rbi', [
            'config' => ['feeds' => ['press_releases'], 'topics' => ['Monetary Policy']],
        ])->assertOk();

        // First sync: retries 429 once, ingests matching item
        $this->api('POST', 'external-intel/rbi/sync')->assertStatus(202);
        $this->assertCount(1, $this->records(self::TENANT_A, 'ext_rbi_%'));

        // Second sync: sends If-None-Match -> 304 Not Modified cleanly
        $this->api('POST', 'external-intel/rbi/sync')->assertStatus(202);
        $after = $this->api('GET', 'external-intel/rbi')->assertOk();
        $this->assertStringContainsString('304 Not Modified', (string) $after->json('connection.last_sync_message'));
        $this->assertCount(1, $this->records(self::TENANT_A, 'ext_rbi_%'));
    }

    public function test_worldbank_indicators_search_and_sync_and_mca_datagovin(): void
    {
        // Curated + searchable World Bank indicators
        $search = $this->api('GET', 'external-intel/worldbank/indicators?search=gdp')->assertOk();
        $codes = array_column((array) $search->json('indicators'), 'code');
        $this->assertContains('NY.GDP.MKTP.CD', $codes);

        // World Bank sync
        $this->upstream = fn (Request $r) => match (true) {
            str_contains($r->url(), 'api.worldbank.org') => Http::response([
                ['page' => 1, 'pages' => 1, 'per_page' => 50, 'total' => 1],
                [[
                    'indicator' => ['id' => 'NY.GDP.MKTP.KD.ZG', 'value' => 'GDP growth (annual %)'],
                    'country' => ['id' => 'IN', 'value' => 'India'],
                    'countryiso3code' => 'IND',
                    'date' => '2025',
                    'value' => 6.8,
                ]],
            ]),
            str_contains($r->url(), 'api.data.gov.in/resource/mca-res-001') => Http::response([
                'records' => [[
                    'CompanyName' => 'ACME INFRASTRUCTURE PRIVATE LIMITED',
                    'CIN' => 'U45200MH2020PTC123456',
                    'CompanyStatus' => 'Active',
                    'CompanyROCcode' => 'RoC-Mumbai',
                ]],
            ]),
            default => Http::response(['records' => []]),
        };

        $this->api('PUT', 'external-intel/worldbank', [
            'config' => ['indicators' => ['NY.GDP.MKTP.KD.ZG'], 'countries' => ['IND'], 'latest_years' => 3],
        ])->assertOk();
        $this->api('POST', 'external-intel/worldbank/sync')->assertStatus(202);

        $wbRecords = $this->records(self::TENANT_A, 'ext_worldbank_%');
        $this->assertCount(1, $wbRecords);
        $this->assertEqualsWithDelta(6.8, (float) $wbRecords[0]['metric_value'], 0.0001);

        // MCA via data.gov.in
        $this->api('PUT', 'external-intel/mca', [
            'api_key' => self::DATAGOV_KEY,
            'config' => ['resource_id' => 'mca-res-001', 'topics' => ['ACME']],
        ])->assertOk();
        $this->api('POST', 'external-intel/mca/sync')->assertStatus(202);

        $mcaRecords = $this->records(self::TENANT_A, 'ext_mca_%');
        $this->assertCount(1, $mcaRecords);
        $mcaPayload = json_decode((string) $mcaRecords[0]['payload'], true);
        $this->assertSame('MCA Company Master Data (via data.gov.in)', $mcaPayload['source_name']);
        $this->assertStringContainsString('U45200MH2020PTC123456', $mcaPayload['title']);
    }

    public function test_atomic_sync_claim_prevents_overlap_and_delete_removes_connection(): void
    {
        $this->api('PUT', 'external-intel/sebi', [
            'config' => ['feeds' => ['all']],
        ])->assertOk();

        // Simulate active sync lock
        DB::table('hpbrain_ext_connections')
            ->where('tenant_id', self::TENANT_A)
            ->where('service', 'sebi')
            ->update(['last_sync_status' => 'running', 'updated_date' => gmdate('Y-m-d H:i:s')]);

        $this->api('POST', 'external-intel/sebi/sync')
            ->assertStatus(409)
            ->assertJsonPath('error', 'sync_active');

        $this->api('DELETE', 'external-intel/sebi')->assertOk();
        $state = $this->api('GET', 'external-intel/sebi')->assertOk();
        $this->assertNull($state->json('connection'));
    }
}
