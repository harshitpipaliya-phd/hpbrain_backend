<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\Microsoft\MicrosoftGraphClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/** OneDrive + Teams on the shared Microsoft infrastructure, Microsoft fully faked (Http::fake, no network). */
final class MicrosoftOneDriveTeamsTest extends ConnectorTestCase
{
    private const GRAPH = 'https://graph.microsoft.com/v1.0';
    private const DRIVE = 'b!ME1';
    private const T1 = '11111111-aaaa-bbbb-cccc-000000000001';
    private const T2 = '22222222-aaaa-bbbb-cccc-000000000002';
    private const CH1 = '19:ch1abc@thread.tacv2';
    private const CH2 = '19:ch2abc@thread.tacv2';

    /** @var array<int, array{0: string, 1: \Closure}> */
    private array $handlers = [];
    /** @var array<int, int> */
    private array $sleeps = [];
    private int $tokenCalls = 0;
    private bool $rotate = false;
    private string $meEmail = 'ada@contoso.example';

    /** @var array<int, array<string, mixed>> */
    private array $odItems = [];
    /** @var array<int, array<string, mixed>> */
    private array $odChanges = [];
    private bool $odGone = false;
    /** @var array<string, string> */
    private array $contents = [];
    /** @var array<string, string> */
    private array $redirects = [];

    /** @var array<string, array<int, array<string, mixed>>> channel id => messages */
    private array $msgs = [];
    /** @var array<string, array<int, array<string, mixed>>> */
    private array $msgChanges = [];
    /** @var array<string, array<int, array<string, mixed>>> parent id => replies */
    private array $replies = [];
    private bool $noDelta = false;
    private bool $tmGone = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('hpbrain_ms_connections')) {
            Schema::create('hpbrain_ms_connections', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('service', 16);
                $t->string('account_email')->nullable();
                $t->string('account_name')->nullable();
                $t->text('refresh_token_encrypted')->nullable();
                $t->text('scope_json')->nullable();
                $t->text('delta_state_encrypted')->nullable();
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

        if (! Schema::hasTable('hpbrain_ms_settings')) {
            Schema::create('hpbrain_ms_settings', function ($t) {
                $t->string('tenant_id', 36)->primary();
                $t->string('client_id');
                $t->text('client_secret_encrypted');
                $t->string('directory')->default('organizations');
                $t->string('updated_by', 64);
                $t->timestamp('created_date')->nullable();
                $t->timestamp('updated_date')->nullable();
            });
        }

        config([
            'brain.microsoft.client_id' => 'client-guid', 'brain.microsoft.client_secret' => 'csecret-value', 'brain.microsoft.directory' => 'organizations',
            'brain.microsoft.redirect_uri' => 'http://localhost/api/v1/microsoft/callback', 'brain.microsoft.frontend_url' => 'http://app.test',
        ]);
        $this->app['config']->set('queue.default', 'sync');
        $this->app->instance(MicrosoftGraphClient::class, (new MicrosoftGraphClient())->withSleeper(function (int $s): void {
            $this->sleeps[] = $s;
        }));

        $this->fixtures();
        $this->handlers();
        Http::fake(['*' => function (Request $req) {
            $url = rawurldecode($req->url());

            foreach ($this->handlers as [$pattern, $fn]) {
                if (preg_match($pattern, $url) === 1) {
                    return $fn($req);
                }
            }

            return Http::response(['error' => ['code' => 'unmocked', 'message' => $url]], 500);
        }]);
    }

    // ---- fake Microsoft ------------------------------------------------------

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

    private function ago(int $hours): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', time() - $hours * 3600);
    }

    private function fixtures(): void
    {
        $this->odItems = [
            ['id' => 'ROOT', 'name' => 'root', 'folder' => [], 'parentReference' => []],
            ['id' => 'F-A', 'name' => 'Projects', 'folder' => [], 'parentReference' => ['id' => 'ROOT']],
            ['id' => 'F-B', 'name' => 'Private', 'folder' => [], 'parentReference' => ['id' => 'ROOT']],
            $this->file('f1', 'plan.txt', 'F-A', 10, 'text/plain'),
            $this->file('f2', 'deck.pptx', 'F-A', 900, 'application/vnd.ms-powerpoint'),
            $this->file('f3', 'diary.md', 'F-B', 10, 'text/markdown'),
            $this->file('f4', 'big.csv', 'F-A', 3_000_000, 'text/csv'),
        ];
        $this->odChanges = [];
        $this->contents = ['f1' => 'Q1 plan: ship OneDrive.', 'f3' => 'secret diary', 'f4' => 'never fetched'];
        $this->msgs = [
            self::CH1 => [
                ['id' => '1001', 'messageType' => 'message', 'createdDateTime' => $this->ago(30), 'lastModifiedDateTime' => $this->ago(30), 'subject' => 'Release', 'from' => ['user' => ['id' => 'u-1', 'displayName' => 'Ada']],
                    'body' => ['contentType' => 'html', 'content' => '<p>Ship <b>it</b> &amp; go</p><script>alert(1)</script>'], 'webUrl' => 'https://teams.microsoft.com/l/message/1001'],
                ['id' => '1002', 'messageType' => 'systemEventMessage', 'createdDateTime' => $this->ago(29), 'lastModifiedDateTime' => $this->ago(29), 'from' => null, 'body' => ['contentType' => 'html', 'content' => '<systemEventMessage/>']],
                ['id' => '1003', 'messageType' => 'message', 'createdDateTime' => $this->ago(28), 'lastModifiedDateTime' => $this->ago(27), 'deletedDateTime' => $this->ago(27), 'from' => ['user' => ['id' => 'u-2', 'displayName' => 'Bob']], 'body' => ['contentType' => 'text', 'content' => 'oops']],
                ['id' => '1004', 'messageType' => 'message', 'createdDateTime' => $this->ago(26), 'lastModifiedDateTime' => $this->ago(26), 'from' => ['user' => ['id' => 'u-2', 'displayName' => 'Bob']], 'body' => ['contentType' => 'text', 'content' => 'Plain text']],
            ],
            self::CH2 => [],
        ];
        $this->msgChanges = [];
        $this->replies = ['1001' => [
            ['id' => '2001', 'replyToId' => '1001', 'messageType' => 'message', 'createdDateTime' => $this->ago(25), 'lastModifiedDateTime' => $this->ago(25), 'from' => ['user' => ['id' => 'u-3', 'displayName' => 'Cy']], 'body' => ['contentType' => 'text', 'content' => 'Agreed']],
            ['id' => '2002', 'replyToId' => '1001', 'messageType' => 'message', 'createdDateTime' => $this->ago(24), 'lastModifiedDateTime' => $this->ago(24), 'from' => ['user' => ['id' => 'u-1', 'displayName' => 'Ada']], 'body' => ['contentType' => 'text', 'content' => 'Done']],
        ], '1004' => [
            ['id' => '2003', 'replyToId' => '1004', 'messageType' => 'message', 'createdDateTime' => $this->ago(23), 'lastModifiedDateTime' => $this->ago(23), 'from' => ['user' => ['id' => 'u-3', 'displayName' => 'Cy']], 'body' => ['contentType' => 'text', 'content' => 'Second thread reply']],
        ]];
    }

    /** @return array<string, mixed> */
    private function file(string $id, string $name, string $parent, int $size, string $mime): array
    {
        return ['id' => $id, 'name' => $name, 'size' => $size, 'file' => ['mimeType' => $mime], 'lastModifiedDateTime' => '2026-12-01T10:00:00Z',
            'webUrl' => 'https://contoso-my.sharepoint.com/personal/ada/'.$name, 'parentReference' => ['id' => $parent]];
    }

    private function handlers(): void
    {
        $this->handlers = [
            ['#login\.microsoftonline\.com/.+/oauth2/v2\.0/token#', function (Request $req) {
                $this->tokenCalls++;
                $refresh = ($req['grant_type'] ?? '') === 'authorization_code' ? 'rt-SECRET' : ($this->rotate ? 'rt-ROTATED' : null);

                return Http::response(array_filter(['access_token' => 'at-'.$this->tokenCalls, 'refresh_token' => $refresh, 'expires_in' => 3600]));
            }],
            ['#/v1\.0/me(\?|$)#', fn () => Http::response(['displayName' => 'Ada', 'mail' => $this->meEmail])],
            // OneDrive
            ['#/v1\.0/me/drive(\?|$)#', fn () => Http::response(['id' => self::DRIVE, 'name' => 'OneDrive'])],
            ['#/v1\.0/drives/b!ME1/root/children#', fn () => Http::response(['value' => [
                ['id' => 'F-A', 'name' => 'Projects', 'folder' => []], ['id' => 'f1', 'name' => 'plan.txt', 'file' => []], ['id' => 'F-B', 'name' => 'Private', 'folder' => []],
            ]])],
            ['#/v1\.0/drives/b!ME1/items/F-A/children#', fn () => Http::response(['value' => [['id' => 'F-AA', 'name' => 'Sub', 'folder' => []]]])],
            ['#/v1\.0/drives/b!ME1/items/F-A(\?|$)#', fn () => Http::response(['id' => 'F-A', 'name' => 'Projects', 'folder' => [], 'parentReference' => ['path' => '/drive/root:']])],
            ['#/v1\.0/drives/b!ME1/items/f1(\?|$)#', fn () => Http::response(['id' => 'f1', 'name' => 'plan.txt', 'file' => []])],
            ['#/v1\.0/drives/b!ME1/items/[^/]+/content$#', function (Request $req) {
                preg_match('#/items/([^/]+)/content#', rawurldecode($req->url()), $m);

                if (isset($this->redirects[$m[1]])) {
                    return Http::response('', 302, ['Location' => $this->redirects[$m[1]]]);
                }

                return isset($this->contents[$m[1]]) ? Http::response($this->contents[$m[1]]) : Http::response('', 404);
            }],
            ['#/v1\.0/drives/b!ME1/root/delta#', function (Request $req) {
                $q = $this->q($req);
                $g = self::GRAPH.'/drives/'.self::DRIVE.'/root/delta';

                if (isset($q['token'])) {
                    return $this->odGone ? Http::response([], 410) : Http::response(['value' => $this->odChanges, '@odata.deltaLink' => $g.'?token=D2']);
                }

                return Http::response(['value' => $this->odItems, '@odata.deltaLink' => $g.'?token=D1']);
            }],
            ['#^https://contoso-my\.sharepoint\.com/download#', fn () => Http::response('via redirect')],
            // Teams
            ['#/v1\.0/me/joinedTeams#', fn () => Http::response(['value' => [['id' => self::T1, 'displayName' => 'Engineering'], ['id' => self::T2, 'displayName' => 'Operations']]])],
            ['#/v1\.0/teams/'.self::T1.'/channels(\?|$)#', fn () => Http::response(['value' => [['id' => self::CH1, 'displayName' => 'General'], ['id' => self::CH2, 'displayName' => 'Releases']]])],
            ['#/v1\.0/teams/'.self::T2.'/channels(\?|$)#', fn () => Http::response(['value' => []])],
            ['#/v1\.0/teams/[^/]+/channels/([^/]+)/messages/([^/]+)/replies#', function (Request $req) {
                preg_match('#/messages/([^/]+)/replies#', rawurldecode($req->url()), $m);

                return Http::response(['value' => $this->replies[$m[1]] ?? []]);
            }],
            ['#/v1\.0/teams/[^/]+/channels/([^/]+)/messages/delta#', function (Request $req) {
                if ($this->noDelta) {
                    return Http::response(['error' => ['code' => 'NotSupported']], 400);
                }

                preg_match('#/channels/([^/]+)/messages/delta#', rawurldecode($req->url()), $m);
                $q = $this->q($req);
                $link = self::GRAPH.'/teams/'.self::T1.'/channels/'.$m[1].'/messages/delta';

                if (isset($q['$deltatoken'])) {
                    return $this->tmGone ? Http::response([], 410) : Http::response(['value' => $this->msgChanges[$m[1]] ?? [], '@odata.deltaLink' => $link.'?$deltatoken=TD2']);
                }

                return Http::response(['value' => $this->msgs[$m[1]] ?? [], '@odata.deltaLink' => $link.'?$deltatoken=TD1']);
            }],
            ['#/v1\.0/teams/[^/]+/channels/([^/]+)/messages(\?|$)#', function (Request $req) {
                preg_match('#/channels/([^/]+)/messages#', rawurldecode($req->url()), $m);

                return Http::response(['value' => array_reverse($this->msgs[$m[1]] ?? [])]);
            }],
            ['#/v1\.0/teams/[^/]+/channels/([^/?]+)(\?|$)#', function (Request $req) {
                preg_match('#/channels/([^/?]+)#', rawurldecode($req->url()), $m);

                return in_array($m[1], [self::CH1, self::CH2], true) ? Http::response(['id' => $m[1], 'displayName' => $m[1] === self::CH1 ? 'General' : 'Releases']) : Http::response([], 404);
            }],
            ['#/v1\.0/teams/'.self::T1.'(\?|$)#', fn () => Http::response(['id' => self::T1, 'displayName' => 'Engineering'])],
        ];
    }

    // ---- helpers -------------------------------------------------------------

    private function link(string $service, string $tenant = self::TENANT_A): string
    {
        $state = app('encrypter')->encryptString(json_encode(['t' => $tenant, 'u' => 'user-'.$tenant, 's' => $service, 'n' => 'x', 'exp' => time() + 300]));
        $this->get('/api/v1/microsoft/callback?code=abc&state='.urlencode($state))->assertRedirect('http://app.test/?microsoft=connected&service='.$service);

        return (string) DB::table('hpbrain_ms_connections')->where('tenant_id', $tenant)->where('service', $service)->value('id');
    }

    private function chooseTeams(?array $channels = null, int $days = 90, string $tenant = self::TENANT_A): \Illuminate\Testing\TestResponse
    {
        return $this->api('PUT', 'microsoft/teams/scope', ['channels' => $channels ?? [['team_id' => self::T1, 'channel_id' => self::CH1]], 'days_back' => $days], $tenant);
    }

    /** @return array<string, array<string, mixed>> payloads keyed by _src_key */
    private function payloads(string $service, string $tenant = self::TENANT_A): array
    {
        $out = [];

        foreach (DB::table('hpbrain_operational_records')->where('tenant_id', $tenant)->where('dataset', 'like', $service.'_%')->get() as $r) {
            $p = json_decode((string) $r->payload, true);
            $out[$p['_src_key']] = $p;
        }

        return $out;
    }

    /** @return array<int, string> */
    private function urls(string $needle): array
    {
        return array_values(array_filter(Http::recorded()->map(fn ($p) => rawurldecode($p[0]->url()))->values()->all(), fn ($u) => str_contains($u, $needle)));
    }

    private function state(string $service, string $tenant = self::TENANT_A): ?array
    {
        $sealed = DB::table('hpbrain_ms_connections')->where('tenant_id', $tenant)->where('service', $service)->value('delta_state_encrypted');

        return $sealed ? json_decode(app('encrypter')->decryptString($sealed), true) : null;
    }

    private function conn(string $service, string $tenant = self::TENANT_A): array
    {
        return (array) $this->api('GET', 'microsoft', [], $tenant)->json('services.'.$service);
    }

    // ---- wiring ---------------------------------------------------------------

    public function test_state_lists_the_new_services_and_scopes_are_minimal_and_read_only(): void
    {
        $this->api('GET', 'microsoft')->assertOk()->assertJsonPath('services.onedrive', null)->assertJsonPath('services.teams', null)
            ->assertJsonPath('services.sharepoint', null)->assertJsonPath('services.outlook', null);

        $od = (string) $this->api('POST', 'microsoft/onedrive/connect')->assertOk()->json('url');
        $tm = (string) $this->api('POST', 'microsoft/teams/connect')->assertOk()->json('url');
        parse_str((string) parse_url($od, PHP_URL_QUERY), $a);
        parse_str((string) parse_url($tm, PHP_URL_QUERY), $b);
        $this->assertSame(['offline_access', 'User.Read', 'Files.Read.All'], explode(' ', $a['scope']));
        $this->assertSame(['offline_access', 'User.Read', 'Team.ReadBasic.All', 'Channel.ReadBasic.All', 'ChannelMessage.Read.All'], explode(' ', $b['scope']));

        $this->link('onedrive');
        $this->link('teams');
        $this->api('GET', 'microsoft')->assertJsonPath('services.onedrive.service', 'onedrive')->assertJsonPath('services.teams.status', 'connected')->assertJsonPath('services.sharepoint', null);
        $this->api('GET', 'microsoft/onedrive/folders', [], self::TENANT_A, 'viewer')->assertStatus(403);
        $this->api('PUT', 'microsoft/teams/scope', [], self::TENANT_A, 'viewer')->assertStatus(403);
    }

    // ---- OneDrive ---------------------------------------------------------------

    public function test_onedrive_browse_and_scope_use_the_users_own_drive_and_verify_the_folder(): void
    {
        $this->api('GET', 'microsoft/onedrive/folders')->assertStatus(404)->assertJsonPath('error', 'not_connected');
        $this->link('onedrive');

        $this->api('GET', 'microsoft/onedrive/folders')->assertOk()->assertJsonPath('parent', 'root')->assertJsonPath('drive.id', self::DRIVE)
            ->assertJsonCount(2, 'folders')->assertJsonPath('folders.0.name', 'Private');
        $this->api('GET', 'microsoft/onedrive/folders?parent=F-A')->assertOk()->assertJsonPath('folders.0.id', 'F-AA');
        $this->api('GET', 'microsoft/onedrive/folders?parent=../x')->assertStatus(422);

        // A drive id in the request is ignored: the scope always carries the user's own drive from /me/drive.
        $this->api('PUT', 'microsoft/onedrive/scope', ['drive_id' => 'b!OTHER', 'folder_id' => 'F-A', 'folder_name' => 'LIES', 'folder_path' => '/lies'])->assertOk()
            ->assertJsonPath('connection.scope.drive_id', self::DRIVE)->assertJsonPath('connection.scope.folder_name', 'Projects')->assertJsonPath('connection.scope.folder_path', '/Projects');
        $this->api('PUT', 'microsoft/onedrive/scope', ['folder_id' => 'f1'])->assertStatus(422)->assertJsonPath('error', 'not_a_folder');
        $this->api('PUT', 'microsoft/onedrive/scope', ['folder_id' => 'bad id'])->assertStatus(422);
        $this->api('PUT', 'microsoft/onedrive/scope', [])->assertOk()->assertJsonPath('connection.scope.folder_id', null);   // whole drive
    }

    public function test_onedrive_sync_imports_text_only_for_text_files_filters_by_folder_and_never_duplicates(): void
    {
        $id = $this->link('onedrive');
        $this->api('POST', 'microsoft/onedrive/sync')->assertStatus(422)->assertJsonPath('error', 'no_scope');
        $this->api('PUT', 'microsoft/onedrive/scope', ['folder_id' => 'F-A'])->assertOk();

        $this->api('POST', 'microsoft/onedrive/sync')->assertStatus(202)->assertJsonPath('connection.service', 'onedrive');

        $dataset = 'onedrive_'.substr(str_replace('-', '', $id), 0, 8).'_files';
        $this->assertSame(3, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->where('dataset', $dataset)->count(), 'only files inside Projects');
        $p = $this->payloads('onedrive');
        $this->assertArrayNotHasKey('item:f3', $p, 'the other folder is out of scope');
        $this->assertSame('Q1 plan: ship OneDrive.', $p['item:f1']['text']);
        $this->assertSame('', $p['item:f2']['text'], 'office files: no text');
        $this->assertSame('', $p['item:f4']['text'], 'over 2 MB: not downloaded');
        $this->assertSame([], array_filter($this->urls('/items/'), fn ($u) => str_contains($u, '/f2/') || str_contains($u, '/f3/') || str_contains($u, '/f4/')));
        $this->assertSame('onedrive:'.$id, DB::table('hpbrain_data_sources')->where('tenant_id', self::TENANT_A)->value('source_key'));

        $saved = $this->state('onedrive');
        $this->assertSame(self::DRIVE, $saved['drive_id']);
        $this->assertSame('F-A', $saved['folder_id']);
        $this->assertStringNotContainsString('token=D1', (string) DB::table('hpbrain_ms_connections')->value('delta_state_encrypted'), 'the cursor is stored sealed');

        // Incremental: only the delta link is read; the changed file is updated in place, a removal is counted, not propagated.
        $this->odChanges = [$this->file('f1', 'plan.txt', 'F-A', 10, 'text/plain'), ['id' => 'f2', 'deleted' => []]];
        $this->contents['f1'] = 'Q1 plan: revised.';
        $this->api('POST', 'microsoft/onedrive/sync')->assertStatus(202);
        $this->assertSame(3, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->where('dataset', $dataset)->count());
        $this->assertSame('Q1 plan: revised.', $this->payloads('onedrive')['item:f1']['text']);
        $this->assertNotEmpty($this->urls('root/delta?token=D1'));
        $this->assertStringContainsString('1 removed upstream', (string) $this->conn('onedrive')['last_sync_message']);
        $this->assertArrayHasKey('item:f2', $this->payloads('onedrive'));
    }

    public function test_onedrive_downloads_follow_only_microsoft_hosts_without_the_token_and_a_410_restarts(): void
    {
        $this->link('onedrive');
        $this->api('PUT', 'microsoft/onedrive/scope', [])->assertOk();
        $this->odItems = [
            $this->file('f1', 'a.txt', 'ROOT', 10, 'text/plain'), $this->file('f2', 'b.txt', 'ROOT', 10, 'text/plain'),
            $this->file('f3', 'c.txt', 'ROOT', 10, 'text/plain'),
        ];
        $this->redirects = ['f1' => 'https://contoso-my.sharepoint.com/download?x=1', 'f2' => 'https://evil.example/steal', 'f3' => 'http://contoso-my.sharepoint.com/download'];
        $this->api('POST', 'microsoft/onedrive/sync')->assertStatus(202);

        $p = $this->payloads('onedrive');
        $this->assertSame('via redirect', $p['item:f1']['text']);
        $this->assertSame('', $p['item:f2']['text']);
        $this->assertSame('', $p['item:f3']['text']);
        $this->assertSame([], $this->urls('evil.example'));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://contoso-my.sharepoint.com/download') && ! $r->hasHeader('Authorization'));

        $this->odGone = true;
        $this->api('POST', 'microsoft/onedrive/sync')->assertStatus(202);
        $this->assertStringContainsString('full resync', (string) $this->conn('onedrive')['last_sync_message']);
    }

    // ---- Teams ----------------------------------------------------------------------

    public function test_teams_channels_are_listed_flat_and_the_scope_is_validated_and_verified(): void
    {
        $this->link('teams');
        $list = $this->api('GET', 'microsoft/teams/channels')->assertOk()->json('channels');
        $this->assertSame([
            ['team_id' => self::T1, 'team_name' => 'Engineering', 'channel_id' => self::CH1, 'channel_name' => 'General'],
            ['team_id' => self::T1, 'team_name' => 'Engineering', 'channel_id' => self::CH2, 'channel_name' => 'Releases'],
        ], $list);

        $one = ['team_id' => self::T1, 'channel_id' => self::CH1];
        $this->chooseTeams([])->assertStatus(422);
        $this->chooseTeams(array_fill(0, 11, $one))->assertStatus(422);
        $this->chooseTeams([['team_id' => 'a/b', 'channel_id' => self::CH1]])->assertStatus(422);
        $this->chooseTeams([['team_id' => self::T1, 'channel_id' => '19:x@thread/../..']])->assertStatus(422);
        $this->chooseTeams([['team_id' => self::T1]])->assertStatus(422);
        $this->chooseTeams([$one], 45)->assertStatus(422);
        $this->chooseTeams([['team_id' => self::T1, 'channel_id' => '19:nope@thread.tacv2']])->assertStatus(404);   // not a channel this account can read
        $this->assertNull($this->conn('teams')['scope']);

        $this->chooseTeams([$one, $one, ['team_id' => self::T1, 'channel_id' => self::CH2]], 30)->assertOk()
            ->assertJsonPath('connection.scope.days_back', 30)->assertJsonCount(2, 'connection.scope.channels')
            ->assertJsonPath('connection.scope.channels.0.channel_name', 'General')->assertJsonPath('connection.scope.channels.0.team_name', 'Engineering');
    }

    public function test_teams_sync_skips_system_and_deleted_strips_html_includes_replies_and_never_duplicates(): void
    {
        $id = $this->link('teams');
        $this->api('POST', 'microsoft/teams/sync')->assertStatus(422)->assertJsonPath('error', 'no_scope');
        $this->chooseTeams()->assertOk();
        $this->api('POST', 'microsoft/teams/sync')->assertStatus(202)->assertJsonPath('connection.service', 'teams');

        $dataset = 'teams_'.substr(str_replace('-', '', $id), 0, 8).'_messages';
        $this->assertSame(5, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->where('dataset', $dataset)->count(), '1001, 1004 and their three replies');
        $p = $this->payloads('teams');
        $k = 'tm:'.self::CH1.':';
        $this->assertArrayNotHasKey($k.'1002', $p, 'system events are skipped');
        $this->assertArrayNotHasKey($k.'1003', $p, 'deleted messages are skipped');
        $this->assertStringContainsString('Ship it & go', $p[$k.'1001']['text']);
        $this->assertStringNotContainsString('alert', $p[$k.'1001']['text']);
        $this->assertStringNotContainsString('<b>', $p[$k.'1001']['text']);
        $this->assertSame('Ada', $p[$k.'1001']['sender']);
        $this->assertSame('u-1', $p[$k.'1001']['sender_id']);
        $this->assertSame('General', $p[$k.'1001']['channel']);
        $this->assertSame('Engineering', $p[$k.'1001']['team']);
        $this->assertSame('message', $p[$k.'1001']['kind']);
        $this->assertSame('reply', $p[$k.'2001']['kind']);
        $this->assertSame('Agreed', $p[$k.'2001']['text']);
        $this->assertSame('https://teams.microsoft.com/l/message/1001', $p[$k.'1001']['web_link']);
        $this->assertSame($id, $p[$k.'1001']['_src_connection']);
        $this->assertStringContainsString('1 system event', (string) $this->conn('teams')['last_sync_message']);
        $this->assertStringContainsString('1 deleted message', (string) $this->conn('teams')['last_sync_message']);
        $this->assertSame(0, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_B)->count());

        // Incremental: only the saved delta link is read; replies come back only for the changed thread; no duplicates.
        $this->msgChanges[self::CH1] = [array_merge($this->msgs[self::CH1][3], ['body' => ['contentType' => 'text', 'content' => 'Plain text, edited']])];
        $repliesBefore = count($this->urls('/replies'));
        $this->api('POST', 'microsoft/teams/sync')->assertStatus(202);
        $this->assertNotEmpty($this->urls('$deltatoken=TD1'));
        $this->assertSame(5, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->where('dataset', $dataset)->count());
        $this->assertSame('Plain text, edited', $this->payloads('teams')[$k.'1004']['text']);
        $this->assertSame(1, count($this->urls('/replies')) - $repliesBefore, 'replies fetched for the one changed thread only');
    }

    public function test_reply_fetching_is_bounded(): void
    {
        config(['brain.microsoft.max_thread_fetches' => 1]);
        $this->link('teams');
        $this->chooseTeams()->assertOk();
        $this->api('POST', 'microsoft/teams/sync')->assertStatus(202);

        $this->assertCount(1, $this->urls('/replies'));
        $this->assertStringContainsString('first 1 changed threads', (string) $this->conn('teams')['last_sync_message']);
        $p = $this->payloads('teams');
        $this->assertArrayHasKey('tm:'.self::CH1.':2001', $p);
        $this->assertArrayNotHasKey('tm:'.self::CH1.':2003', $p);
    }

    public function test_a_channel_without_delta_falls_back_to_listing_and_remembers_the_newest_time(): void
    {
        $this->link('teams');
        $this->chooseTeams()->assertOk();
        $this->noDelta = true;
        $this->api('POST', 'microsoft/teams/sync')->assertStatus(202);

        $this->assertSame('success', $this->conn('teams')['last_sync_status'], (string) $this->conn('teams')['last_sync_message']);
        $this->assertSame(5, count($this->payloads('teams')));
        $state = $this->state('teams');
        $this->assertSame($this->msgs[self::CH1][3]['lastModifiedDateTime'], $state['state'][self::T1.'|'.self::CH1]['since']);

        // Nothing newer than the remembered time: nothing is re-imported, nothing duplicated.
        $this->api('POST', 'microsoft/teams/sync')->assertStatus(202);
        $this->assertSame(5, count($this->payloads('teams')));
        $this->assertSame('success', $this->conn('teams')['last_sync_status']);

        // Changing the window discards the saved state.
        $this->chooseTeams(null, 30)->assertOk();
        $this->assertNull($this->state('teams'));
    }

    public function test_an_expired_teams_delta_restarts_in_full_and_says_so(): void
    {
        $this->link('teams');
        $this->chooseTeams()->assertOk();
        $this->api('POST', 'microsoft/teams/sync')->assertStatus(202);
        $this->tmGone = true;
        $this->api('POST', 'microsoft/teams/sync')->assertStatus(202);

        $this->assertStringContainsString('full resync', (string) $this->conn('teams')['last_sync_message']);
        $this->assertSame(5, count($this->payloads('teams')));
    }

    public function test_a_401_refreshes_once_and_429_uses_the_bounded_sleeper_for_teams(): void
    {
        $this->link('teams');
        $this->rotate = true;
        $calls = 0;
        $this->on('#/v1\.0/me/joinedTeams#', function () use (&$calls) {
            return match (++$calls) {
                1 => Http::response(['error' => ['code' => 'InvalidAuthenticationToken']], 401),
                2, 3 => Http::response('', 429, ['Retry-After' => '5']),
                default => Http::response(['value' => [['id' => self::T1, 'displayName' => 'Engineering']]]),
            };
        });

        $this->tokenCalls = 0;
        $this->api('GET', 'microsoft/teams/channels')->assertOk()->assertJsonPath('channels.0.channel_name', 'General');
        $this->assertSame(2, $this->tokenCalls);
        $this->assertSame([5, 5], $this->sleeps);
        $this->assertSame('rt-ROTATED', app('encrypter')->decryptString((string) DB::table('hpbrain_ms_connections')->value('refresh_token_encrypted')));
    }

    public function test_invalid_grant_marks_teams_for_reconnect_without_leaking(): void
    {
        $this->link('teams');
        $this->chooseTeams()->assertOk();
        $this->on('#oauth2/v2\.0/token#', fn () => Http::response(['error' => 'invalid_grant', 'error_description' => 'AADSTS-SECRET'], 400));
        $this->api('POST', 'microsoft/teams/sync')->assertStatus(202);

        $c = $this->conn('teams');
        $this->assertSame('reauthorize', $c['status']);
        $this->assertStringNotContainsString('AADSTS', json_encode($c));
    }

    // ---- isolation ----------------------------------------------------------------------

    public function test_another_tenant_cannot_see_use_or_sync_these_connections_and_ids_never_select_a_tenant(): void
    {
        $this->link('onedrive');
        $this->link('teams');
        $this->chooseTeams()->assertOk();
        $this->api('PUT', 'microsoft/onedrive/scope', [])->assertOk();

        $this->api('GET', 'microsoft', [], self::TENANT_B)->assertJsonPath('services.onedrive', null)->assertJsonPath('services.teams', null);
        $this->api('GET', 'microsoft/onedrive/folders', [], self::TENANT_B)->assertStatus(404);
        $this->api('GET', 'microsoft/teams/channels', [], self::TENANT_B)->assertStatus(404);
        $this->chooseTeams(null, 90, self::TENANT_B)->assertStatus(404);
        $this->api('PUT', 'microsoft/onedrive/scope', [], self::TENANT_B)->assertStatus(404);
        $this->api('POST', 'microsoft/teams/sync', ['tenant_id' => self::TENANT_A], self::TENANT_B)->assertStatus(404);
        $this->api('DELETE', 'microsoft/onedrive', [], self::TENANT_B)->assertOk();
        $this->assertSame('onedrive', $this->conn('onedrive')['service'], 'B disconnecting does not touch A');

        // Same account, other tenant: separate connection, separate dataset, separate records.
        $this->link('teams', self::TENANT_B);
        $this->chooseTeams(null, 90, self::TENANT_B)->assertOk();
        $this->api('POST', 'microsoft/teams/sync')->assertStatus(202);
        $this->api('POST', 'microsoft/teams/sync', [], self::TENANT_B)->assertStatus(202);
        $this->assertSame(5, count($this->payloads('teams')));
        $this->assertSame(5, count($this->payloads('teams', self::TENANT_B)));
        $this->assertNotSame($this->conn('teams')['id'], $this->conn('teams', self::TENANT_B)['id']);
    }

    public function test_no_request_leaves_for_an_unexpected_host(): void
    {
        $this->link('teams');
        $this->chooseTeams()->assertOk();
        $this->api('POST', 'microsoft/teams/sync')->assertStatus(202);
        $this->link('onedrive');
        $this->api('PUT', 'microsoft/onedrive/scope', [])->assertOk();
        $this->api('POST', 'microsoft/onedrive/sync')->assertStatus(202);

        foreach (Http::recorded() as [$req]) {
            // generativelanguage.googleapis.com: Self-Evolving KG's semantic-
            // match embedding call (title/filename only, never file
            // content) — see MicrosoftService::enrichBatch().
            $this->assertContains(parse_url($req->url(), PHP_URL_HOST), ['login.microsoftonline.com', 'graph.microsoft.com', 'generativelanguage.googleapis.com']);
            $this->assertStringNotContainsString('rt-SECRET', $req->url());
        }
    }
}
