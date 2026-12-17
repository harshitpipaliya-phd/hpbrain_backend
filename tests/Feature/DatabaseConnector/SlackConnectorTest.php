<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\Slack\SlackClient;
use App\Domain\Slack\SlackService;
use App\Domain\Slack\SlackText;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Slack connector with Slack fully faked: no network, no real workspace. One catch-all Http::fake dispatches to
 * $this->handlers (newest first); tests change behaviour by prepending a handler or editing the fixtures.
 */
final class SlackConnectorTest extends ConnectorTestCase
{
    private const API = 'https://slack.com/api/';
    private const TOKEN = 'xoxb-SECRET-BOT-TOKEN';

    /** @var array<int, array{0: string, 1: \Closure}> */
    private array $handlers = [];
    /** @var array<int, int> */
    private array $sleeps = [];
    private int $now;
    private int $pageSize = 3;
    private bool $revokeFails = false;
    private bool $rotation = false;
    private int $oauthCalls = 0;
    private string $apiError = '';        // '' = fine; else every web-API call answers ok:false with this code

    /** @var array<string, array<int, array<string, mixed>>> channel => messages (any order) */
    private array $history = [];
    /** @var array<string, array<int, array<string, mixed>>> "channel:thread_ts" => replies (parent first) */
    private array $replies = [];
    /** @var array<string, array<string, mixed>> */
    private array $channels = [];
    /** @var array<string, string> */
    private array $users = ['U1' => 'Ada', 'U2' => 'Bob'];

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('hpbrain_slack_connections')) {
            Schema::create('hpbrain_slack_connections', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36)->unique();
                $t->string('team_id', 32)->nullable();
                $t->string('team_name')->nullable();
                $t->string('account_name')->nullable();
                $t->text('token_encrypted')->nullable();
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
            });
            Schema::create('hpbrain_slack_settings', function ($t) {
                $t->string('tenant_id', 36)->primary();
                $t->string('client_id');
                $t->text('client_secret_encrypted');
                $t->string('updated_by', 64);
                $t->timestamp('created_date')->nullable();
                $t->timestamp('updated_date')->nullable();
            });
        }

        config(['brain.slack.redirect_uri' => 'http://localhost/api/v1/slack/callback', 'brain.slack.frontend_url' => 'http://app.test', 'brain.slack.edit_window_seconds' => 0]);
        $this->app['config']->set('queue.default', 'sync');
        $this->app->instance(SlackClient::class, (new SlackClient())->withSleeper(function (int $s): void {
            $this->sleeps[] = $s;
        }));
        $this->now = time();
        $this->fixtures();
        $this->installHandlers();
        Http::fake(['*' => function (Request $req) {
            $url = rawurldecode($req->url());

            foreach ($this->handlers as [$pattern, $fn]) {
                if (preg_match($pattern, $url) === 1) {
                    return $fn($req);
                }
            }

            return Http::response(['ok' => false, 'error' => 'unmocked'], 500);
        }]);
    }

    // ---- fake Slack ------------------------------------------------------------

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

    private function ts(int $ago, int $n = 1): string
    {
        return sprintf('%d.%06d', $this->now - $ago, $n);
    }

    private function ok(array $body = []): mixed
    {
        return Http::response(['ok' => true] + $body);
    }

    private function installHandlers(): void
    {
        $this->handlers = [
            ['#slack\.com/api/oauth\.v2\.access#', function (Request $req) {
                $this->oauthCalls++;

                if (($req['grant_type'] ?? '') === 'refresh_token') {
                    return $this->ok(['access_token' => 'xoxe.xoxb-REFRESHED', 'refresh_token' => 'xoxe-1-NEWREFRESH', 'expires_in' => 43200]);
                }

                return $this->ok(array_filter([
                    'access_token' => self::TOKEN, 'token_type' => 'bot', 'scope' => 'channels:read,channels:history', 'team' => ['id' => 'T1', 'name' => 'Acme Corp'],
                    'refresh_token' => $this->rotation ? 'xoxe-1-REFRESH' : null, 'expires_in' => $this->rotation ? 43200 : null,
                ]));
            }],
            ['#slack\.com/api/auth\.revoke#', fn () => $this->revokeFails ? Http::response('boom', 500) : $this->ok(['revoked' => true])],
            ['#slack\.com/api/conversations\.list#', fn () => $this->apiError !== '' ? Http::response(['ok' => false, 'error' => $this->apiError]) : $this->ok(['channels' => array_values($this->channels), 'response_metadata' => ['next_cursor' => '']])],
            ['#slack\.com/api/conversations\.info#', function (Request $req) {
                $c = $this->channels[$this->q($req)['channel'] ?? ''] ?? null;

                return $c ? $this->ok(['channel' => $c]) : Http::response(['ok' => false, 'error' => 'channel_not_found']);
            }],
            ['#slack\.com/api/users\.info#', function (Request $req) {
                $u = $this->q($req)['user'] ?? '';

                return isset($this->users[$u]) ? $this->ok(['user' => ['id' => $u, 'profile' => ['display_name' => $this->users[$u]]]]) : Http::response(['ok' => false, 'error' => 'user_not_found']);
            }],
            ['#slack\.com/api/conversations\.history#', fn (Request $req) => $this->historyPage($req)],
            ['#slack\.com/api/conversations\.replies#', function (Request $req) {
                $q = $this->q($req);

                return $this->ok(['messages' => $this->replies[$q['channel'].':'.$q['ts']] ?? [], 'response_metadata' => ['next_cursor' => '']]);
            }],
        ];
    }

    private function historyPage(Request $req): mixed
    {
        $q = $this->q($req);
        $cid = $q['channel'] ?? '';

        if ($this->apiError !== '') {
            return Http::response(['ok' => false, 'error' => $this->apiError]);
        }

        if (($this->channels[$cid]['is_member'] ?? false) !== true) {
            return Http::response(['ok' => false, 'error' => 'not_in_channel']);
        }

        $oldest = (string) ($q['oldest'] ?? '0');
        $all = array_values(array_filter($this->history[$cid] ?? [], fn ($m) => strcmp(self::norm((string) $m['ts']), self::norm($oldest)) > 0));
        usort($all, fn ($a, $b) => strcmp(self::norm((string) $b['ts']), self::norm((string) $a['ts'])));
        $off = (int) ltrim((string) ($q['cursor'] ?? 'o0'), 'o');
        $slice = array_slice($all, $off, $this->pageSize);
        $next = $off + $this->pageSize < count($all) ? 'o'.($off + $this->pageSize) : '';

        return $this->ok(['messages' => $slice, 'response_metadata' => ['next_cursor' => $next]]);
    }

    private static function norm(string $ts): string
    {
        [$i, $f] = array_pad(explode('.', $ts, 2), 2, '0');

        return str_pad($i, 11, '0', STR_PAD_LEFT).'.'.str_pad($f, 6, '0');
    }

    private function fixtures(): void
    {
        $this->channels = [
            'C001' => ['id' => 'C001', 'name' => 'general', 'is_private' => false, 'is_member' => true, 'num_members' => 12],
            'C002' => ['id' => 'C002', 'name' => 'random', 'is_private' => false, 'is_member' => false, 'num_members' => 40],
            'C003' => ['id' => 'C003', 'name' => 'ops', 'is_private' => false, 'is_member' => true, 'num_members' => 5],
            'C999' => ['id' => 'C999', 'name' => 'secret', 'is_private' => true, 'is_member' => true, 'num_members' => 2],
        ];
        $this->history = ['C001' => [
            ['ts' => $this->ts(300), 'user' => 'U1', 'text' => 'Hello <@U1> see <https://x.example|the doc> in <#C002|random>'],
            ['ts' => $this->ts(290), 'user' => 'U2', 'subtype' => 'channel_join', 'text' => '<@U2> has joined the channel'],
            ['ts' => $this->ts(280), 'subtype' => 'bot_message', 'bot_id' => 'B1', 'text' => 'Build passed'],
            ['ts' => $this->ts(270), 'user' => 'U2', 'text' => 'Thread parent', 'thread_ts' => $this->ts(270), 'reply_count' => 2, 'latest_reply' => $this->ts(250, 2)],
            ['ts' => $this->ts(260), 'subtype' => 'tombstone', 'text' => 'This message was deleted.'],
            ['ts' => $this->ts(250), 'user' => 'U1', 'text' => ''],
            ['ts' => $this->ts(240), 'user' => 'U1', 'text' => 'Fee &amp; policy'],
        ], 'C003' => [['ts' => $this->ts(100), 'user' => 'U2', 'text' => 'Ops note']]];
        $this->replies = ['C001:'.$this->ts(270) => [
            ['ts' => $this->ts(270), 'user' => 'U2', 'text' => 'Thread parent', 'thread_ts' => $this->ts(270)],
            ['ts' => $this->ts(255), 'user' => 'U1', 'text' => 'reply one', 'thread_ts' => $this->ts(270)],
            ['ts' => $this->ts(250, 2), 'user' => 'U2', 'text' => 'reply two', 'thread_ts' => $this->ts(270)],
        ]];
    }

    // ---- helpers ---------------------------------------------------------------

    private function creds(string $tenant = self::TENANT_A): void
    {
        $this->api('PUT', 'slack/credentials', ['client_id' => '123.456', 'client_secret' => 'Sl4ck~secret-value'], $tenant)->assertOk();
    }

    private function link(string $tenant = self::TENANT_A): string
    {
        $this->creds($tenant);
        $state = app('encrypter')->encryptString(json_encode(['t' => $tenant, 'u' => 'user-'.$tenant, 's' => 'slack', 'n' => 'x', 'exp' => time() + 300]));
        $this->get('/api/v1/slack/callback?code=abc&state='.urlencode($state))->assertRedirect('http://app.test/?slack=connected&service=slack');

        return (string) DB::table('hpbrain_slack_connections')->where('tenant_id', $tenant)->value('id');
    }

    private function scope(array $ids = ['C001'], int $days = 90, string $tenant = self::TENANT_A): void
    {
        $this->api('PUT', 'slack/scope', ['channel_ids' => $ids, 'days_back' => $days], $tenant)->assertOk();
    }

    private function sync(string $tenant = self::TENANT_A): array
    {
        $this->api('POST', 'slack/sync', [], $tenant)->assertStatus(202);

        return (array) $this->api('GET', 'slack', [], $tenant)->json('connection');
    }

    /** @return array<string, array<string, mixed>> payloads keyed by _src_key */
    private function payloads(string $tenant = self::TENANT_A): array
    {
        $out = [];

        foreach (DB::table('hpbrain_operational_records')->where('tenant_id', $tenant)->where('dataset', 'like', 'slack_%')->get() as $r) {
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

    // ---- setup, credentials, permissions ----------------------------------------

    public function test_not_configured_is_a_409_and_the_state_says_so(): void
    {
        $this->api('GET', 'slack')->assertOk()->assertJsonPath('configured', false)->assertJsonPath('ready', true)->assertJsonPath('connection', null)
            ->assertJsonPath('credentials.source', null)->assertJsonPath('credentials.can_save', true)->assertJsonPath('redirect_uri', 'http://localhost/api/v1/slack/callback');
        $this->api('POST', 'slack/connect')->assertStatus(409)->assertJsonPath('error', 'not_configured');
    }

    public function test_every_authenticated_route_needs_settings_manage_and_only_the_callback_is_public(): void
    {
        foreach ([['GET', 'slack'], ['PUT', 'slack/credentials'], ['DELETE', 'slack/credentials'], ['POST', 'slack/connect'], ['GET', 'slack/channels'], ['PUT', 'slack/scope'], ['POST', 'slack/sync'], ['DELETE', 'slack']] as [$m, $u]) {
            $this->api($m, $u, [], self::TENANT_A, 'viewer')->assertStatus(403);
        }

        $this->assertContains($this->json('GET', '/api/v1/slack')->status(), [401, 403]);
    }

    public function test_credentials_are_stored_sealed_never_returned_validated_and_per_tenant(): void
    {
        $this->api('PUT', 'slack/credentials', ['client_id' => 'bad id!', 'client_secret' => 'longenough1'])->assertStatus(422);
        $this->api('PUT', 'slack/credentials', ['client_id' => '1.2', 'client_secret' => 'short'])->assertStatus(422);
        $this->api('PUT', 'slack/credentials', ['client_id' => '1.2', 'client_secret' => 'has space inside'])->assertStatus(422);
        $this->assertSame(0, DB::table('hpbrain_slack_settings')->count());

        $res = $this->api('PUT', 'slack/credentials', ['client_id' => '123.456', 'client_secret' => 'Sl4ck~secret-value']);
        $res->assertOk()->assertJsonPath('configured', true)->assertJsonPath('credentials.source', 'app')->assertJsonPath('credentials.client_id', '123.456');
        $this->assertStringNotContainsString('Sl4ck', $res->getContent());
        $this->assertStringNotContainsString('Sl4ck', $this->api('GET', 'slack')->getContent());
        $stored = DB::table('hpbrain_slack_settings')->first();
        $this->assertStringNotContainsString('Sl4ck', (string) $stored->client_secret_encrypted);
        $this->assertSame('Sl4ck~secret-value', app('encrypter')->decryptString($stored->client_secret_encrypted));

        // The sign-in URL: the org's own app, only the read scopes, the exact redirect URI, no secret.
        $url = (string) $this->api('POST', 'slack/connect')->assertOk()->json('url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertStringStartsWith('https://slack.com/oauth/v2/authorize?', $url);
        $this->assertSame('123.456', $q['client_id']);
        $this->assertSame('channels:read,channels:history', $q['scope']);
        $this->assertSame('http://localhost/api/v1/slack/callback', $q['redirect_uri']);
        $this->assertStringNotContainsString('Sl4ck', $url);

        $this->api('GET', 'slack', [], self::TENANT_B)->assertJsonPath('configured', false)->assertJsonPath('credentials.client_id', null);
        $this->api('DELETE', 'slack/credentials')->assertOk()->assertJsonPath('configured', false);
        $this->assertSame(0, DB::table('hpbrain_slack_settings')->count());
    }

    // ---- authorization -----------------------------------------------------------

    public function test_state_is_bound_to_tenant_and_user_expires_and_foreign_states_are_rejected(): void
    {
        $this->creds();
        parse_str((string) parse_url((string) $this->api('POST', 'slack/connect')->json('url'), PHP_URL_QUERY), $q);
        $d = json_decode(app('encrypter')->decryptString($q['state']), true);
        $this->assertSame('4', $d['t']);
        $this->assertSame('user-4', $d['u']);
        $this->assertGreaterThan(time(), $d['exp']);
        $this->assertLessThanOrEqual(time() + 600, $d['exp']);

        $forge = fn (array $o) => urlencode(app('encrypter')->encryptString(json_encode($o + ['t' => '4', 'u' => 'x', 's' => 'slack', 'n' => 'n', 'exp' => time() + 300])));

        foreach (['state=garbage', 'state='.$forge(['exp' => time() - 5]), 'state='.$forge(['s' => 'outlook'])] as $bad) {
            $res = $this->get('/api/v1/slack/callback?code=abc&'.$bad);
            $this->assertStringContainsString('slack=error', (string) $res->headers->get('Location'));
            $this->assertStringContainsString('reason=bad_state', (string) $res->headers->get('Location'));
        }

        $this->assertSame(0, DB::table('hpbrain_slack_connections')->count());
        $this->assertSame(0, $this->oauthCalls, 'a forged state never reaches Slack');
        $this->get('/api/v1/slack/callback?error=access_denied&state=x')->assertRedirect('http://app.test/?slack=denied&service=slack');
        $this->get('/api/v1/slack/callback')->assertRedirect('http://app.test/?slack=denied&service=slack');
    }

    public function test_callback_stores_the_sealed_token_and_never_exposes_it(): void
    {
        $this->creds();
        $state = app('encrypter')->encryptString(json_encode(['t' => '4', 'u' => 'user-4', 's' => 'slack', 'n' => 'x', 'exp' => time() + 300]));
        $res = $this->get('/api/v1/slack/callback?code=abc&state='.urlencode($state));
        $res->assertRedirect('http://app.test/?slack=connected&service=slack');
        $this->assertStringNotContainsString('xoxb', (string) $res->headers->get('Location').$res->getContent());

        $row = DB::table('hpbrain_slack_connections')->first();
        $this->assertSame('T1', $row->team_id);
        $this->assertSame('Acme Corp', $row->account_name);
        $this->assertStringNotContainsString('xoxb', (string) $row->token_encrypted);
        $this->assertStringContainsString(self::TOKEN, app('encrypter')->decryptString($row->token_encrypted));

        $view = $this->api('GET', 'slack');
        $view->assertJsonPath('connection.service', 'slack')->assertJsonPath('connection.account_name', 'Acme Corp')->assertJsonPath('connection.account_email', null)->assertJsonPath('connection.status', 'connected');
        $this->assertCount(12, (array) $view->json('connection'));
        $this->assertStringNotContainsString('xoxb', $view->getContent());

        // The code exchange used the org's own app and the exact redirect URI.
        $this->assertCount(1, $this->urls('oauth.v2.access'));
        $req = Http::recorded()->first(fn ($p) => str_contains($p[0]->url(), 'oauth.v2.access'))[0];
        $this->assertSame('123.456', $req['client_id']);
        $this->assertSame('http://localhost/api/v1/slack/callback', $req['redirect_uri']);

        // A rejected exchange redirects with a reason and exposes nothing.
        $this->on('#oauth\.v2\.access#', fn () => Http::response(['ok' => false, 'error' => 'bad_client_secret']));
        $this->get('/api/v1/slack/callback?code=abc&state='.urlencode($state))->assertRedirect('http://app.test/?slack=error&service=slack&reason=credentials_rejected');
    }

    public function test_one_connection_per_tenant_and_another_tenant_sees_nothing(): void
    {
        $id = $this->link();
        $this->scope();
        $this->link();   // reconnect the same workspace: still one row, scope kept
        $this->assertSame(1, DB::table('hpbrain_slack_connections')->count());
        $this->assertSame($id, DB::table('hpbrain_slack_connections')->value('id'));
        $this->assertNotNull($this->api('GET', 'slack')->json('connection.scope'));

        $this->api('GET', 'slack', [], self::TENANT_B)->assertJsonPath('connection', null);
        $this->api('GET', 'slack/channels', [], self::TENANT_B)->assertStatus(404)->assertJsonPath('error', 'not_connected');
        $this->api('POST', 'slack/sync', [], self::TENANT_B)->assertStatus(404);
        $this->api('DELETE', 'slack', [], self::TENANT_B)->assertOk();
        $this->assertSame(1, DB::table('hpbrain_slack_connections')->where('tenant_id', self::TENANT_A)->count(), "B's disconnect cannot touch A's link");

        // A different workspace on the same tenant never inherits the old scope.
        $this->on('#oauth\.v2\.access#', fn () => $this->ok(['access_token' => 'xoxb-OTHER', 'team' => ['id' => 'T2', 'name' => 'Other']]));
        $this->link();
        $this->assertNull($this->api('GET', 'slack')->json('connection.scope'));
    }

    // ---- channels and scope ------------------------------------------------------

    public function test_channels_lists_public_channels_with_membership_and_scope_is_validated(): void
    {
        $this->link();
        $list = (array) $this->api('GET', 'slack/channels')->assertOk()->json('channels');
        $this->assertSame(['general', 'ops', 'random'], array_column($list, 'name'), 'sorted, public only');
        $this->assertSame([true, true, false], array_column($list, 'is_member'));
        $this->assertSame(['C001', 'C003', 'C002'], array_column($list, 'id'));
        $this->assertSame(12, $list[0]['num_members']);
        $this->assertStringContainsString('types=public_channel', implode(' ', $this->urls('conversations.list')));

        $many = array_map(fn ($i) => 'C'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), range(1, 21));

        foreach ([['channel_ids' => []], ['channel_ids' => $many], ['channel_ids' => ['c001']], ['channel_ids' => ['C001', 'C001']], ['channel_ids' => ['D001']]] as $bad) {
            $this->api('PUT', 'slack/scope', $bad + ['days_back' => 90])->assertStatus(422);
        }

        $this->api('PUT', 'slack/scope', ['channel_ids' => ['C001'], 'days_back' => 45])->assertStatus(422);
        $this->api('PUT', 'slack/scope', ['channel_ids' => ['C999'], 'days_back' => 90])->assertStatus(422)->assertJsonPath('error', 'not_public');
        $this->api('PUT', 'slack/scope', ['channel_ids' => ['C404'], 'days_back' => 90])->assertStatus(404);
        $this->assertNull($this->api('GET', 'slack')->json('connection.scope'));

        $this->api('PUT', 'slack/scope', ['channel_ids' => ['C001', 'C002'], 'days_back' => 30])->assertOk()
            ->assertJsonPath('connection.scope.channel_ids', ['C001', 'C002'])->assertJsonPath('connection.scope.channel_names.C002', 'random')->assertJsonPath('connection.scope.days_back', 30);
    }

    // ---- sync --------------------------------------------------------------------

    public function test_sync_needs_a_scope_then_imports_paginated_messages_threads_and_counts_skips(): void
    {
        $this->link();
        $this->api('POST', 'slack/sync')->assertStatus(422)->assertJsonPath('error', 'no_scope');
        $this->scope();
        $c = $this->sync();

        $this->assertSame('success', $c['last_sync_status']);
        $this->assertSame(5, $c['record_count'], 'message x3 + two thread replies; join, bot, deleted, empty skipped');
        $this->assertStringContainsString('1 join/leave/system message, 1 bot message, 1 deleted, 1 without text', $c['last_sync_message']);
        $this->assertStringContainsString('not removed from Brain', $c['last_sync_message']);
        $this->assertGreaterThanOrEqual(3, count($this->urls('conversations.history')), 'paginated by cursor');
        $this->assertCount(1, $this->urls('conversations.replies'), 'only the thread parent with replies is expanded');

        $p = $this->payloads();
        $this->assertCount(5, $p);
        $first = $p['msg:C001:'.$this->ts(300)];
        $this->assertSame('Hello @Ada see the doc (https://x.example) in #random', $first['text'], 'mentions resolved, links and channels flattened');
        $this->assertSame('Ada', $first['user_name']);
        $this->assertSame('U1', $first['user_id']);
        $this->assertSame('general', $first['channel_name']);
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $this->now - 300), $first['occurred_at']);
        $this->assertStringContainsString('team=T1', $first['permalink']);
        $this->assertSame('Fee & policy', $p['msg:C001:'.$this->ts(240)]['text']);
        $this->assertSame('reply', $p['msg:C001:'.$this->ts(255)]['kind']);
        $this->assertSame($this->ts(270), $p['msg:C001:'.$this->ts(255)]['thread_ts']);
        $this->assertCount(1, array_filter($this->urls('users.info'), fn ($u) => str_contains($u, 'user=U1')), 'user lookups are cached per run');

        // Never a file/attachment field, never a token.
        $this->assertStringNotContainsString('xoxb', json_encode($p));
        $this->assertSame([], array_filter(array_keys($first), fn ($k) => str_contains($k, 'file')));
    }

    public function test_incremental_sync_reads_only_after_the_saved_ts_and_never_duplicates(): void
    {
        $this->link();
        $this->scope();
        $this->sync();
        $newest = $this->ts(240);

        $this->sync();   // nothing new
        $history = $this->urls('conversations.history');
        $this->assertStringContainsString('oldest='.$newest, end($history), 'oldest is the stored latest ts');
        $this->assertSame(5, DB::table('hpbrain_operational_records')->where('dataset', 'like', 'slack_%')->count());

        $this->history['C001'][] = ['ts' => $this->ts(10), 'user' => 'U2', 'text' => 'brand new'];
        $c = $this->sync();
        $this->assertSame(6, $c['record_count']);
        $this->assertSame(6, DB::table('hpbrain_operational_records')->where('dataset', 'like', 'slack_%')->count());
        $this->assertCount(1, $this->urls('conversations.replies'), 'old threads are not re-read');

        // The saved state is sealed and holds only per-channel cursors.
        $state = json_decode(app('encrypter')->decryptString((string) DB::table('hpbrain_slack_connections')->value('sync_state_encrypted')), true);
        $this->assertSame($this->ts(10), $state['latest']['C001']);
    }

    public function test_recent_edits_are_re_upserted_by_channel_and_ts_inside_the_edit_window(): void
    {
        config(['brain.slack.edit_window_seconds' => 1000]);
        $this->link();
        $this->scope();
        $this->sync();

        foreach ($this->history['C001'] as &$m) {
            if ($m['ts'] === $this->ts(240)) {
                $m['text'] = 'Fee corrected';
            }
        }

        unset($m);
        $c = $this->sync();

        $this->assertSame(5, $c['record_count'], 'edited in place, not duplicated');
        $this->assertSame('Fee corrected', $this->payloads()['msg:C001:'.$this->ts(240)]['text']);
    }

    public function test_thread_expansion_is_bounded_and_the_limit_is_reported(): void
    {
        config(['brain.slack.max_threads' => 1]);
        $this->history['C001'][] = ['ts' => $this->ts(200), 'user' => 'U1', 'text' => 'Second thread', 'thread_ts' => $this->ts(200), 'reply_count' => 1, 'latest_reply' => $this->ts(190)];
        $this->replies['C001:'.$this->ts(200)] = [['ts' => $this->ts(200), 'user' => 'U1', 'text' => 'Second thread'], ['ts' => $this->ts(190), 'user' => 'U2', 'text' => 'late reply']];
        $this->link();
        $this->scope();
        $c = $this->sync();

        $this->assertCount(1, $this->urls('conversations.replies'));
        $this->assertStringContainsString('Thread limit reached', $c['last_sync_message']);
    }

    public function test_the_message_limit_is_reported_and_no_cursor_is_saved(): void
    {
        config(['brain.slack.max_messages' => 2]);
        $this->link();
        $this->scope();
        $c = $this->sync();

        $this->assertStringContainsString('message limit was reached', $c['last_sync_message']);
        $this->assertNull(DB::table('hpbrain_slack_connections')->value('sync_state_encrypted'));
    }

    public function test_a_channel_the_app_is_not_in_is_skipped_and_counted_not_fatal(): void
    {
        $this->link();
        $this->scope(['C001', 'C002']);   // C002: is_member = false -> not_in_channel
        $c = $this->sync();

        $this->assertSame('success', $c['last_sync_status']);
        $this->assertStringContainsString('1 channel not readable', $c['last_sync_message']);
        $this->assertSame(5, $c['record_count']);
    }

    public function test_changing_the_scope_discards_the_saved_cursor(): void
    {
        $this->link();
        $this->scope();
        $this->sync();
        $this->assertNotNull(DB::table('hpbrain_slack_connections')->value('sync_state_encrypted'));
        $this->scope(['C001', 'C003']);
        $this->assertNull(DB::table('hpbrain_slack_connections')->value('sync_state_encrypted'));
        $this->assertSame(6, $this->sync()['record_count']);
    }

    public function test_without_users_read_names_fall_back_to_ids_and_the_sync_still_succeeds(): void
    {
        $this->on('#users\.info#', fn () => Http::response(['ok' => false, 'error' => 'missing_scope']));
        $this->link();
        $this->scope();
        $c = $this->sync();

        $this->assertSame('success', $c['last_sync_status']);
        $this->assertSame('U1', $this->payloads()['msg:C001:'.$this->ts(300)]['user_name']);
        $this->assertStringContainsString('users:read', $c['last_sync_message']);
        $this->assertCount(1, $this->urls('users.info'), 'stops asking after the first missing_scope');
    }

    public function test_markup_becomes_plain_text_and_timestamps_become_iso(): void
    {
        $this->assertSame('hi @Ada and @here in #dev: x@y.example, <not markup> & more', SlackText::plain('hi <@U1> and <!here> in <#C1|dev>: <mailto:x@y.example|x@y.example>, &lt;not markup&gt; &amp; more', ['U1' => 'Ada']));
        $this->assertSame('see https://a.example and docs (https://b.example) @U9 #C2', SlackText::plain('see <https://a.example> and <https://b.example|docs> <@U9> <#C2>'));
        $this->assertSame('@oncall', SlackText::plain('<!subteam^S1|@oncall>'));
        $this->assertSame('2023-11-14T22:13:20Z', SlackText::iso('1700000000.000200'));
        $this->assertSame('', SlackText::iso('not-a-ts'));
    }

    // ---- failures ----------------------------------------------------------------

    public function test_invalid_auth_marks_reauthorize_and_fails_safely_for_every_revoked_code(): void
    {
        $this->link();
        $this->scope();

        foreach (['invalid_auth', 'token_revoked', 'account_inactive'] as $code) {
            DB::table('hpbrain_slack_connections')->update(['status' => 'connected', 'last_sync_status' => null]);
            $this->apiError = $code;
            $this->api('POST', 'slack/sync')->assertStatus(202);
            $c = $this->api('GET', 'slack')->json('connection');
            $this->assertSame('reauthorize', $c['status'], $code);
            $this->assertSame('failed', $c['last_sync_status']);
            $this->assertStringNotContainsString($code, json_encode($c));
            $this->assertStringNotContainsString('xoxb', json_encode($c));
        }

        $this->api('GET', 'slack/channels')->assertStatus(401)->assertJsonPath('error', 'reauthorize');
        $this->apiError = '';
        $this->link();   // adding the app again restores it
        $this->assertSame('connected', $this->api('GET', 'slack')->json('connection.status'));
    }

    public function test_missing_scope_and_unknown_errors_map_to_safe_messages(): void
    {
        $this->link();
        $this->apiError = 'missing_scope';
        $res = $this->api('GET', 'slack/channels')->assertStatus(403)->assertJsonPath('error', 'missing_scope');
        $this->assertStringNotContainsString('xoxb', $res->getContent());
        $this->apiError = 'weird_internal_code';
        $res = $this->api('GET', 'slack/channels')->assertStatus(502)->assertJsonPath('error', 'slack_unavailable');
        $this->assertStringNotContainsString('weird_internal_code', $res->getContent());
    }

    public function test_429_honours_retry_after_through_the_injectable_sleeper_and_gives_up_after_three_retries(): void
    {
        $this->link();
        $this->scope();
        $left = 2;
        $this->on('#conversations\.history#', function (Request $req) use (&$left) {
            if ($left-- > 0) {
                return Http::response('', 429, ['Retry-After' => '7']);
            }

            return $this->historyPage($req);
        });
        $this->assertSame('success', $this->sync()['last_sync_status']);
        $this->assertSame([7, 7], $this->sleeps);

        $this->sleeps = [];
        DB::table('hpbrain_slack_connections')->update(['last_sync_status' => null, 'sync_state_encrypted' => null]);
        $this->on('#conversations\.history#', fn () => Http::response('', 429, ['Retry-After' => '500']));
        $r = app(SlackService::class)->run(self::TENANT_A, 'u');
        $this->assertTrue($r['retryable']);
        $this->assertSame([60, 60], $this->sleeps, 'each wait capped, total bounded');
        $this->assertSame('connected', $this->api('GET', 'slack')->json('connection.status'), 'throttling is not a broken connection');
    }

    public function test_rotated_tokens_are_refreshed_and_re_sealed(): void
    {
        $this->rotation = true;
        $this->link();
        $this->scope();
        $sealed = json_decode(app('encrypter')->decryptString((string) DB::table('hpbrain_slack_connections')->value('token_encrypted')), true);
        $this->assertSame('xoxe-1-REFRESH', $sealed['r']);

        // Make the stored access token expired, then sync: one refresh, new pair sealed, bearer switched.
        DB::table('hpbrain_slack_connections')->update(['token_encrypted' => app('encrypter')->encryptString(json_encode(['a' => $sealed['a'], 'r' => $sealed['r'], 'e' => time() - 10]))]);
        $this->assertSame('success', $this->sync()['last_sync_status']);
        $new = json_decode(app('encrypter')->decryptString((string) DB::table('hpbrain_slack_connections')->value('token_encrypted')), true);
        $this->assertSame('xoxe.xoxb-REFRESHED', $new['a']);
        $this->assertSame('xoxe-1-NEWREFRESH', $new['r']);
        $this->assertGreaterThan(time(), $new['e']);
        $last = Http::recorded()->last(fn ($p) => str_contains($p[0]->url(), 'conversations.history'))[0];
        $this->assertSame('Bearer xoxe.xoxb-REFRESHED', $last->header('Authorization')[0]);
    }

    public function test_overlapping_syncs_are_refused_and_a_running_sync_shows_as_syncing(): void
    {
        $this->link();
        $this->scope();
        DB::table('hpbrain_slack_connections')->update(['last_sync_status' => 'running', 'updated_date' => gmdate('Y-m-d H:i:s')]);
        $this->api('POST', 'slack/sync')->assertStatus(409)->assertJsonPath('error', 'sync_active');
        $this->api('GET', 'slack')->assertJsonPath('connection.status', 'syncing');
    }

    // ---- disconnect, degrade, hygiene ---------------------------------------------

    public function test_disconnect_revokes_best_effort_wipes_the_token_and_keeps_imported_records(): void
    {
        $this->link();
        $this->scope();
        $this->sync();
        $this->api('DELETE', 'slack')->assertOk()->assertJsonPath('disconnected', true);

        $this->assertSame(0, DB::table('hpbrain_slack_connections')->count());
        $this->assertCount(1, $this->urls('auth.revoke'));
        $this->assertSame(5, DB::table('hpbrain_operational_records')->where('dataset', 'like', 'slack_%')->count());
        $this->api('GET', 'slack')->assertJsonPath('connection', null);
    }

    public function test_a_failing_revoke_never_blocks_the_disconnect(): void
    {
        $this->link();
        $this->revokeFails = true;
        $this->api('DELETE', 'slack')->assertOk();
        $this->assertSame(0, DB::table('hpbrain_slack_connections')->count());

        $this->link();
        $this->on('#auth\.revoke#', fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));
        $this->api('DELETE', 'slack')->assertOk();
        $this->assertSame(0, DB::table('hpbrain_slack_connections')->count());
    }

    public function test_a_missing_table_degrades_to_a_clear_state_without_leaking_sql(): void
    {
        Schema::drop('hpbrain_slack_connections');
        Schema::drop('hpbrain_slack_settings');

        $this->api('GET', 'slack')->assertOk()->assertJsonPath('ready', false)->assertJsonPath('connection', null)->assertJsonPath('credentials.can_save', false);
        $r = $this->api('PUT', 'slack/credentials', ['client_id' => '1.2', 'client_secret' => 'longenough1'])->assertStatus(409)->assertJsonPath('error', 'migration_pending');
        $this->assertStringNotContainsStringIgnoringCase('sql', $r->getContent());
        $this->api('POST', 'slack/connect')->assertStatus(409)->assertJsonPath('error', 'migration_pending');
        $this->api('GET', 'slack/channels')->assertStatus(409)->assertJsonPath('error', 'migration_pending');
        $this->api('DELETE', 'slack')->assertOk();
    }

    public function test_an_unreadable_stored_token_asks_for_a_reconnect_and_requests_stay_on_slack_hosts(): void
    {
        $this->link();
        DB::table('hpbrain_slack_connections')->update(['token_encrypted' => 'not-sealed']);
        $this->api('GET', 'slack/channels')->assertStatus(401)->assertJsonPath('error', 'reauthorize');
        $this->assertSame('reauthorize', $this->api('GET', 'slack')->json('connection.status'));

        $this->link();
        $this->scope();
        $this->sync();

        foreach (Http::recorded() as [$req]) {
            $this->assertStringStartsWith(self::API, $req->url(), 'only the fixed Slack API host is ever called');
            $this->assertStringNotContainsString('Sl4ck', $req->url());
            $this->assertStringNotContainsString('xoxb', $req->url(), 'the token travels in a header, never in a URL');
        }
    }
}
