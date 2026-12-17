<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\GoogleWorkspace\GoogleWorkspaceClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Gmail + Google Calendar connectors with Google fully faked: no network, no real account.
 * One catch-all Http::fake stub dispatches to $this->handlers (newest first).
 */
final class GoogleWorkspaceTest extends ConnectorTestCase
{
    /** @var array<int, array{0: string, 1: \Closure}> */
    private array $handlers = [];
    /** @var array<int, int> */
    private array $sleeps = [];
    private string $tokenError = '';
    private int $tokenCalls = 0;
    private string $email = 'ada@example.test';

    /** @var array<string, array<string, mixed>> */
    private array $msgs = [];
    /** @var array<string, array<int, string>> label => ids listed */
    private array $lists = [];
    private string $historyId = '100';
    /** @var array<int, array<string, mixed>> */
    private array $history = [];
    private bool $historyGone = false;

    /** @var array<int, array<string, mixed>> */
    private array $events = [];
    /** @var array<int, array<string, mixed>> */
    private array $eventChanges = [];
    private bool $syncGone = false;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('hpbrain_gws_connections', function ($t) {
            $t->string('id', 36)->primary();
            $t->string('tenant_id', 36);
            $t->string('service', 16);
            $t->string('account_email')->nullable();
            $t->string('account_name')->nullable();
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

        if (! Schema::hasTable('hpbrain_drive_settings')) {
            Schema::create('hpbrain_drive_settings', function ($t) {
                $t->string('tenant_id', 36)->primary();
                $t->string('client_id');
                $t->text('client_secret_encrypted');
                $t->string('updated_by', 64);
                $t->timestamp('created_date')->nullable();
                $t->timestamp('updated_date')->nullable();
            });
        }

        config([
            'brain.google_drive.client_id' => 'gclient.apps.test', 'brain.google_drive.client_secret' => 'gsecret-value',
            'brain.google_workspace.redirect_uri' => 'http://localhost/api/v1/google-workspace/callback',
            'brain.google_workspace.frontend_url' => 'http://app.test',
        ]);
        $this->app['config']->set('queue.default', 'sync');
        $this->app->instance(GoogleWorkspaceClient::class, (new GoogleWorkspaceClient())->withSleeper(function (int $s): void {
            $this->sleeps[] = $s;
        }));

        $this->defaults();
        Http::fake(['*' => function (Request $req) {
            $url = rawurldecode($req->url());

            foreach ($this->handlers as [$pattern, $fn]) {
                if (preg_match($pattern, $url) === 1) {
                    return $fn($req);
                }
            }

            return Http::response(['error' => 'unmocked'], 500);
        }]);
    }

    // ---- fake Google ------------------------------------------------------------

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

    /** @param array<int, string> $labels @return array<string, mixed> */
    private function msg(string $id, array $labels, string $text, string $subject = 'Hello', string $from = 'Bob Sender <bob@corp.test>'): array
    {
        return [
            'id' => $id, 'labelIds' => $labels, 'snippet' => 'snippet of '.$id, 'internalDate' => (string) ((time() - 3600) * 1000),
            'payload' => [
                'mimeType' => 'multipart/mixed',
                'headers' => [['name' => 'From', 'value' => $from], ['name' => 'To', 'value' => 'secret-recipient@corp.test'], ['name' => 'Subject', 'value' => $subject]],
                'parts' => [
                    ['mimeType' => 'text/plain', 'filename' => '', 'body' => ['data' => rtrim(strtr(base64_encode($text), '+/', '-_'), '=')]],
                    ['mimeType' => 'application/pdf', 'filename' => 'contract.pdf', 'body' => ['attachmentId' => 'ATT1', 'data' => rtrim(strtr(base64_encode('ATTACHMENT-BYTES'), '+/', '-_'), '=')]],
                ],
            ],
        ];
    }

    private function defaults(): void
    {
        $this->msgs = [
            'm1' => $this->msg('m1', ['INBOX', 'UNREAD'], 'Quarterly numbers attached', 'Q3 numbers'),
            'm2' => $this->msg('m2', ['INBOX'], 'Second mail', 'Second'),
            'd1' => $this->msg('d1', ['INBOX', 'DRAFT'], 'unsent draft', 'Draft'),
            's1' => $this->msg('s1', ['INBOX', 'SPAM'], 'buy now', 'Spam'),
        ];
        $this->lists = ['INBOX' => ['m1', 'm2', 'd1', 's1']];
        $this->events = [
            ['id' => 'e1', 'status' => 'confirmed', 'summary' => 'Board meeting', 'start' => ['dateTime' => gmdate('c', time() + 86400)], 'end' => ['dateTime' => gmdate('c', time() + 90000)], 'organizer' => ['email' => 'boss@corp.test'], 'location' => 'Room 1', 'description' => '<p>Agenda</p>', 'htmlLink' => 'https://calendar.google.com/e1', 'attendees' => [['email' => 'hidden@corp.test']]],
            ['id' => 'e2', 'status' => 'confirmed', 'visibility' => 'private', 'summary' => 'Doctor', 'start' => ['dateTime' => gmdate('c', time() + 86400)], 'end' => ['dateTime' => gmdate('c', time() + 90000)]],
            ['id' => 'e3', 'status' => 'cancelled'],
            ['id' => 'e4', 'status' => 'confirmed', 'summary' => 'Holiday', 'start' => ['date' => gmdate('Y-m-d', time() + 5 * 86400)], 'end' => ['date' => gmdate('Y-m-d', time() + 6 * 86400)]],
        ];
        $this->handlers = [
            ['#oauth2\.googleapis\.com/token#', function (Request $req) {
                $this->tokenCalls++;

                if ($this->tokenError !== '') {
                    return Http::response(['error' => $this->tokenError, 'error_description' => 'SECRET-DETAIL'], 400);
                }

                return Http::response(array_filter(['access_token' => 'at-'.$this->tokenCalls, 'refresh_token' => ($req['grant_type'] ?? '') === 'authorization_code' ? 'rt-SECRET' : null, 'expires_in' => 3600]));
            }],
            ['#googleapis\.com/oauth2/v3/userinfo#', fn () => Http::response(['email' => $this->email, 'name' => 'Ada Admin'])],
            ['#/users/me/labels#', fn () => Http::response(['labels' => [
                ['id' => 'INBOX', 'name' => 'INBOX', 'type' => 'system'], ['id' => 'DRAFT', 'name' => 'DRAFT', 'type' => 'system'],
                ['id' => 'SPAM', 'name' => 'SPAM', 'type' => 'system'], ['id' => 'TRASH', 'name' => 'TRASH', 'type' => 'system'],
                ['id' => 'SENT', 'name' => 'SENT', 'type' => 'system'], ['id' => 'Label_9', 'name' => 'Clients', 'type' => 'user'],
            ]])],
            ['#/users/me/profile#', fn () => Http::response(['historyId' => $this->historyId])],
            ['#/users/me/history#', fn () => $this->historyGone ? Http::response(['error' => ['code' => 404]], 404) : Http::response(['history' => $this->history, 'historyId' => $this->historyId])],
            ['#/users/me/messages\?#', function (Request $req) {
                $q = $this->q($req);

                return Http::response(['messages' => array_map(fn ($id) => ['id' => $id], $this->lists[$q['labelIds'] ?? ''] ?? [])]);
            }],
            ['#/users/me/messages/([^/?]+)#', function (Request $req) {
                preg_match('#/messages/([^/?]+)#', rawurldecode($req->url()), $m);

                return isset($this->msgs[$m[1]]) ? Http::response($this->msgs[$m[1]]) : Http::response(['error' => ['code' => 404]], 404);
            }],
            ['#/users/me/calendarList#', fn () => Http::response(['items' => [
                ['id' => 'primary-id@example.test', 'summary' => 'Ada', 'primary' => true, 'accessRole' => 'owner'],
                ['id' => 'team@group.calendar.google.com', 'summary' => 'Team', 'accessRole' => 'reader'],
                ['id' => 'busy@example.test', 'summary' => 'Busy only', 'accessRole' => 'freeBusyReader'],
            ]])],
            ['#/calendars/[^/]+/events#', function (Request $req) {
                $q = $this->q($req);

                if (isset($q['syncToken'])) {
                    return $this->syncGone ? Http::response([], 410) : Http::response(['items' => $this->eventChanges, 'nextSyncToken' => $q['syncToken'].'x']);
                }

                return Http::response(['items' => $this->events, 'nextSyncToken' => 'ST1']);
            }],
        ];
    }

    // ---- helpers ------------------------------------------------------------------

    private function link(string $service, string $tenant = self::TENANT_A, ?string $email = null): string
    {
        $this->email = $email ?? $this->email;
        $state = app('encrypter')->encryptString(json_encode(['t' => $tenant, 'u' => 'user-'.$tenant, 's' => $service, 'n' => 'x', 'exp' => time() + 300]));
        $this->get('/api/v1/google-workspace/callback?code=abc&state='.urlencode($state))->assertRedirect('http://app.test/?gws=connected&service='.$service);

        return (string) DB::table('hpbrain_gws_connections')->where('tenant_id', $tenant)->where('service', $service)->value('id');
    }

    /** @param array<int, string> $labels */
    private function gmailScope(array $labels = ['INBOX'], int $days = 90): void
    {
        $this->api('PUT', 'google-workspace/gmail/scope', ['label_ids' => $labels, 'days_back' => $days])->assertOk();
    }

    /** @param array<int, string> $ids */
    private function calScope(array $ids = ['primary-id@example.test'], int $days = 90): void
    {
        $this->api('PUT', 'google-workspace/calendar/scope', ['calendar_ids' => $ids, 'days_back' => $days])->assertOk();
    }

    /** @return array<string, mixed> */
    private function conn(string $service, string $tenant = self::TENANT_A): array
    {
        return (array) $this->api('GET', 'google-workspace', [], $tenant)->json('services.'.$service);
    }

    /** @return array<string, array<string, mixed>> */
    private function payloads(string $prefix, string $tenant = self::TENANT_A): array
    {
        $out = [];

        foreach (DB::table('hpbrain_operational_records')->where('tenant_id', $tenant)->where('dataset', 'like', $prefix.'_%')->get() as $r) {
            $p = json_decode((string) $r->payload, true);
            $out[$p['_src_key']] = $p;
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private function state(string $service): ?array
    {
        $sealed = DB::table('hpbrain_gws_connections')->where('service', $service)->value('sync_state_encrypted');

        return $sealed ? json_decode(app('encrypter')->decryptString($sealed), true) : null;
    }

    /** @return array<int, string> */
    private function urls(): array
    {
        return Http::recorded()->map(fn ($p) => rawurldecode($p[0]->url()))->values()->all();
    }

    // ---- setup, credentials, OAuth --------------------------------------------------

    public function test_not_configured_is_a_409_and_credentials_are_never_returned(): void
    {
        config(['brain.google_drive.client_id' => null, 'brain.google_drive.client_secret' => null]);
        $this->api('GET', 'google-workspace')->assertOk()->assertJsonPath('configured', false)->assertJsonPath('ready', true)
            ->assertJsonPath('credentials.source', null)->assertJsonPath('redirect_uri', 'http://localhost/api/v1/google-workspace/callback')
            ->assertJsonPath('services.gmail', null)->assertJsonPath('services.calendar', null);
        $this->api('POST', 'google-workspace/gmail/connect')->assertStatus(409)->assertJsonPath('error', 'not_configured');
        $this->api('POST', 'google-workspace/calendar/connect')->assertStatus(409)->assertJsonPath('error', 'not_configured');

        // The tenant's Drive app keys are reused (sealed secret, never echoed).
        DB::table('hpbrain_drive_settings')->insert(['tenant_id' => self::TENANT_A, 'client_id' => 'tenant-client.apps.test',
            'client_secret_encrypted' => app('encrypter')->encryptString('tenant-secret-xyz'), 'updated_by' => 'u']);
        $body = $this->api('GET', 'google-workspace')->assertOk()->assertJsonPath('configured', true)
            ->assertJsonPath('credentials.source', 'app')->assertJsonPath('credentials.client_id', 'tenant-client.apps.test')->getContent();
        $this->assertStringNotContainsString('tenant-secret-xyz', $body);
        $this->assertStringNotContainsString('client_secret', $body);

        parse_str((string) parse_url((string) $this->api('POST', 'google-workspace/gmail/connect')->json('url'), PHP_URL_QUERY), $q);
        $this->assertSame('tenant-client.apps.test', $q['client_id']);
    }

    public function test_connect_urls_are_read_only_offline_and_per_service(): void
    {
        foreach (['gmail' => 'gmail.readonly', 'calendar' => 'calendar.readonly'] as $svc => $scope) {
            $url = (string) $this->api('POST', "google-workspace/{$svc}/connect")->assertOk()->json('url');
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

            $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
            $this->assertSame("https://www.googleapis.com/auth/{$scope} openid email", $q['scope']);
            $this->assertSame('offline', $q['access_type']);
            $this->assertSame('consent', $q['prompt']);
            $this->assertSame('http://localhost/api/v1/google-workspace/callback', $q['redirect_uri']);
            $this->assertStringNotContainsString('gsecret-value', $url);
            $state = json_decode(app('encrypter')->decryptString($q['state']), true);
            $this->assertSame([self::TENANT_A, 'user-'.self::TENANT_A, $svc], [$state['t'], $state['u'], $state['s']]);
        }

        $this->api('POST', 'google-workspace/drive/connect')->assertStatus(404);
        $this->api('POST', 'google-workspace/gmail/connect', [], self::TENANT_A, 'viewer')->assertStatus(403);
    }

    public function test_callback_stores_sealed_token_and_rejects_forged_expired_and_denied(): void
    {
        $id = $this->link('gmail');
        $row = DB::table('hpbrain_gws_connections')->where('id', $id)->first();
        $this->assertSame('ada@example.test', $row->account_email);
        $this->assertSame('rt-SECRET', app('encrypter')->decryptString($row->refresh_token_encrypted));
        $this->assertStringNotContainsString('rt-SECRET', $row->refresh_token_encrypted);

        $body = $this->api('GET', 'google-workspace')->getContent();
        foreach (['rt-SECRET', 'at-', 'refresh_token', 'sync_state'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }

        $this->assertSame(['id', 'service', 'account_email', 'account_name', 'scope', 'status', 'status_message', 'last_sync_at', 'last_sync_status', 'last_sync_message', 'record_count', 'created_date'], array_keys($this->conn('gmail')));

        $expired = app('encrypter')->encryptString(json_encode(['t' => '4', 'u' => 'u', 's' => 'calendar', 'n' => 'x', 'exp' => time() - 5]));
        $valid = app('encrypter')->encryptString(json_encode(['t' => '4', 'u' => 'u', 's' => 'calendar', 'n' => 'x', 'exp' => time() + 50]));
        $this->get('/api/v1/google-workspace/callback?code=abc&state=forged')->assertRedirect('http://app.test/?gws=error&reason=bad_state');
        $this->get('/api/v1/google-workspace/callback?code=abc&state='.urlencode($expired))->assertRedirect('http://app.test/?gws=error&service=calendar&reason=bad_state');
        $this->get('/api/v1/google-workspace/callback?error=access_denied&state='.urlencode($valid))->assertRedirect('http://app.test/?gws=denied&service=calendar');
        $this->get('/api/v1/google-workspace/callback')->assertRedirect('http://app.test/?gws=denied');

        $this->tokenError = 'invalid_grant';
        $res = $this->get('/api/v1/google-workspace/callback?code=abc&state='.urlencode($valid));
        $res->assertRedirect('http://app.test/?gws=error&service=calendar&reason=authorization_failed');
        $this->assertStringNotContainsString('SECRET-DETAIL', (string) $res->headers->get('Location'));
        $this->assertSame(0, DB::table('hpbrain_gws_connections')->where('service', 'calendar')->count());
    }

    public function test_tenants_are_isolated(): void
    {
        $this->link('gmail');
        $this->gmailScope();
        $this->assertSame([], $this->conn('gmail', self::TENANT_B));
        $this->api('GET', 'google-workspace/gmail/labels', [], self::TENANT_B)->assertStatus(404)->assertJsonPath('error', 'not_connected');
        $this->api('POST', 'google-workspace/gmail/sync', [], self::TENANT_B)->assertStatus(404);
        $this->api('PUT', 'google-workspace/gmail/scope', ['label_ids' => ['INBOX'], 'days_back' => 30], self::TENANT_B)->assertStatus(404);
        $this->api('DELETE', 'google-workspace/gmail', [], self::TENANT_B)->assertOk();
        $this->assertSame(1, DB::table('hpbrain_gws_connections')->where('tenant_id', self::TENANT_A)->count(), 'tenant B cannot disconnect tenant A');

        $this->link('gmail', self::TENANT_B, 'bee@example.test');
        $this->assertSame('bee@example.test', $this->conn('gmail', self::TENANT_B)['account_email']);
        $this->assertSame('ada@example.test', $this->conn('gmail')['account_email']);
    }

    public function test_scope_is_validated_and_checked_against_the_account(): void
    {
        $this->link('gmail');
        $this->link('calendar');
        $labels = $this->api('GET', 'google-workspace/gmail/labels')->assertOk()->json('labels');
        $this->assertSame(['INBOX', 'SENT', 'Label_9'], array_column($labels, 'id'), 'drafts, spam and trash are never offered');

        $cals = $this->api('GET', 'google-workspace/calendar/calendars')->assertOk()->json('calendars');
        $this->assertSame(['primary-id@example.test', 'team@group.calendar.google.com'], array_column($cals, 'id'), 'free/busy-only calendars cannot be read');

        $put = fn (array $b) => $this->api('PUT', 'google-workspace/gmail/scope', $b);
        $put(['label_ids' => [], 'days_back' => 30])->assertStatus(422);
        $put(['label_ids' => ['INBOX'], 'days_back' => 45])->assertStatus(422);
        $put(['label_ids' => array_map(fn ($i) => 'L'.$i, range(1, 11)), 'days_back' => 30])->assertStatus(422);
        $put(['label_ids' => ['IN BOX/../'], 'days_back' => 30])->assertStatus(422);
        $put(['label_ids' => ['DRAFT'], 'days_back' => 30])->assertStatus(422)->assertJsonPath('error', 'bad_scope');
        $put(['label_ids' => ['Nope'], 'days_back' => 30])->assertStatus(422)->assertJsonPath('error', 'bad_scope');
        $this->api('PUT', 'google-workspace/calendar/scope', ['calendar_ids' => array_map(fn ($i) => "c{$i}@x.test", range(1, 6)), 'days_back' => 30])->assertStatus(422);
        $this->api('PUT', 'google-workspace/calendar/scope', ['calendar_ids' => ['busy@example.test'], 'days_back' => 30])->assertStatus(422)->assertJsonPath('error', 'bad_scope');

        $this->api('POST', 'google-workspace/gmail/sync')->assertStatus(422)->assertJsonPath('error', 'no_scope');
        $this->gmailScope(['INBOX', 'Label_9'], 180);
        $this->assertSame(['INBOX', 'Label_9'], $this->conn('gmail')['scope']['label_ids']);
        $this->assertSame('Clients', $this->conn('gmail')['scope']['label_names']['Label_9']);
    }

    // ---- Gmail sync -------------------------------------------------------------------

    public function test_gmail_sync_imports_skips_drafts_and_spam_stores_no_attachments_or_recipients_and_never_duplicates(): void
    {
        $this->link('gmail');
        $this->gmailScope();
        $this->api('POST', 'google-workspace/gmail/sync')->assertStatus(202);

        $rows = $this->payloads('gmail');
        $this->assertSame(['msg:m1', 'msg:m2'], array_keys($rows));
        $this->assertSame('Bob Sender <bob@corp.test>', $rows['msg:m1']['sender']);
        $this->assertSame('Q3 numbers', $rows['msg:m1']['subject']);
        $this->assertStringContainsString('Quarterly numbers', $rows['msg:m1']['text']);
        $this->assertSame('https://mail.google.com/mail/u/0/#all/m1', $rows['msg:m1']['web_link']);
        $this->assertSame('INBOX', $rows['msg:m1']['labels']);
        $all = json_encode($rows);
        $this->assertStringNotContainsString('ATTACHMENT-BYTES', $all);
        $this->assertStringNotContainsString('secret-recipient', $all);

        $c = $this->conn('gmail');
        $this->assertSame('success', $c['last_sync_status']);
        $this->assertSame(2, $c['record_count']);
        $this->assertStringContainsString('1 draft', (string) $c['last_sync_message']);
        $this->assertStringContainsString('1 spam/trash', (string) $c['last_sync_message']);
        $this->assertSame('100', $this->state('gmail')['history_id']);

        // Incremental: m3 arrived, m2 was deleted and m1 moved to trash; nothing is duplicated.
        $this->msgs['m3'] = $this->msg('m3', ['INBOX'], 'Third', 'Third');
        $this->msgs['m1']['labelIds'] = ['TRASH'];
        $this->historyId = '150';
        $this->history = [['messagesAdded' => [['message' => ['id' => 'm3']]], 'messagesDeleted' => [['message' => ['id' => 'm2']]], 'labelsAdded' => [['message' => ['id' => 'm1']]]]];
        $this->api('POST', 'google-workspace/gmail/sync')->assertStatus(202);

        $this->assertSame(['msg:m1', 'msg:m2', 'msg:m3'], array_keys($this->payloads('gmail')), 'removals are reported, not propagated');
        $this->assertSame('150', $this->state('gmail')['history_id']);
        $this->assertStringContainsString('2 removed upstream', (string) $this->conn('gmail')['last_sync_message']);
        $this->assertCount(1, array_filter($this->urls(), fn ($u) => str_contains($u, '/messages?')), 'the second run used history, not a full listing');
        $this->assertSame(3, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->where('dataset', 'like', 'gmail_%')->count());
    }

    public function test_an_expired_history_id_triggers_a_full_resync_and_says_so(): void
    {
        $this->link('gmail');
        $this->gmailScope();
        $this->api('POST', 'google-workspace/gmail/sync')->assertStatus(202);
        $this->historyGone = true;
        $this->historyId = '300';
        $this->api('POST', 'google-workspace/gmail/sync')->assertStatus(202);

        $this->assertStringContainsString('full resync', (string) $this->conn('gmail')['last_sync_message']);
        $this->assertSame('success', $this->conn('gmail')['last_sync_status']);
        $this->assertSame('300', $this->state('gmail')['history_id']);
        $this->assertCount(2, $this->payloads('gmail'));
    }

    public function test_changing_labels_or_days_discards_the_cursor(): void
    {
        $this->link('gmail');
        $this->gmailScope();
        $this->api('POST', 'google-workspace/gmail/sync')->assertStatus(202);
        $this->assertNotNull($this->state('gmail'));
        $this->gmailScope(['INBOX', 'SENT']);
        $this->assertNull($this->state('gmail'));
    }

    // ---- Calendar sync -----------------------------------------------------------------

    public function test_calendar_sync_skips_private_and_cancelled_uses_sync_token_and_resyncs_on_410(): void
    {
        $this->link('calendar');
        $this->calScope();
        $this->api('POST', 'google-workspace/calendar/sync')->assertStatus(202);

        $rows = $this->payloads('gcal');
        $this->assertCount(2, $rows);
        $e1 = array_values(array_filter($rows, fn ($r) => $r['item_id'] === 'e1'))[0];
        $this->assertSame('Board meeting', $e1['subject']);
        $this->assertSame('boss@corp.test', $e1['sender']);
        $this->assertSame('Room 1', $e1['location']);
        $this->assertStringContainsString('Agenda', $e1['text']);
        $this->assertStringNotContainsString('hidden@corp.test', json_encode($rows));
        $this->assertStringContainsString('Skipped: 1 private event, 1 cancelled event', (string) $this->conn('calendar')['last_sync_message']);
        $this->assertSame('ST1', $this->state('calendar')['calendars']['primary-id@example.test']['token']);

        // Incremental: e5 added, e1 cancelled upstream (kept, reported).
        $this->eventChanges = [
            ['id' => 'e5', 'status' => 'confirmed', 'summary' => 'New', 'start' => ['dateTime' => gmdate('c', time() + 3600)], 'end' => ['dateTime' => gmdate('c', time() + 7200)]],
            ['id' => 'e1', 'status' => 'cancelled'],
        ];
        $this->api('POST', 'google-workspace/calendar/sync')->assertStatus(202);
        $this->assertCount(3, $this->payloads('gcal'), 'no duplicates, removals not propagated');
        $this->assertStringContainsString('1 removed upstream', (string) $this->conn('calendar')['last_sync_message']);
        $this->assertCount(1, array_filter($this->urls(), fn ($u) => str_contains($u, 'timeMin=')), 'second run sent a syncToken instead of a window');

        $this->syncGone = true;
        $this->api('POST', 'google-workspace/calendar/sync')->assertStatus(202);
        $this->assertStringContainsString('full resync', (string) $this->conn('calendar')['last_sync_message']);
        $this->assertSame('success', $this->conn('calendar')['last_sync_status']);
        $this->assertSame('ST1', $this->state('calendar')['calendars']['primary-id@example.test']['token']);
    }

    // ---- token handling, throttling, errors ----------------------------------------------

    public function test_a_401_refreshes_the_token_once_and_a_repeat_asks_to_reconnect(): void
    {
        $this->link('gmail');
        $this->gmailScope();
        $first = true;
        $this->on('#/users/me/profile#', function () use (&$first) {
            if ($first) {
                $first = false;

                return Http::response(['error' => ['code' => 401]], 401);
            }

            return Http::response(['historyId' => '100']);
        });
        $this->api('POST', 'google-workspace/gmail/sync')->assertStatus(202);
        $this->assertSame('success', $this->conn('gmail')['last_sync_status']);

        $this->on('#/users/me/(profile|history)#', fn () => Http::response(['error' => ['code' => 401]], 401));
        $this->api('POST', 'google-workspace/gmail/sync')->assertStatus(202);
        $this->assertSame('reauthorize', $this->conn('gmail')['status']);
    }

    public function test_invalid_grant_marks_reauthorize_without_leaking(): void
    {
        $this->link('gmail');
        $this->gmailScope();
        $this->tokenError = 'invalid_grant';
        $this->api('POST', 'google-workspace/gmail/sync')->assertStatus(202);
        $c = $this->conn('gmail');
        $this->assertSame('reauthorize', $c['status']);
        $this->assertSame('failed', $c['last_sync_status']);
        $this->assertStringNotContainsString('SECRET-DETAIL', json_encode($c));
        $this->api('GET', 'google-workspace/gmail/labels')->assertStatus(401)->assertJsonPath('error', 'reauthorize');
    }

    public function test_429_honours_retry_after_through_the_injectable_sleeper_and_is_bounded(): void
    {
        $this->link('gmail');
        $n = 0;
        $this->on('#/users/me/labels#', function () use (&$n) {
            return ++$n <= 2 ? Http::response(['error' => ['code' => 429]], 429, ['Retry-After' => '7']) : Http::response(['labels' => [['id' => 'INBOX', 'name' => 'INBOX', 'type' => 'system']]]);
        });
        $this->api('GET', 'google-workspace/gmail/labels')->assertOk();
        $this->assertSame([7, 7], $this->sleeps);

        $this->sleeps = [];
        $this->on('#/users/me/labels#', fn () => Http::response(['error' => ['code' => 429]], 429, ['Retry-After' => '999']));
        $this->api('GET', 'google-workspace/gmail/labels')->assertStatus(429)->assertJsonPath('error', 'rate_limited');
        $this->assertSame([30, 30], $this->sleeps, 'each wait is capped and the total is bounded');
    }

    public function test_server_supplied_page_tokens_cannot_smuggle_urls(): void
    {
        $this->link('gmail');
        $this->gmailScope();
        $this->on('#/users/me/messages\?#', fn () => Http::response(['messages' => [['id' => 'm1']], 'nextPageToken' => 'https://evil.test/x?y=1']));
        $this->api('POST', 'google-workspace/gmail/sync')->assertStatus(202);
        $this->assertSame('failed', $this->conn('gmail')['last_sync_status']);

        foreach ($this->urls() as $u) {
            $this->assertContains((string) parse_url($u, PHP_URL_HOST), ['accounts.google.com', 'oauth2.googleapis.com', 'gmail.googleapis.com', 'www.googleapis.com']);
            $this->assertStringNotContainsString('rt-SECRET', $u);
        }
    }

    public function test_disconnect_wipes_token_and_state_keeps_records_and_calls_nobody(): void
    {
        $this->link('gmail');
        $this->link('calendar');
        $this->gmailScope();
        $this->api('POST', 'google-workspace/gmail/sync')->assertStatus(202);
        $before = count($this->urls());

        $this->api('DELETE', 'google-workspace/gmail')->assertOk()->assertJsonPath('disconnected', true);
        $this->assertSame(0, DB::table('hpbrain_gws_connections')->where('service', 'gmail')->count());
        $this->assertSame(1, DB::table('hpbrain_gws_connections')->where('service', 'calendar')->count());
        $this->assertSame(2, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->count());
        $this->assertCount($before, $this->urls(), 'no revoke call: it would end the Drive connector\'s grant too');
        $this->api('DELETE', 'google-workspace/gmail')->assertOk();
    }

    public function test_a_missing_table_degrades_to_migration_pending(): void
    {
        Schema::drop('hpbrain_gws_connections');
        $body = $this->api('GET', 'google-workspace')->assertOk()->assertJsonPath('ready', false)->getContent();
        $this->assertStringNotContainsString('SQLSTATE', $body);

        foreach ([['POST', 'google-workspace/gmail/connect'], ['POST', 'google-workspace/calendar/sync'], ['GET', 'google-workspace/gmail/labels'], ['PUT', 'google-workspace/calendar/scope']] as [$m, $u]) {
            $r = $this->api($m, $u, $m === 'PUT' ? ['calendar_ids' => ['a@b.test'], 'days_back' => 30] : [])->assertStatus(409)->assertJsonPath('error', 'migration_pending');
            $this->assertStringNotContainsString('SQLSTATE', $r->getContent());
        }

        $this->api('DELETE', 'google-workspace/calendar')->assertOk();
    }
}
