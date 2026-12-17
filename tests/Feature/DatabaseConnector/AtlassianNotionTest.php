<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\AtlassianNotion\AtlassianClient;
use App\Domain\AtlassianNotion\NotionClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Group 2 connectors (Notion, Confluence Cloud, Jira Cloud) with all external APIs faked via Http::fake.
 * No real DB, no network calls, no real sleep (injectable sleepers record waits).
 */
final class AtlassianNotionTest extends ConnectorTestCase
{
    private const NOTION_TOKEN = 'ntn_SECRET_NOTION_TOKEN_12345';
    private const ATL_ACCESS = 'atl-access-token-secret';
    private const ATL_REFRESH = 'atl-refresh-token-secret';
    private const CLOUD_ID = '11111111-1111-4111-8111-111111111111';
    private const PAGE_ID_1 = '22222222-2222-4222-8222-222222222222';
    private const PAGE_ID_2 = '33333333-3333-4333-8333-333333333333';
    private const DB_ID_1 = '44444444-4444-4444-8444-444444444444';

    /** @var array<int, array{0: string, 1: \Closure}> */
    private array $handlers = [];

    /** @var array<int, int> */
    private array $notionSleeps = [];

    /** @var array<int, int> */
    private array $atlassianSleeps = [];

    private string $notionTokenMode = 'ok';
    private array $notionPages = [];
    private array $notionBlocks = [];
    private array $notionDbRows = [];

    private array $accessibleSites = [];
    private array $confluenceSpaces = [];
    private array $confluencePages = [];
    private array $jiraProjects = [];
    private array $jiraIssues = [];

    protected function setUp(): void
    {
        parent::setUp();

        $migration = require base_path('database/migrations/2026_12_18_020000_atlassian_notion_connectors.php');
        $migration->up();

        config([
            'brain.atlassian_notion.atlassian.redirect_uri' => 'http://localhost/api/v1/atlassian/callback',
            'brain.atlassian_notion.atlassian.frontend_url' => 'http://app.test',
        ]);
        $this->app['config']->set('queue.default', 'sync');

        $this->app->instance(NotionClient::class, (new NotionClient())->withSleeper(function (int $s): void {
            $this->notionSleeps[] = $s;
        }));
        $this->app->instance(AtlassianClient::class, (new AtlassianClient())->withSleeper(function (int $s): void {
            $this->atlassianSleeps[] = $s;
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
    private function q(Request $req): array
    {
        parse_str((string) parse_url(rawurldecode($req->url()), PHP_URL_QUERY), $q);

        return $q;
    }

    private function seedFixtures(): void
    {
        $this->notionPages = [
            self::PAGE_ID_1 => [
                'object' => 'page',
                'id' => self::PAGE_ID_1,
                'url' => 'https://www.notion.so/Runbook-2222',
                'created_time' => '2026-12-01T08:00:00.000Z',
                'last_edited_time' => '2026-12-10T10:00:00.000Z',
                'parent' => ['type' => 'workspace', 'workspace' => true],
                'properties' => [
                    'title' => ['type' => 'title', 'title' => [['plain_text' => 'Incident Runbook']]],
                    'Owner' => ['type' => 'rich_text', 'rich_text' => [['plain_text' => 'SRE Team']]],
                    'Status' => ['type' => 'status', 'status' => ['name' => 'Active']],
                ],
            ],
            self::PAGE_ID_2 => [
                'object' => 'page',
                'id' => self::PAGE_ID_2,
                'url' => 'https://www.notion.so/Task-3333',
                'created_time' => '2026-12-02T08:00:00.000Z',
                'last_edited_time' => '2026-12-11T12:00:00.000Z',
                'parent' => ['type' => 'database_id', 'database_id' => self::DB_ID_1],
                'properties' => [
                    'Name' => ['type' => 'title', 'title' => [['plain_text' => 'Rotate API Keys']]],
                    'Priority' => ['type' => 'select', 'select' => ['name' => 'P1']],
                ],
            ],
        ];
        $this->notionBlocks = [
            self::PAGE_ID_1 => [
                ['type' => 'heading_1', 'heading_1' => ['rich_text' => [['plain_text' => 'Escalation Steps']]]],
                ['type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => 'Check service health first.']]]],
                ['type' => 'bulleted_list_item', 'bulleted_list_item' => ['rich_text' => [['plain_text' => 'Verify database pool']]]],
                ['type' => 'numbered_list_item', 'numbered_list_item' => ['rich_text' => [['plain_text' => 'Notify on-call']]]],
                ['type' => 'to_do', 'to_do' => ['checked' => true, 'rich_text' => [['plain_text' => 'Confirm recovery']]]],
                ['type' => 'image', 'image' => ['type' => 'external']],
            ],
            self::PAGE_ID_2 => [
                ['type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => 'Rotate quarterly.']]]],
            ],
        ];
        $this->notionDbRows = [
            self::DB_ID_1 => [$this->notionPages[self::PAGE_ID_2]],
        ];

        $this->accessibleSites = [
            ['id' => self::CLOUD_ID, 'name' => 'Acme Engineering', 'url' => 'https://acme.atlassian.net', 'scopes' => ['read:confluence-content.all', 'read:jira-work']],
            ['id' => '../evil-site-id', 'name' => 'Malformed Site', 'url' => 'https://evil.example', 'scopes' => []],
        ];
        $this->confluenceSpaces = [
            '1001' => ['id' => '1001', 'key' => 'ENG', 'name' => 'Engineering', 'type' => 'global', 'status' => 'current'],
            '1002' => ['id' => '1002', 'key' => 'OPS', 'name' => 'Operations', 'type' => 'global', 'status' => 'current'],
        ];
        $this->confluencePages = [
            '1001' => [
                [
                    'id' => '5001',
                    'title' => 'Deployment Guide',
                    'status' => 'current',
                    'version' => ['number' => 2, 'createdAt' => '2026-12-10T09:00:00.000Z', 'authorId' => 'acc-1'],
                    'body' => ['storage' => ['value' => '<h1>Deploy</h1><p>Run <strong>migrations</strong> safely &amp; verify.</p><script>alert(1)</script>']],
                    '_links' => ['webui' => '/spaces/ENG/pages/5001'],
                ],
            ],
        ];
        $this->jiraProjects = [
            'ENG' => ['id' => '2001', 'key' => 'ENG', 'name' => 'Engineering', 'projectTypeKey' => 'software'],
            'OPS' => ['id' => '2002', 'key' => 'OPS', 'name' => 'Operations', 'projectTypeKey' => 'service_desk'],
        ];
        $this->jiraIssues = [
            [
                'key' => 'ENG-42',
                'fields' => [
                    'project' => ['key' => 'ENG'],
                    'summary' => 'Fix connector timeout',
                    'status' => ['name' => 'In Progress'],
                    'issuetype' => ['name' => 'Bug'],
                    'priority' => ['name' => 'High'],
                    'assignee' => ['displayName' => 'Ada Lovelace'],
                    'labels' => ['reliability', 'backend'],
                    'updated' => '2026-12-10T11:30:00.000+0000',
                    'description' => [
                        'type' => 'doc',
                        'content' => [
                            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Timeouts happen under load.']]],
                        ],
                    ],
                    'comment' => [
                        'comments' => [
                            [
                                'author' => ['displayName' => 'Bob'],
                                'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Reproduced locally.']]]]],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function installHandlers(): void
    {
        $this->handlers = [
            // Notion API
            ['#api\.notion\.com/v1/users/me$#', function () {
                if ($this->notionTokenMode === 'bad') {
                    return Http::response(['object' => 'error', 'status' => 401], 401);
                }

                return Http::response([
                    'object' => 'user',
                    'id' => 'bot-1',
                    'name' => 'Brain Reader',
                    'bot' => ['workspace_name' => 'Acme Notion'],
                ]);
            }],
            ['#api\.notion\.com/v1/search$#', function (Request $req) {
                $cursor = $req['start_cursor'] ?? null;
                if ($cursor === null) {
                    return Http::response([
                        'results' => [
                            $this->notionPages[self::PAGE_ID_1],
                        ],
                        'has_more' => true,
                        'next_cursor' => 'cur-2',
                    ]);
                }

                return Http::response([
                    'results' => [
                        [
                            'object' => 'database',
                            'id' => self::DB_ID_1,
                            'title' => [['plain_text' => 'Tasks DB']],
                            'url' => 'https://www.notion.so/db-4444',
                            'last_edited_time' => '2026-12-11T12:00:00.000Z',
                            'parent' => ['type' => 'workspace'],
                        ],
                    ],
                    'has_more' => false,
                    'next_cursor' => null,
                ]);
            }],
            ['#api\.notion\.com/v1/pages/([^/?]+)$#', function (Request $req) {
                preg_match('#/v1/pages/([^/?]+)$#', $req->url(), $m);
                $id = strtolower($m[1] ?? '');

                return isset($this->notionPages[$id])
                    ? Http::response($this->notionPages[$id])
                    : Http::response(['object' => 'error'], 404);
            }],
            ['#api\.notion\.com/v1/databases/([^/?]+)$#', function (Request $req) {
                preg_match('#/v1/databases/([^/?]+)$#', $req->url(), $m);
                $id = strtolower($m[1] ?? '');

                return $id === self::DB_ID_1
                    ? Http::response(['object' => 'database', 'id' => self::DB_ID_1, 'title' => [['plain_text' => 'Tasks DB']]])
                    : Http::response(['object' => 'error'], 404);
            }],
            ['#api\.notion\.com/v1/databases/([^/?]+)/query$#', function (Request $req) {
                preg_match('#/v1/databases/([^/?]+)/query$#', $req->url(), $m);
                $id = strtolower($m[1] ?? '');

                return Http::response([
                    'results' => $this->notionDbRows[$id] ?? [],
                    'has_more' => false,
                    'next_cursor' => null,
                ]);
            }],
            ['#api\.notion\.com/v1/blocks/([^/?]+)/children#', function (Request $req) {
                preg_match('#/v1/blocks/([^/?]+)/children#', rawurldecode($req->url()), $m);
                $id = strtolower($m[1] ?? '');

                return Http::response([
                    'results' => $this->notionBlocks[$id] ?? [],
                    'has_more' => false,
                    'next_cursor' => null,
                ]);
            }],

            // Atlassian OAuth + API
            ['#auth\.atlassian\.com/oauth/token$#', function (Request $req) {
                if (($req['grant_type'] ?? '') === 'refresh_token') {
                    return Http::response(['access_token' => 'atl-access-refreshed', 'refresh_token' => 'atl-refresh-rotated', 'expires_in' => 3600]);
                }

                return Http::response(['access_token' => self::ATL_ACCESS, 'refresh_token' => self::ATL_REFRESH, 'expires_in' => 3600, 'scope' => 'read:jira-work']);
            }],
            ['#api\.atlassian\.com/oauth/token/accessible-resources$#', fn () => Http::response($this->accessibleSites)],
            ['#api\.atlassian\.com/me$#', fn () => Http::response(['email' => 'admin@acme.test', 'name' => 'Acme Admin'])],
            ['#api\.atlassian\.com/ex/confluence/[^/]+/wiki/api/v2/spaces/([^/?]+)/pages#', function (Request $req) {
                preg_match('#/spaces/([^/?]+)/pages#', rawurldecode($req->url()), $m);
                $sid = $m[1] ?? '';

                return Http::response(['results' => $this->confluencePages[$sid] ?? [], '_links' => []]);
            }],
            ['#api\.atlassian\.com/ex/confluence/[^/]+/wiki/api/v2/spaces/([^/?]+)$#', function (Request $req) {
                preg_match('#/spaces/([^/?]+)$#', rawurldecode($req->url()), $m);
                $sid = $m[1] ?? '';

                return isset($this->confluenceSpaces[$sid])
                    ? Http::response($this->confluenceSpaces[$sid])
                    : Http::response(['message' => 'Not found'], 404);
            }],
            ['#api\.atlassian\.com/ex/confluence/[^/]+/wiki/api/v2/spaces#', fn () => Http::response([
                'results' => array_values($this->confluenceSpaces),
                '_links' => [],
            ])],
            ['#api\.atlassian\.com/ex/jira/[^/]+/rest/api/3/project/search#', fn () => Http::response([
                'values' => array_values($this->jiraProjects),
                'isLast' => true,
            ])],
            ['#api\.atlassian\.com/ex/jira/[^/]+/rest/api/3/project/([^/?]+)$#', function (Request $req) {
                preg_match('#/project/([^/?]+)$#', rawurldecode($req->url()), $m);
                $key = strtoupper($m[1] ?? '');

                return isset($this->jiraProjects[$key])
                    ? Http::response($this->jiraProjects[$key])
                    : Http::response(['errorMessages' => ['Not found']], 404);
            }],
            ['#api\.atlassian\.com/ex/jira/[^/]+/rest/api/3/search/jql#', fn () => Http::response([
                'issues' => $this->jiraIssues,
                'isLast' => true,
            ])],
        ];
    }

    // ---- Auth, Tenant Isolation & Migration Pending --------------------------

    public function test_auth_and_tenant_isolation_for_notion_and_atlassian(): void
    {
        $this->getJson('/api/v1/notion')->assertStatus(401);
        $this->getJson('/api/v1/atlassian')->assertStatus(401);
        $this->api('GET', 'notion', [], self::TENANT_A, 'viewer')->assertStatus(403);
        $this->api('GET', 'atlassian', [], self::TENANT_A, 'viewer')->assertStatus(403);

        // Tenant A connects Notion; Tenant B must not see Tenant A's connection.
        $this->api('PUT', 'notion/credentials', ['token' => self::NOTION_TOKEN], self::TENANT_A)->assertOk();
        $this->assertTrue($this->api('GET', 'notion', [], self::TENANT_A)->json('configured'));
        $this->assertFalse($this->api('GET', 'notion', [], self::TENANT_B)->json('configured'));
        $this->assertNull($this->api('GET', 'notion', [], self::TENANT_B)->json('connection'));
    }

    public function test_missing_tables_degrade_to_ready_false_and_409_migration_pending(): void
    {
        $migration = require base_path('database/migrations/2026_12_18_020000_atlassian_notion_connectors.php');
        $migration->down();

        $this->assertFalse(Schema::hasTable('hpbrain_notion_connections'));
        $this->assertFalse(Schema::hasTable('hpbrain_atlassian_connections'));
        $this->assertFalse(Schema::hasTable('hpbrain_atlassian_settings'));

        $this->api('GET', 'notion')->assertOk()->assertJsonPath('ready', false);
        $this->api('GET', 'atlassian')->assertOk()->assertJsonPath('ready', false);
        $this->api('PUT', 'notion/credentials', ['token' => self::NOTION_TOKEN])->assertStatus(409)->assertJsonPath('error', 'migration_pending');
        $this->api('PUT', 'atlassian/credentials', ['client_id' => 'cid-1', 'client_secret' => 'secret-12345'])->assertStatus(409)->assertJsonPath('error', 'migration_pending');
    }

    // ---- Notion Flow & Sync --------------------------------------------------

    public function test_notion_credentials_are_tested_sealed_and_never_returned(): void
    {
        $this->notionTokenMode = 'bad';
        $this->api('PUT', 'notion/credentials', ['token' => 'bad_token_12345'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'credentials_rejected');

        $this->notionTokenMode = 'ok';
        $res = $this->api('PUT', 'notion/credentials', ['token' => self::NOTION_TOKEN])->assertOk();
        $res->assertJsonPath('configured', true);
        $res->assertJsonPath('connection.workspace_name', 'Acme Notion');
        $this->assertStringNotContainsString(self::NOTION_TOKEN, $res->getContent());

        $rawEncrypted = (string) DB::table('hpbrain_notion_connections')->where('tenant_id', self::TENANT_A)->value('token_encrypted');
        $this->assertNotSame(self::NOTION_TOKEN, $rawEncrypted);
        $this->assertSame(self::NOTION_TOKEN, app('encrypter')->decryptString($rawEncrypted));

        // Clear credentials marks connection reauthorize; sync refuses with 401.
        $this->api('DELETE', 'notion/credentials')->assertOk()->assertJsonPath('configured', false);
        $this->api('POST', 'notion/sync')->assertStatus(401)->assertJsonPath('error', 'reauthorize');
    }

    public function test_notion_pages_pagination_scope_sync_incremental_and_429_retry(): void
    {
        $this->api('PUT', 'notion/credentials', ['token' => self::NOTION_TOKEN])->assertOk();

        // Paginated search returns both page and database.
        $pages = $this->api('GET', 'notion/pages')->assertOk()->json('pages');
        $this->assertCount(2, $pages);
        $this->assertSame('page', $pages[0]['object']);
        $this->assertSame('database', $pages[1]['object']);

        // Invalid UUID rejected; >20 items rejected.
        $this->api('PUT', 'notion/scope', ['items' => [['id' => 'not-a-uuid', 'type' => 'page']]])->assertStatus(422);
        $tooMany = array_map(fn ($i) => ['id' => sprintf('11111111-1111-4111-8111-%012d', $i), 'type' => 'page'], range(1, 21));
        $this->api('PUT', 'notion/scope', ['items' => $tooMany])->assertStatus(422);

        // Choose scope (1 page + 1 database).
        $this->api('PUT', 'notion/scope', [
            'items' => [
                ['id' => self::PAGE_ID_1, 'type' => 'page'],
                ['id' => self::DB_ID_1, 'type' => 'database'],
            ],
        ])->assertOk();

        // Inject a 429 on first block fetch to prove Retry-After sleeper is used.
        $attempts = 0;
        $this->on('#api\.notion\.com/v1/blocks/'.self::PAGE_ID_1.'/children#', function () use (&$attempts) {
            $attempts++;
            if ($attempts === 1) {
                return Http::response(['object' => 'error'], 429, ['Retry-After' => '3']);
            }

            return Http::response(['results' => $this->notionBlocks[self::PAGE_ID_1], 'has_more' => false, 'next_cursor' => null]);
        });

        $this->api('POST', 'notion/sync')->assertStatus(202);
        $this->assertSame([3], $this->notionSleeps);

        $state = $this->api('GET', 'notion')->assertOk()->json('connection');
        $this->assertSame('success', $state['last_sync_status']);
        $this->assertSame(2, $state['record_count']);

        $records = $this->records(self::TENANT_A, 'notion_%');
        $this->assertCount(2, $records);
        $p1 = json_decode((string) $records[0]['payload'], true);
        $this->assertSame('Incident Runbook', $p1['title']);
        $this->assertStringContainsString('Owner: SRE Team', $p1['properties_summary']);
        $this->assertStringContainsString('Escalation Steps', $p1['excerpt']);
        $this->assertStringContainsString('[x] Confirm recovery', $p1['excerpt']);
        $this->assertStringNotContainsString(self::NOTION_TOKEN, json_encode($records));

        // Second sync with unchanged timestamps does not duplicate records.
        $this->api('POST', 'notion/sync')->assertStatus(202);
        $this->assertCount(2, $this->records(self::TENANT_A, 'notion_%'));

        // Disconnect removes row while keeping imported records.
        $this->api('DELETE', 'notion')->assertOk()->assertJsonPath('disconnected', true);
        $this->assertNull($this->api('GET', 'notion')->json('connection'));
        $this->assertCount(2, $this->records(self::TENANT_A, 'notion_%'));
    }

    // ---- Confluence & Jira Flow ----------------------------------------------

    private function linkAtlassian(string $service): void
    {
        $this->api('PUT', 'atlassian/credentials', ['client_id' => 'atl-client-1', 'client_secret' => 'AtlassianSecret99'])->assertOk();
        $url = $this->api('POST', "atlassian/{$service}/connect")->assertOk()->json('url');
        $this->assertStringContainsString('auth.atlassian.com/authorize', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        $this->get('/api/v1/atlassian/callback?code=auth-code-1&state='.urlencode((string) $q['state']))
            ->assertRedirect('http://app.test/?atlassian=connected&service='.$service);
    }

    public function test_atlassian_oauth_callback_states_and_invalid_service(): void
    {
        $this->api('PUT', 'atlassian/credentials', ['client_id' => 'atl-client-1', 'client_secret' => 'AtlassianSecret99'])->assertOk();
        $this->api('POST', 'atlassian/unknown/connect')->assertStatus(404);

        $this->get('/api/v1/atlassian/callback?error=access_denied')
            ->assertRedirect('http://app.test/?atlassian=denied');

        $this->get('/api/v1/atlassian/callback?code=abc&state=tampered')
            ->assertRedirect('http://app.test/?atlassian=error&reason=bad_state');
    }

    public function test_confluence_sites_spaces_scope_sync_and_incremental(): void
    {
        $this->linkAtlassian('confluence');

        // Accessible resources drops malformed cloud ids.
        $sites = $this->api('GET', 'atlassian/confluence/sites')->assertOk()->json('sites');
        $this->assertCount(1, $sites);
        $this->assertSame(self::CLOUD_ID, $sites[0]['id']);

        $this->api('GET', 'atlassian/confluence/spaces?site_id=not-a-uuid')->assertStatus(422);
        $spaces = $this->api('GET', 'atlassian/confluence/spaces?site_id='.self::CLOUD_ID)->assertOk()->json('spaces');
        $this->assertCount(2, $spaces);

        $this->api('PUT', 'atlassian/confluence/scope', ['site_id' => self::CLOUD_ID, 'space_ids' => ['1001']])->assertOk();
        $this->api('POST', 'atlassian/confluence/sync')->assertStatus(202);

        $conn = $this->api('GET', 'atlassian')->assertOk()->json('services.confluence');
        $this->assertSame('success', $conn['last_sync_status']);
        $this->assertSame(1, $conn['record_count']);

        $records = $this->records(self::TENANT_A, 'confluence_%');
        $this->assertCount(1, $records);
        $payload = json_decode((string) $records[0]['payload'], true);
        $this->assertSame('Deployment Guide', $payload['title']);
        $this->assertStringContainsString('Run migrations safely & verify.', $payload['body_excerpt']);
        $this->assertStringNotContainsString('alert(1)', $payload['body_excerpt']);

        // Second sync with unchanged version/modified timestamp keeps record_count = 1.
        $this->api('POST', 'atlassian/confluence/sync')->assertStatus(202);
        $this->assertCount(1, $this->records(self::TENANT_A, 'confluence_%'));

        // Bumping version & modified timestamp upserts in place.
        $this->confluencePages['1001'][0]['version']['number'] = 3;
        $this->confluencePages['1001'][0]['version']['createdAt'] = '2026-12-12T09:00:00.000Z';
        $this->confluencePages['1001'][0]['body']['storage']['value'] = '<p>Updated runbook content.</p>';
        $this->api('POST', 'atlassian/confluence/sync')->assertStatus(202);

        $recordsAfter = $this->records(self::TENANT_A, 'confluence_%');
        $this->assertCount(1, $recordsAfter);
        $this->assertSame('Updated runbook content.', json_decode((string) $recordsAfter[0]['payload'], true)['body_excerpt']);
    }

    public function test_jira_projects_scope_sync_429_sleeper_and_disconnect(): void
    {
        $this->linkAtlassian('jira');

        $projects = $this->api('GET', 'atlassian/jira/sites')->assertOk()->json('sites');
        $this->assertCount(1, $projects);

        $list = $this->api('GET', 'atlassian/jira/projects?site_id='.self::CLOUD_ID)->assertOk()->json('projects');
        $this->assertCount(2, $list);

        $this->api('PUT', 'atlassian/jira/scope', ['site_id' => self::CLOUD_ID, 'project_keys' => ['ENG']])->assertOk();

        // Trigger a 429 Retry-After on Jira issue search.
        $calls = 0;
        $this->on('#api\.atlassian\.com/ex/jira/[^/]+/rest/api/3/search/jql#', function () use (&$calls) {
            $calls++;
            if ($calls === 1) {
                return Http::response(['message' => 'Too many requests'], 429, ['Retry-After' => '4']);
            }

            return Http::response(['issues' => $this->jiraIssues, 'isLast' => true]);
        });

        $this->api('POST', 'atlassian/jira/sync')->assertStatus(202);
        $this->assertSame([4], $this->atlassianSleeps);

        $conn = $this->api('GET', 'atlassian')->assertOk()->json('services.jira');
        $this->assertSame('success', $conn['last_sync_status']);
        $this->assertSame(1, $conn['record_count']);

        $records = $this->records(self::TENANT_A, 'jira_%');
        $this->assertCount(1, $records);
        $p = json_decode((string) $records[0]['payload'], true);
        $this->assertSame('ENG-42', $p['issue_key']);
        $this->assertSame('Fix connector timeout', $p['summary']);
        $this->assertSame('In Progress', $p['status']);
        $this->assertSame('Ada Lovelace', $p['assignee']);
        $this->assertSame('High', $p['priority']);
        $this->assertSame('reliability, backend', $p['labels']);
        $this->assertStringContainsString('Timeouts happen under load.', $p['description_excerpt']);
        $this->assertStringContainsString('Bob: Reproduced locally.', $p['comments_excerpt']);

        // Replacing Atlassian client_id marks active connections reauthorize.
        $this->api('PUT', 'atlassian/credentials', ['client_id' => 'atl-client-2', 'client_secret' => 'NewSecret99'])->assertOk();
        $this->assertSame('reauthorize', $this->api('GET', 'atlassian')->json('services.jira.status'));

        // Disconnect deletes row, keeps imported records.
        $this->api('DELETE', 'atlassian/jira')->assertOk()->assertJsonPath('disconnected', true);
        $this->assertNull($this->api('GET', 'atlassian')->json('services.jira'));
        $this->assertCount(1, $this->records(self::TENANT_A, 'jira_%'));
    }
}
