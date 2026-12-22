<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\Microsoft\MicrosoftGraphClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * SharePoint + Outlook connectors with Microsoft fully faked: no network, no real tenant.
 *
 * Http::fake stubs accumulate and the first match wins, so ONE catch-all stub is registered and it
 * dispatches to $this->handlers (newest first). Tests change behaviour by prepending a handler or
 * by changing the properties the default handlers read at call time.
 */
final class MicrosoftConnectorsTest extends ConnectorTestCase
{
    private const SITE = 'contoso.sharepoint.com,11111111-aaaa,22222222-bbbb';
    private const DRIVE = 'b!DRIVE1';
    private const GRAPH = 'https://graph.microsoft.com/v1.0';

    /** @var array<int, array{0: string, 1: \Closure}> */
    private array $handlers = [];
    /** @var array<int, int> seconds the client asked to sleep */
    private array $sleeps = [];
    private string $tokenError = '';        // '' = tokens issue fine; else the OAuth error code returned with HTTP 400
    private int $tokenCalls = 0;
    private bool $rotate = false;
    private string $meEmail = 'admin@contoso.example';

    // SharePoint fixtures
    /** @var array<int, array<int, array<string, mixed>>> pages of the initial delta */
    private array $spPages = [];
    /** @var array<int, array<string, mixed>> */
    private array $spChanges = [];
    private bool $spGone = false;
    /** @var array<string, string> item id => file body */
    private array $contents = [];
    /** @var array<string, string> item id => redirect Location */
    private array $redirects = [];

    // Outlook fixtures
    /** @var array<int, array<string, mixed>> */
    private array $mail = [];
    /** @var array<int, array<string, mixed>> */
    private array $mailChanges = [];
    private bool $mailGone = false;
    /** @var array<int, array<string, mixed>> */
    private array $events = [];
    /** @var array<int, array<string, mixed>> */
    private array $eventChanges = [];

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
            'brain.microsoft.client_id' => 'client-guid', 'brain.microsoft.client_secret' => 'csecret-value',
            'brain.microsoft.directory' => 'organizations',
            'brain.microsoft.redirect_uri' => 'http://localhost/api/v1/microsoft/callback', 'brain.microsoft.frontend_url' => 'http://app.test',
        ]);
        $this->app['config']->set('queue.default', 'sync');
        $this->app->instance(MicrosoftGraphClient::class, (new MicrosoftGraphClient())->withSleeper(function (int $s): void {
            $this->sleeps[] = $s;
        }));

        $this->defaultFixtures();
        $this->installDefaultHandlers();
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

    /** Prepend a handler (newest wins). */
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

    private function installDefaultHandlers(): void
    {
        $g = self::GRAPH;
        $this->handlers = [
            ['#login\.microsoftonline\.com/.+/oauth2/v2\.0/token#', function (Request $req) {
                $this->tokenCalls++;

                if ($this->tokenError !== '') {
                    return Http::response(['error' => $this->tokenError, 'error_description' => 'AADSTS-SECRET-DETAIL'], 400);
                }

                $refresh = ($req['grant_type'] ?? '') === 'authorization_code' ? 'rt-SECRET' : ($this->rotate ? 'rt-ROTATED' : null);

                return Http::response(array_filter(['access_token' => 'at-'.$this->tokenCalls, 'refresh_token' => $refresh, 'expires_in' => 3600]));
            }],
            ['#/v1\.0/me(\?|$)#', fn () => Http::response(['displayName' => 'Ada Admin', 'mail' => $this->meEmail, 'userPrincipalName' => 'ada@upn.example'])],
            // SharePoint browsing
            ['#/v1\.0/sites\?#', fn () => Http::response(['value' => [['id' => self::SITE, 'displayName' => 'Policies', 'webUrl' => 'https://contoso.sharepoint.com/sites/p']]])],
            ['#/v1\.0/sites/[^/]+/drives#', fn () => Http::response(['value' => [['id' => self::DRIVE, 'name' => 'Documents', 'driveType' => 'documentLibrary', 'webUrl' => 'x']]])],
            ['#/v1\.0/drives/b!DRIVE1/root/children#', fn () => Http::response(['value' => [
                ['id' => 'F-DOCS', 'name' => 'Docs', 'folder' => ['childCount' => 2]],
                ['id' => 'FILE-X', 'name' => 'loose.txt', 'file' => ['mimeType' => 'text/plain']],
                ['id' => 'F-OTHER', 'name' => 'Other', 'folder' => ['childCount' => 0]],
            ]])],
            ['#/v1\.0/drives/b!DRIVE1/items/F-DOCS/children#', fn () => Http::response(['value' => [['id' => 'F-SUB', 'name' => 'Sub', 'folder' => []]]])],
            ['#/v1\.0/drives/b!DRIVE1/items/F-DOCS(\?|$)#', fn () => Http::response(['id' => 'F-DOCS', 'name' => 'Docs', 'folder' => ['childCount' => 2], 'parentReference' => ['path' => '/drives/b!DRIVE1/root:']])],
            ['#/v1\.0/drives/b!DRIVE1/items/FILE-X(\?|$)#', fn () => Http::response(['id' => 'FILE-X', 'name' => 'loose.txt', 'file' => ['mimeType' => 'text/plain'], 'parentReference' => ['path' => '/drives/b!DRIVE1/root:']])],
            ['#/v1\.0/drives/b!DRIVE1/items/[^/]+/content$#', function (Request $req) {
                preg_match('#/items/([^/]+)/content#', rawurldecode($req->url()), $m);

                if (isset($this->redirects[$m[1]])) {
                    return Http::response('', 302, ['Location' => $this->redirects[$m[1]]]);
                }

                return isset($this->contents[$m[1]]) ? Http::response($this->contents[$m[1]]) : Http::response('', 404);
            }],
            ['#/v1\.0/drives/b!DRIVE1/root/delta#', fn (Request $req) => $this->spDelta($req)],
            ['#/v1\.0/drives/b!DRIVE1(\?|$)#', fn () => Http::response(['id' => self::DRIVE, 'name' => 'Documents'])],
            // Files served from a pre-authenticated SharePoint URL
            ['#^https://contoso\.sharepoint\.com/download#', fn () => Http::response('downloaded via redirect')],
            // Outlook
            ['#/v1\.0/me/mailFolders\?#', fn () => Http::response(['value' => [
                ['id' => 'INBOX', 'displayName' => 'Inbox', 'totalItemCount' => 12],
                ['id' => 'SENT', 'displayName' => 'Sent Items', 'totalItemCount' => 3],
            ]])],
            ['#/v1\.0/me/mailFolders/([^/]+)/messages/delta#', fn (Request $req) => $this->mailDelta($req)],
            ['#/v1\.0/me/mailFolders/(INBOX|SENT|FOLD-[A-Z0-9]+)(\?|$)#', function (Request $req) {
                preg_match('#/mailFolders/([^/?]+)#', rawurldecode($req->url()), $m);

                return Http::response(['id' => $m[1], 'displayName' => ['INBOX' => 'Inbox', 'SENT' => 'Sent Items'][$m[1]] ?? $m[1]]);
            }],
            ['#/v1\.0/me/calendarView/delta#', fn (Request $req) => $this->calendarDelta($req)],
        ];
    }

    private function defaultFixtures(): void
    {
        $dp = '/drives/b!DRIVE1/root:/Docs';
        $this->spPages = [
            [
                ['id' => 'ROOT', 'name' => 'root', 'folder' => [], 'parentReference' => []],
                ['id' => 'F-DOCS', 'name' => 'Docs', 'folder' => [], 'parentReference' => ['id' => 'ROOT']],
                ['id' => 'F-SUB', 'name' => 'Sub', 'folder' => [], 'parentReference' => ['id' => 'F-DOCS']],
                ['id' => 'F-OTHER', 'name' => 'Other', 'folder' => [], 'parentReference' => ['id' => 'ROOT']],
                $this->file('f1', 'notes.txt', 'F-DOCS', 20, 'text/plain', '2026-12-01T10:00:00Z', $dp),
                $this->file('f2', 'report.docx', 'F-SUB', 5000, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', '2026-12-02T10:00:00Z'),
            ],
            [
                $this->file('f3', 'readme.md', 'F-OTHER', 30, 'text/markdown', '2026-12-03T10:00:00Z', '/drives/b!DRIVE1/root:/Other'),
                $this->file('f4', 'page.html', 'F-DOCS', 80, 'text/html', '2026-12-04T10:00:00Z', $dp),
                $this->file('f5', 'big.csv', 'F-DOCS', 3_000_000, 'text/csv', '2026-12-05T10:00:00Z', $dp),
                $this->file('f6', 'long.txt', 'F-DOCS', 10000, 'text/plain', '2026-12-06T10:00:00Z', $dp),
            ],
        ];
        $this->spChanges = [];
        $this->contents = [
            'f1' => 'Leave policy: 12 days.', 'f3' => 'other folder', 'f6' => str_repeat('x', 10000), 'f5' => 'never fetched',
            'f4' => '<html><head><style>p{color:red}</style><script>alert(1)</script></head><body><h1>Title</h1><p>Fee &amp; policy</p></body></html>',
        ];

        $this->mail = [
            ['id' => 'm1', 'subject' => 'Budget', 'from' => ['emailAddress' => ['name' => 'Bob', 'address' => 'bob@x.example']], 'receivedDateTime' => '2026-12-10T09:00:00Z', 'webLink' => 'https://outlook/m1', 'bodyPreview' => 'prev', 'body' => ['contentType' => 'text', 'content' => 'Budget approved for Q1.'], 'sensitivity' => 'normal', 'isDraft' => false, 'parentFolderId' => 'INBOX', 'toRecipients' => [['emailAddress' => ['address' => 'secret.recipient@x.example']]]],
            ['id' => 'm2', 'subject' => 'Salary review', 'from' => ['emailAddress' => ['name' => 'HR', 'address' => 'hr@x.example']], 'receivedDateTime' => '2026-12-10T10:00:00Z', 'body' => ['content' => 'private stuff'], 'sensitivity' => 'private', 'isDraft' => false],
            ['id' => 'm3', 'subject' => 'Legal', 'from' => ['emailAddress' => ['address' => 'legal@x.example']], 'receivedDateTime' => '2026-12-10T11:00:00Z', 'body' => ['content' => 'confidential stuff'], 'sensitivity' => 'confidential', 'isDraft' => false],
            ['id' => 'm4', 'subject' => 'Unsent', 'receivedDateTime' => '2026-12-10T12:00:00Z', 'body' => ['content' => 'draft'], 'sensitivity' => 'normal', 'isDraft' => true],
            ['id' => 'm5', 'subject' => '', 'from' => ['emailAddress' => ['address' => 'noreply@x.example']], 'receivedDateTime' => '2026-12-11T08:00:00Z', 'body' => ['content' => ''], 'bodyPreview' => 'Only a preview', 'sensitivity' => 'normal', 'isDraft' => false],
        ];
        $this->mailChanges = [];
        $this->events = [
            ['id' => 'e1', 'subject' => 'Board meeting', 'start' => ['dateTime' => '2026-12-20T09:00:00.0000000', 'timeZone' => 'UTC'], 'end' => ['dateTime' => '2026-12-20T10:00:00.0000000', 'timeZone' => 'UTC'], 'organizer' => ['emailAddress' => ['name' => 'Eve', 'address' => 'eve@x.example']], 'location' => ['displayName' => 'Room 4'], 'bodyPreview' => 'Agenda', 'webLink' => 'https://outlook/e1', 'sensitivity' => 'normal', 'isCancelled' => false],
            ['id' => 'e2', 'subject' => 'Doctor', 'start' => ['dateTime' => '2026-12-21T09:00:00.0000000'], 'sensitivity' => 'private', 'isCancelled' => false],
            ['id' => 'e3', 'subject' => 'Cancelled sync', 'start' => ['dateTime' => '2026-12-22T09:00:00.0000000'], 'sensitivity' => 'normal', 'isCancelled' => true],
        ];
        $this->eventChanges = [];
    }

    /** @return array<string, mixed> */
    private function file(string $id, string $name, string $parent, int $size, string $mime, string $modified, ?string $path = null): array
    {
        return ['id' => $id, 'name' => $name, 'size' => $size, 'file' => ['mimeType' => $mime], 'lastModifiedDateTime' => $modified,
            'webUrl' => 'https://contoso.sharepoint.com/'.$name, 'parentReference' => array_filter(['id' => $parent, 'path' => $path])];
    }

    private function spDelta(Request $req): mixed
    {
        $q = $this->q($req);
        $g = self::GRAPH.'/drives/'.self::DRIVE.'/root/delta';

        if (isset($q['token'])) {
            if ($q['token'] === 'D1' && $this->spGone) {
                return Http::response(['error' => ['code' => 'resyncRequired']], 410);
            }

            return Http::response(['value' => $q['token'] === 'D1' ? $this->spChanges : [], '@odata.deltaLink' => $g.'?token='.$q['token'].'x']);
        }

        $i = (int) ($q['skiptoken'] ?? 0);
        $page = ['value' => $this->spPages[$i] ?? []];

        if (isset($this->spPages[$i + 1])) {
            $page['@odata.nextLink'] = $g.'?skiptoken='.($i + 1);
        } else {
            $page['@odata.deltaLink'] = $g.'?token=D'.(count(array_filter($this->recordedPaths(), fn ($u) => str_contains($u, 'root/delta') && ! str_contains($u, 'token=') && ! str_contains($u, 'skiptoken='))));
        }

        return Http::response($page);
    }

    /** @return array<int, string> */
    private function recordedPaths(): array
    {
        return Http::recorded()->map(fn ($pair) => rawurldecode($pair[0]->url()))->values()->all();
    }

    private function mailDelta(Request $req): mixed
    {
        preg_match('#/mailFolders/([^/]+)/messages/delta#', rawurldecode($req->url()), $m);
        $q = $this->q($req);
        $link = self::GRAPH.'/me/mailFolders/'.$m[1].'/messages/delta';

        if (isset($q['$deltatoken'])) {
            if ($this->mailGone) {
                return Http::response([], 410);
            }

            return Http::response(['value' => $this->mailChanges, '@odata.deltaLink' => $link.'?$deltatoken='.$q['$deltatoken'].'x']);
        }

        return Http::response(['value' => $this->mail, '@odata.deltaLink' => $link.'?$deltatoken=MD']);
    }

    private function calendarDelta(Request $req): mixed
    {
        $q = $this->q($req);
        $link = self::GRAPH.'/me/calendarView/delta';

        if (isset($q['$deltatoken'])) {
            return Http::response(['value' => $this->eventChanges, '@odata.deltaLink' => $link.'?$deltatoken='.$q['$deltatoken'].'x']);
        }

        return Http::response(['value' => $this->events, '@odata.deltaLink' => $link.'?$deltatoken=CD']);
    }

    // ---- helpers ---------------------------------------------------------------

    /** Complete a sign-in through the public callback with a hand-made state; returns the connection id. */
    private function link(string $service, string $tenant = self::TENANT_A, string $email = 'admin@contoso.example'): string
    {
        $this->meEmail = $email;
        $state = app('encrypter')->encryptString(json_encode(['t' => $tenant, 'u' => 'user-'.$tenant, 's' => $service, 'n' => 'x', 'exp' => time() + 300]));
        $this->get('/api/v1/microsoft/callback?code=abc&state='.urlencode($state))->assertRedirect('http://app.test/?microsoft=connected&service='.$service);

        return (string) DB::table('hpbrain_ms_connections')->where('tenant_id', $tenant)->where('service', $service)->value('id');
    }

    private function chooseDrive(?string $folder = null, string $tenant = self::TENANT_A): void
    {
        $this->api('PUT', 'microsoft/sharepoint/scope', array_filter([
            'site_id' => self::SITE, 'site_name' => 'Policies', 'drive_id' => self::DRIVE, 'drive_name' => 'Documents', 'folder_id' => $folder,
        ]), $tenant)->assertOk();
    }

    private function chooseMail(bool $calendar = false, int $days = 90, array $folders = ['INBOX']): void
    {
        $this->api('PUT', 'microsoft/outlook/scope', ['folder_ids' => $folders, 'include_calendar' => $calendar, 'days_back' => $days])->assertOk();
    }

    private function conn(string $service, string $tenant = self::TENANT_A): array
    {
        return (array) $this->api('GET', 'microsoft', [], $tenant)->json('services.'.$service);
    }

    /** @return array<int, array<string, mixed>> payloads of the dataset's records, keyed by _src_key */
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
    private function urlsMatching(string $needle): array
    {
        return array_values(array_filter($this->recordedPaths(), fn ($u) => str_contains($u, $needle)));
    }

    private function state(string $service, string $tenant = self::TENANT_A): ?array
    {
        $sealed = DB::table('hpbrain_ms_connections')->where('tenant_id', $tenant)->where('service', $service)->value('delta_state_encrypted');

        return $sealed ? json_decode(app('encrypter')->decryptString($sealed), true) : null;
    }

    // ---- setup, credentials, permissions --------------------------------------

    public function test_reports_not_configured_and_refuses_to_start(): void
    {
        config(['brain.microsoft.client_id' => null, 'brain.microsoft.client_secret' => null]);

        $this->api('GET', 'microsoft')->assertOk()->assertJsonPath('configured', false)->assertJsonPath('ready', true)
            ->assertJsonPath('services.sharepoint', null)->assertJsonPath('services.outlook', null)
            ->assertJsonPath('credentials.source', null)->assertJsonPath('credentials.can_save', true)->assertJsonPath('redirect_uri', 'http://localhost/api/v1/microsoft/callback');
        $this->api('POST', 'microsoft/sharepoint/connect')->assertStatus(409)->assertJsonPath('error', 'not_configured');
        $this->api('POST', 'microsoft/outlook/connect')->assertStatus(409)->assertJsonPath('error', 'not_configured');
    }

    public function test_unknown_service_is_a_404_and_everything_needs_the_settings_permission(): void
    {
        $this->api('POST', 'microsoft/bogus/connect')->assertStatus(404);
        $this->api('POST', 'microsoft/bogus/sync')->assertStatus(404);
        $this->api('DELETE', 'microsoft/bogus')->assertStatus(404);

        foreach ([['GET', 'microsoft'], ['PUT', 'microsoft/credentials'], ['DELETE', 'microsoft/credentials'], ['POST', 'microsoft/sharepoint/connect'], ['POST', 'microsoft/outlook/sync'],
            ['GET', 'microsoft/sharepoint/sites?search=ab'], ['GET', 'microsoft/sharepoint/sites/x/drives'], ['GET', 'microsoft/sharepoint/drives/x/folders'],
            ['PUT', 'microsoft/sharepoint/scope'], ['GET', 'microsoft/outlook/folders'], ['PUT', 'microsoft/outlook/scope'], ['DELETE', 'microsoft/outlook']] as [$m, $u]) {
            $this->api($m, $u, [], self::TENANT_A, 'viewer')->assertStatus(403);
        }

        // Only the callback is public.
        $this->assertContains($this->json('GET', '/api/v1/microsoft')->status(), [401, 403]);
    }

    public function test_an_admin_can_enter_the_entra_app_and_the_secret_is_never_returned(): void
    {
        config(['brain.microsoft.client_id' => null, 'brain.microsoft.client_secret' => null]);

        $res = $this->api('PUT', 'microsoft/credentials', ['client_id' => 'aaaa-bbbb', 'client_secret' => 'Sup3r~secret.value', 'directory' => 'contoso.onmicrosoft.com']);
        $res->assertOk()->assertJsonPath('configured', true)->assertJsonPath('credentials.source', 'app')
            ->assertJsonPath('credentials.client_id', 'aaaa-bbbb')->assertJsonPath('credentials.directory', 'contoso.onmicrosoft.com');
        $this->assertStringNotContainsString('Sup3r', $res->getContent());
        $this->assertStringNotContainsString('Sup3r', $this->api('GET', 'microsoft')->getContent());

        $stored = DB::table('hpbrain_ms_settings')->first();
        $this->assertSame(self::TENANT_A, $stored->tenant_id);
        $this->assertStringNotContainsString('Sup3r', (string) $stored->client_secret_encrypted);
        $this->assertSame('Sup3r~secret.value', app('encrypter')->decryptString($stored->client_secret_encrypted));

        // The sign-in URL uses THIS organization's app and directory.
        $url = (string) $this->api('POST', 'microsoft/sharepoint/connect')->assertOk()->json('url');
        $this->assertStringStartsWith('https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/authorize?', $url);
        $this->assertStringContainsString('client_id=aaaa-bbbb', $url);
        $this->assertStringNotContainsString('Sup3r', $url);

        // Another organization is unaffected.
        $this->api('GET', 'microsoft', [], self::TENANT_B)->assertJsonPath('configured', false)->assertJsonPath('credentials.client_id', null)->assertJsonPath('credentials.directory', 'organizations');
    }

    public function test_credentials_validation_and_clearing(): void
    {
        $ok = ['client_id' => 'a.b-c_d', 'client_secret' => 'longenough1'];

        $this->api('PUT', 'microsoft/credentials', ['client_id' => 'bad id!'] + $ok)->assertStatus(422);
        $this->api('PUT', 'microsoft/credentials', ['client_secret' => 'short'] + $ok)->assertStatus(422);
        $this->api('PUT', 'microsoft/credentials', ['client_secret' => 'has space inside'] + $ok)->assertStatus(422);
        $this->api('PUT', 'microsoft/credentials', ['directory' => 'evil.example/../x'] + $ok)->assertStatus(422);
        $this->api('PUT', 'microsoft/credentials', ['directory' => 'not a domain'] + $ok)->assertStatus(422);
        $this->api('PUT', 'microsoft/credentials', ['client_id' => ''] + $ok)->assertStatus(422);
        $this->assertSame(0, DB::table('hpbrain_ms_settings')->count());

        foreach (['common', 'organizations', 'consumers', '72f988bf-86f1-41af-91ab-2d7cd011db47', 'contoso.com'] as $dir) {
            $this->api('PUT', 'microsoft/credentials', ['directory' => $dir] + $ok)->assertOk()->assertJsonPath('credentials.directory', $dir);
        }

        // Omitting the directory keeps the saved one; the default is "organizations".
        $this->api('PUT', 'microsoft/credentials', $ok)->assertOk()->assertJsonPath('credentials.directory', 'contoso.com');
        $this->api('DELETE', 'microsoft/credentials')->assertOk()->assertJsonPath('credentials.source', 'server');
        $this->assertSame(0, DB::table('hpbrain_ms_settings')->count());
        $this->api('PUT', 'microsoft/credentials', $ok, self::TENANT_B)->assertOk()->assertJsonPath('credentials.directory', 'organizations');
    }

    public function test_changing_the_app_marks_existing_sign_ins_for_reconnect(): void
    {
        $this->link('sharepoint');
        $this->link('outlook');
        $this->api('PUT', 'microsoft/credentials', ['client_id' => 'new.client', 'client_secret' => 'longenough1'])->assertOk()
            ->assertJsonPath('services.sharepoint.status', 'reauthorize')->assertJsonPath('services.outlook.status', 'reauthorize');

        $this->link('sharepoint');   // signing in again restores it
        $this->assertSame('connected', $this->conn('sharepoint')['status']);

        // Same app again: nothing changes.
        $this->api('PUT', 'microsoft/credentials', ['client_id' => 'new.client', 'client_secret' => 'otherlongsecret'])->assertOk()->assertJsonPath('services.sharepoint.status', 'connected');
        $this->api('DELETE', 'microsoft/credentials')->assertOk()->assertJsonPath('services.sharepoint.status', 'reauthorize');
    }

    // ---- authorization -----------------------------------------------------------

    public function test_connect_returns_a_read_only_authorization_url_per_service(): void
    {
        foreach (['sharepoint' => ['offline_access', 'User.Read', 'Sites.Read.All', 'Files.Read.All'], 'outlook' => ['offline_access', 'User.Read', 'Mail.Read', 'Calendars.Read']] as $service => $scopes) {
            $url = (string) $this->api('POST', "microsoft/{$service}/connect")->assertOk()->json('url');
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

            $this->assertStringStartsWith('https://login.microsoftonline.com/organizations/oauth2/v2.0/authorize?', $url);
            $this->assertSame($scopes, explode(' ', $q['scope']), 'incremental scopes: only this service asks for its own');
            $this->assertStringNotContainsString('ReadWrite', $q['scope']);
            $this->assertStringNotContainsString('Send', $q['scope']);
            $this->assertSame('code', $q['response_type']);
            $this->assertSame('client-guid', $q['client_id']);
            $this->assertSame('http://localhost/api/v1/microsoft/callback', $q['redirect_uri']);
            $this->assertStringNotContainsString('csecret-value', $url);
        }
    }

    public function test_the_state_binds_tenant_user_and_service_and_expires(): void
    {
        $url = (string) $this->api('POST', 'microsoft/outlook/connect')->assertOk()->json('url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $state = json_decode(app('encrypter')->decryptString($q['state']), true);

        $this->assertSame(self::TENANT_A, $state['t']);
        $this->assertSame('user-'.self::TENANT_A, $state['u']);
        $this->assertSame('outlook', $state['s']);
        $this->assertEqualsWithDelta(time() + 600, $state['exp'], 5);

        // The state alone decides the service: the callback ignores any other parameter.
        $this->get('/api/v1/microsoft/callback?code=abc&service=sharepoint&state='.urlencode($q['state']))->assertRedirect('http://app.test/?microsoft=connected&service=outlook');
        $this->assertSame('outlook', DB::table('hpbrain_ms_connections')->value('service'));
        $this->assertSame(1, DB::table('hpbrain_ms_connections')->count());
    }

    public function test_callback_stores_the_sealed_token_with_identity_and_never_exposes_it(): void
    {
        $id = $this->link('sharepoint');

        $row = DB::table('hpbrain_ms_connections')->where('id', $id)->first();
        $this->assertSame(self::TENANT_A, $row->tenant_id);
        $this->assertSame('admin@contoso.example', $row->account_email);
        $this->assertSame('Ada Admin', $row->account_name);
        $this->assertStringNotContainsString('rt-SECRET', (string) $row->refresh_token_encrypted);
        $this->assertSame('rt-SECRET', app('encrypter')->decryptString($row->refresh_token_encrypted));

        $body = $this->api('GET', 'microsoft')->assertOk()->assertJsonPath('services.sharepoint.account_email', 'admin@contoso.example')->assertJsonPath('services.outlook', null)->getContent();
        foreach (['rt-SECRET', 'at-', 'refresh_token', 'delta_state', 'csecret-value'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }

        // The connection view has exactly the documented shape.
        $this->assertSame(['id', 'service', 'account_email', 'account_name', 'scope', 'status', 'status_message', 'last_sync_at', 'last_sync_status', 'last_sync_message', 'record_count', 'created_date'], array_keys($this->conn('sharepoint')));
        $this->assertNull($this->conn('sharepoint')['scope']);
    }

    public function test_the_account_identity_falls_back_to_the_user_principal_name(): void
    {
        $this->on('#/v1\.0/me(\?|$)#', fn () => Http::response(['displayName' => 'No Mail', 'mail' => null, 'userPrincipalName' => 'nomail@upn.example']));
        $this->link('outlook');
        $this->assertSame('nomail@upn.example', $this->conn('outlook')['account_email']);
    }

    public function test_callback_rejects_forged_expired_denied_and_failed_requests_without_leaking(): void
    {
        $expired = app('encrypter')->encryptString(json_encode(['t' => '4', 'u' => 'u', 's' => 'outlook', 'n' => 'x', 'exp' => time() - 5]));
        $noService = app('encrypter')->encryptString(json_encode(['t' => '4', 'u' => 'u', 'n' => 'x', 'exp' => time() + 50]));
        $badService = app('encrypter')->encryptString(json_encode(['t' => '4', 'u' => 'u', 's' => 'bogus', 'n' => 'x', 'exp' => time() + 50]));
        $valid = app('encrypter')->encryptString(json_encode(['t' => '4', 'u' => 'u', 's' => 'outlook', 'n' => 'x', 'exp' => time() + 50]));

        $this->get('/api/v1/microsoft/callback?code=abc&state=forged')->assertRedirect('http://app.test/?microsoft=error&reason=bad_state');
        $this->get('/api/v1/microsoft/callback?code=abc&state='.urlencode($expired))->assertRedirectContains('microsoft=error&service=outlook&reason=bad_state');
        $this->get('/api/v1/microsoft/callback?code=abc&state='.urlencode($noService))->assertRedirectContains('microsoft=error');
        $this->get('/api/v1/microsoft/callback?code=abc&state='.urlencode($badService))->assertRedirectContains('microsoft=error');
        $this->get('/api/v1/microsoft/callback?error=access_denied&error_description=secret&state='.urlencode($valid))->assertRedirect('http://app.test/?microsoft=denied&service=outlook');
        $this->get('/api/v1/microsoft/callback?error=access_denied')->assertRedirect('http://app.test/?microsoft=denied');
        $this->get('/api/v1/microsoft/callback')->assertRedirect('http://app.test/?microsoft=denied');

        // Microsoft refuses the code: an error redirect, no row, no detail leaked.
        $this->tokenError = 'invalid_grant';
        $res = $this->get('/api/v1/microsoft/callback?code=abc&state='.urlencode($valid));
        $res->assertRedirect('http://app.test/?microsoft=error&service=outlook&reason=authorization_failed');
        $this->assertStringNotContainsString('AADSTS', (string) $res->headers->get('Location'));
        $this->assertSame(0, DB::table('hpbrain_ms_connections')->count());
    }

    public function test_one_connection_per_service_and_reconnecting_keeps_the_scope_for_the_same_account_only(): void
    {
        $id = $this->link('sharepoint');
        $this->chooseDrive();
        $this->assertSame($id, $this->link('sharepoint'), 'same row, same dataset');
        $this->assertSame(self::DRIVE, $this->conn('sharepoint')['scope']['drive_id']);
        $this->assertSame(1, DB::table('hpbrain_ms_connections')->count());

        $this->link('sharepoint', self::TENANT_A, 'someone.else@contoso.example');
        $this->assertNull($this->conn('sharepoint')['scope'], 'a different account never inherits the old scope');
        $this->assertSame('someone.else@contoso.example', $this->conn('sharepoint')['account_email']);
    }

    // ---- tenant isolation --------------------------------------------------------

    public function test_another_tenant_cannot_see_modify_or_sync_a_connection(): void
    {
        $this->link('sharepoint');
        $this->link('outlook');
        $this->chooseDrive();

        $this->api('GET', 'microsoft', [], self::TENANT_B)->assertOk()->assertJsonPath('services.sharepoint', null)->assertJsonPath('services.outlook', null);
        $this->api('GET', 'microsoft/sharepoint/sites?search=pol', [], self::TENANT_B)->assertStatus(404)->assertJsonPath('error', 'not_connected');
        $this->api('GET', 'microsoft/sharepoint/sites/'.self::SITE.'/drives', [], self::TENANT_B)->assertStatus(404);
        $this->api('GET', 'microsoft/sharepoint/drives/'.self::DRIVE.'/folders', [], self::TENANT_B)->assertStatus(404);
        $this->api('GET', 'microsoft/outlook/folders', [], self::TENANT_B)->assertStatus(404);
        $this->api('POST', 'microsoft/sharepoint/sync', [], self::TENANT_B)->assertStatus(404);
        $this->api('POST', 'microsoft/outlook/sync', [], self::TENANT_B)->assertStatus(404);

        // Ids in the body cannot reach another tenant's connection (the connection is always the caller's own).
        $this->api('PUT', 'microsoft/sharepoint/scope', ['site_id' => self::SITE, 'site_name' => 's', 'drive_id' => self::DRIVE, 'drive_name' => 'd', 'id' => DB::table('hpbrain_ms_connections')->value('id'), 'tenant_id' => self::TENANT_A], self::TENANT_B)->assertStatus(404);
        $this->api('PUT', 'microsoft/outlook/scope', ['folder_ids' => ['INBOX'], 'include_calendar' => false, 'days_back' => 30, 'tenant_id' => self::TENANT_A], self::TENANT_B)->assertStatus(404);

        $this->api('DELETE', 'microsoft/sharepoint', [], self::TENANT_B)->assertOk();
        $this->assertSame(2, DB::table('hpbrain_ms_connections')->where('tenant_id', self::TENANT_A)->count(), "tenant B's disconnect touched nothing of A's");
        $this->assertSame(self::DRIVE, $this->conn('sharepoint')['scope']['drive_id']);

        // Each tenant links its own, side by side.
        $this->link('sharepoint', self::TENANT_B, 'b@other.example');
        $this->assertSame('b@other.example', $this->conn('sharepoint', self::TENANT_B)['account_email']);
        $this->assertSame('admin@contoso.example', $this->conn('sharepoint')['account_email']);
    }

    // ---- SharePoint browsing and scope --------------------------------------------

    public function test_site_search_is_validated_and_returns_sites(): void
    {
        $this->link('sharepoint');

        $this->api('GET', 'microsoft/sharepoint/sites')->assertStatus(422);
        $this->api('GET', 'microsoft/sharepoint/sites?search=')->assertStatus(422);
        $this->api('GET', 'microsoft/sharepoint/sites?search=a')->assertStatus(422);
        $this->api('GET', 'microsoft/sharepoint/sites?search='.str_repeat('a', 101))->assertStatus(422);
        $this->assertSame([], $this->urlsMatching('/sites?'), 'nothing reached Microsoft for an invalid search');

        $this->api('GET', 'microsoft/sharepoint/sites?search=pol')->assertOk()->assertJsonPath('sites.0.id', self::SITE)->assertJsonPath('sites.0.name', 'Policies');
        $sent = $this->urlsMatching('/sites?');
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('search=pol', $sent[0]);
    }

    public function test_drives_and_folders_are_listed_and_only_folders_are_offered(): void
    {
        $this->link('sharepoint');

        $this->api('GET', 'microsoft/sharepoint/sites/'.self::SITE.'/drives')->assertOk()->assertJsonPath('drives.0.id', self::DRIVE)->assertJsonPath('drives.0.name', 'Documents');
        $r = $this->api('GET', 'microsoft/sharepoint/drives/'.self::DRIVE.'/folders')->assertOk()->assertJsonPath('parent', 'root');
        $this->assertSame(['Docs', 'Other'], array_column($r->json('folders'), 'name'), 'the file in the listing is not offered as a folder');

        // Bad ids never reach Microsoft.
        $before = count($this->recordedPaths());
        $this->api('GET', 'microsoft/sharepoint/sites/'.rawurlencode("x';drop").'/drives')->assertStatus(422)->assertJsonPath('error', 'bad_id');
        $this->api('GET', 'microsoft/sharepoint/drives/'.rawurlencode('a b').'/folders')->assertStatus(422)->assertJsonPath('error', 'bad_id');
        $this->api('GET', 'microsoft/sharepoint/drives/'.self::DRIVE.'/folders?parent='.rawurlencode('../x'))->assertStatus(422);
        $this->api('GET', 'microsoft/sharepoint/drives/'.self::DRIVE.'/folders?parent=F-DOCS')->assertOk()->assertJsonPath('parent', 'F-DOCS')->assertJsonPath('folders.0.id', 'F-SUB');
        $this->assertCount($before, array_slice($this->recordedPaths(), 0, $before));
    }

    public function test_sharepoint_scope_is_validated_verified_with_graph_and_resets_the_cursor(): void
    {
        $this->link('sharepoint');
        $ok = ['site_id' => self::SITE, 'site_name' => 'Policies', 'drive_id' => self::DRIVE, 'drive_name' => 'Documents'];

        foreach ([['site_id' => 'a b'], ['site_id' => "x'; drop"], ['drive_id' => 'a/b'], ['drive_id' => str_repeat('a', 257)], ['folder_id' => '../x'], ['folder_id' => 'a%2Fb'], ['site_name' => ''], ['drive_id' => '']] as $bad) {
            $this->api('PUT', 'microsoft/sharepoint/scope', $bad + $ok)->assertStatus(422);
        }

        $this->assertNull($this->conn('sharepoint')['scope']);

        // A folder is verified with Graph; its path comes from Graph, not from the request.
        $r = $this->api('PUT', 'microsoft/sharepoint/scope', $ok + ['folder_id' => 'F-DOCS', 'folder_name' => 'ignored', 'folder_path' => '/FORGED'])->assertOk();
        $this->assertSame('/Docs', $r->json('connection.scope.folder_path'));
        $this->assertSame('Docs', $r->json('connection.scope.folder_name'));
        $this->assertSame('Documents', $r->json('connection.scope.drive_name'));

        // A file is not a folder.
        $this->api('PUT', 'microsoft/sharepoint/scope', $ok + ['folder_id' => 'FILE-X'])->assertStatus(422)->assertJsonPath('error', 'not_a_folder');
        $this->assertSame('/Docs', $this->conn('sharepoint')['scope']['folder_path']);

        // Choosing again clears the saved cursor and last result.
        DB::table('hpbrain_ms_connections')->update(['delta_state_encrypted' => app('encrypter')->encryptString('{}'), 'last_sync_status' => 'success']);
        $this->api('PUT', 'microsoft/sharepoint/scope', $ok)->assertOk()->assertJsonPath('connection.last_sync_status', null)->assertJsonPath('connection.scope.folder_id', null);
        $this->assertNull(DB::table('hpbrain_ms_connections')->value('delta_state_encrypted'));
    }

    public function test_outlook_folders_are_listed_and_the_scope_is_validated(): void
    {
        $this->link('outlook');

        $this->api('GET', 'microsoft/outlook/folders')->assertOk()->assertJsonPath('folders.0', ['id' => 'INBOX', 'name' => 'Inbox', 'total' => 12]);

        $scope = ['folder_ids' => ['INBOX'], 'include_calendar' => true, 'days_back' => 90];
        $tooMany = array_map(fn ($i) => 'FOLD-'.$i, range(1, 11));

        foreach ([['folder_ids' => []], ['folder_ids' => $tooMany], ['folder_ids' => ['a b']], ['folder_ids' => ['INBOX', 'INBOX']], ['folder_ids' => 'INBOX'], ['folder_ids' => [str_repeat('a', 257)]],
            ['days_back' => 45], ['days_back' => 0], ['days_back' => 'abc'], ['include_calendar' => 'maybe']] as $bad) {
            $this->api('PUT', 'microsoft/outlook/scope', $bad + $scope)->assertStatus(422);
        }

        $without = $scope;
        unset($without['include_calendar']);
        $this->api('PUT', 'microsoft/outlook/scope', $without)->assertStatus(422);
        $this->assertNull($this->conn('outlook')['scope']);

        foreach ([30, 90, 180, 365] as $days) {
            $this->api('PUT', 'microsoft/outlook/scope', ['days_back' => $days] + $scope)->assertOk()->assertJsonPath('connection.scope.days_back', $days);
        }

        $ten = array_map(fn ($i) => 'FOLD-'.$i, range(1, 10));
        $this->api('PUT', 'microsoft/outlook/scope', ['folder_ids' => $ten] + $scope)->assertOk();
        $r = $this->api('PUT', 'microsoft/outlook/scope', $scope)->assertOk();
        $this->assertSame(['INBOX'], $r->json('connection.scope.folder_ids'));
        $this->assertSame(['INBOX' => 'Inbox'], $r->json('connection.scope.folder_names'));
        $this->assertTrue($r->json('connection.scope.include_calendar'));
    }

    // ---- SharePoint sync ----------------------------------------------------------

    public function test_sharepoint_sync_needs_a_scope_then_imports_files_with_text_only_for_text_like_files(): void
    {
        $id = $this->link('sharepoint');
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(422)->assertJsonPath('error', 'no_scope');
        $this->chooseDrive();

        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202)->assertJsonPath('connection.service', 'sharepoint');

        $dataset = 'sharepoint_'.substr(str_replace('-', '', $id), 0, 8).'_files';
        $rows = DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->where('dataset', $dataset)->count();
        $this->assertSame(6, $rows, 'six files; folders are not rows');

        $p = $this->payloads('sharepoint');
        $this->assertSame('Leave policy: 12 days.', $p['item:f1']['text']);
        $this->assertSame('', $p['item:f2']['text'], 'Word files are listed by name and details only');
        $this->assertSame('', $p['item:f5']['text'], 'over 2 MB is never downloaded');
        $this->assertSame(4000, mb_strlen($p['item:f6']['text']), 'text is cut at text_excerpt_chars');
        $this->assertSame("Title\nFee & policy", trim(preg_replace('/\s*\n\s*/', "\n", $p['item:f4']['text'])), 'html: tags, style and script removed, entities decoded');
        $this->assertStringNotContainsString('alert', $p['item:f4']['text']);
        $this->assertSame($id, $p['item:f1']['_src_connection']);
        $this->assertSame('admin@contoso.example', $p['item:f1']['_src_account']);
        $this->assertSame('report.docx', $p['item:f2']['name']);
        $this->assertSame('/Docs', $p['item:f1']['folder_path']);
        $this->assertSame('', $p['item:f2']['folder_path'], 'Graph omitted the path: honestly empty');
        $this->assertSame(5000, $p['item:f2']['size']);
        $this->assertSame(['item_id', 'name', 'mime_type', 'modified_time', 'folder_path', 'web_link', 'text', 'size', '_src_connection', '_src_key', '_src_account'], array_keys($p['item:f1']));
        $this->assertSame(0, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_B)->count());
        $this->assertSame([], array_filter($this->urlsMatching('/items/'), fn ($u) => str_contains($u, '/f5/') || str_contains($u, '/f2/')), 'no download for big or office files');

        $c = $this->conn('sharepoint');
        $this->assertSame('success', $c['last_sync_status']);
        $this->assertNull($c['last_sync_message']);
        $this->assertSame(6, $c['record_count']);
        $this->assertSame('connected', $c['status']);
        $this->assertNotNull($c['last_sync_at']);
        $this->assertSame(1, DB::table('hpbrain_data_sources')->where('tenant_id', self::TENANT_A)->where('source_key', 'sharepoint:'.$id)->count());
    }

    public function test_sharepoint_resync_uses_the_saved_delta_link_and_never_duplicates(): void
    {
        $this->link('sharepoint');
        $this->chooseDrive();
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);

        $raw = (string) DB::table('hpbrain_ms_connections')->value('delta_state_encrypted');
        $this->assertStringNotContainsString('graph.microsoft.com', $raw, 'the cursor is sealed at rest');
        $this->assertStringContainsString('token=D1', $this->state('sharepoint')['delta_link']);

        // Nothing changed: the second run asks for the delta link, not the root, and writes nothing new.
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);
        $this->assertNotEmpty($this->urlsMatching('root/delta?token=D1'));
        $this->assertCount(1, array_filter($this->recordedPaths(), fn ($u) => str_contains($u, 'root/delta') && ! str_contains($u, 'token=') && ! str_contains($u, 'skiptoken=')), 'the root is read once');
        $this->assertSame(6, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->count());
        $this->assertStringContainsString('token=D1x', $this->state('sharepoint')['delta_link']);
        $this->assertSame('success', $this->conn('sharepoint')['last_sync_status']);

        // A changed file is updated in place (same natural key); a new file is added; no duplicates.
        $this->contents['f1'] = 'Leave policy: 15 days.';
        $this->spChanges = [
            $this->file('f1', 'notes.txt', 'F-DOCS', 22, 'text/plain', '2026-12-09T10:00:00Z', '/drives/b!DRIVE1/root:/Docs'),
            $this->file('f7', 'new.txt', 'ROOT', 4, 'text/plain', '2026-12-09T11:00:00Z'),
        ];
        $this->contents['f7'] = 'new!';
        $this->on('#root/delta\?token=D1x#', fn () => Http::response(['value' => $this->spChanges, '@odata.deltaLink' => self::GRAPH.'/drives/b!DRIVE1/root/delta?token=D1xy']));
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);

        $this->assertSame(7, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->count());
        $this->assertSame('Leave policy: 15 days.', $this->payloads('sharepoint')['item:f1']['text']);
        $this->assertSame(7, $this->conn('sharepoint')['record_count']);
    }

    public function test_sharepoint_folder_scope_filters_by_folder_membership_and_path_prefix(): void
    {
        $this->link('sharepoint');
        $this->chooseDrive('F-DOCS');
        // A file whose parent id is unknown but whose path Graph did send, inside and outside the folder.
        $this->spPages[1][] = $this->file('f8', 'deep.txt', 'UNKNOWN-1', 5, 'text/plain', '2026-12-07T10:00:00Z', '/drives/b!DRIVE1/root:/Docs/Sub/Deeper');
        $this->spPages[1][] = $this->file('f9', 'sibling.txt', 'UNKNOWN-2', 5, 'text/plain', '2026-12-07T11:00:00Z', '/drives/b!DRIVE1/root:/Docs2');
        $this->spPages[1][] = $this->file('f10', 'near.txt', 'UNKNOWN-3', 5, 'text/plain', '2026-12-07T12:00:00Z', '/drives/b!DRIVE1/root:/Docs%20Copy');

        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);

        $keys = array_keys($this->payloads('sharepoint'));
        sort($keys);
        $this->assertSame(['item:f1', 'item:f2', 'item:f4', 'item:f5', 'item:f6', 'item:f8'], $keys, 'f2 is in /Docs/Sub by folder ids; f3 (Other), f9 (Docs2) and f10 are outside');
        $this->assertNotContains('item:f3', $keys);
        $this->assertSame([], $this->urlsMatching('/items/f3/'), 'files outside the folder are never downloaded');

        $s = $this->state('sharepoint');
        $this->assertSame('F-DOCS', $s['folder_id']);
        $this->assertEqualsCanonicalizing(['F-DOCS', 'F-SUB'], $s['folders']);

        // Incremental: a file appears in a NEW sub-folder of the chosen folder (known only by ids), and one in an outside folder.
        $this->spChanges = [
            ['id' => 'F-NEW', 'name' => 'New', 'folder' => [], 'parentReference' => ['id' => 'F-SUB']],
            $this->file('g1', 'inside.txt', 'F-NEW', 3, 'text/plain', '2026-12-12T10:00:00Z'),
            $this->file('g2', 'outside.txt', 'F-OTHER', 3, 'text/plain', '2026-12-12T11:00:00Z'),
        ];
        $this->contents['g1'] = 'in';
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);

        $keys = array_keys($this->payloads('sharepoint'));
        $this->assertContains('item:g1', $keys);
        $this->assertNotContains('item:g2', $keys);
        $this->assertContains('F-NEW', $this->state('sharepoint')['folders']);
    }

    public function test_removed_items_are_counted_honestly_not_propagated(): void
    {
        $this->link('sharepoint');
        $this->chooseDrive();
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);

        // f1 (stored) and zz (never imported) are reported deleted.
        $this->spChanges = [['id' => 'f1', 'deleted' => ['state' => 'deleted']], ['id' => 'zz', 'deleted' => []]];
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);

        $c = $this->conn('sharepoint');
        $this->assertSame('success', $c['last_sync_status']);
        $this->assertSame('1 removed upstream (kept in Brain; removals are not propagated).', $c['last_sync_message']);
        $this->assertSame(6, $c['record_count'], 'nothing was deleted from the Brain');
        $this->assertArrayHasKey('item:f1', $this->payloads('sharepoint'));
    }

    public function test_the_file_limit_is_reported_and_no_cursor_is_saved_when_cut_short(): void
    {
        config(['brain.microsoft.max_files' => 2]);
        $this->link('sharepoint');
        $this->chooseDrive();
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);

        $c = $this->conn('sharepoint');
        $this->assertSame('success', $c['last_sync_status']);
        $this->assertStringContainsString('Only the first 2 files were read (limit reached)', $c['last_sync_message']);
        $this->assertSame(2, $c['record_count']);
        $this->assertNull(DB::table('hpbrain_ms_connections')->value('delta_state_encrypted'), 'a partial read must not be treated as complete next time');
        $this->assertEqualsCanonicalizing(['item:f1', 'item:f2'], array_keys($this->payloads('sharepoint')), 'the oldest-modified files are kept');
    }

    public function test_a_delta_link_on_a_foreign_host_or_scheme_is_rejected_and_never_requested(): void
    {
        foreach (['https://evil.example/v1.0/drives/x/root/delta?token=1', 'http://graph.microsoft.com/v1.0/x', 'https://graph.microsoft.com.evil.example/v1.0/x', 'https://user:pw@graph.microsoft.com/v1.0/x', 'https://graph.microsoft.com:8443/v1.0/x', 'https://graph.microsoft.com@evil.example/x', '//evil.example/x', 'ftp://graph.microsoft.com/x'] as $evil) {
            foreach (['@odata.nextLink', '@odata.deltaLink'] as $field) {
                $this->on('#root/delta#', fn () => Http::response(['value' => [], $field => $evil]));
                $this->link('sharepoint');
                $this->chooseDrive();
                $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);

                $c = $this->conn('sharepoint');
                $this->assertSame('failed', $c['last_sync_status'], $evil.' '.$field);
                $this->assertSame('error', $c['status']);
                $this->assertStringNotContainsString('evil', (string) $c['last_sync_message']);
                $this->assertNull(DB::table('hpbrain_ms_connections')->value('delta_state_encrypted'));
                $this->assertSame([], array_filter($this->recordedPaths(), fn ($u) => str_contains($u, 'evil.example') || str_starts_with($u, 'http://')), 'the link was never followed');
                array_shift($this->handlers);
                DB::table('hpbrain_ms_connections')->delete();
            }
        }
    }

    public function test_an_expired_delta_token_410_triggers_a_full_resync_and_says_so(): void
    {
        $this->link('sharepoint');
        $this->chooseDrive();
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);
        $this->assertStringContainsString('token=D1', $this->state('sharepoint')['delta_link']);

        $this->spGone = true;
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);

        $c = $this->conn('sharepoint');
        $this->assertSame('success', $c['last_sync_status']);
        $this->assertStringContainsString('full resync', (string) $c['last_sync_message']);
        $this->assertSame(6, $c['record_count'], 'the full read upserts: still six records');
        $this->assertCount(2, array_filter($this->recordedPaths(), fn ($u) => str_contains($u, 'root/delta') && ! str_contains($u, 'token=') && ! str_contains($u, 'skiptoken=')), 'root read twice');
        $this->assertStringContainsString('token=D2', $this->state('sharepoint')['delta_link'], 'a fresh cursor replaced the dead one');
    }

    public function test_file_downloads_follow_only_microsoft_hosts_and_never_send_the_token_there(): void
    {
        $this->link('sharepoint');
        $this->chooseDrive();
        $this->spPages = [[
            $this->file('r1', 'ok.txt', 'ROOT', 10, 'text/plain', '2026-12-01T10:00:00Z'),
            $this->file('r2', 'bad.txt', 'ROOT', 10, 'text/plain', '2026-12-02T10:00:00Z'),
            $this->file('r3', 'http.txt', 'ROOT', 10, 'text/plain', '2026-12-03T10:00:00Z'),
            $this->file('r4', 'lookalike.txt', 'ROOT', 10, 'text/plain', '2026-12-04T10:00:00Z'),
        ]];
        $this->redirects = [
            'r1' => 'https://contoso.sharepoint.com/download?id=1', 'r2' => 'https://evil.example/steal',
            'r3' => 'http://contoso.sharepoint.com/download', 'r4' => 'https://sharepoint.com.evil.example/x',
        ];
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);

        $p = $this->payloads('sharepoint');
        $this->assertSame('downloaded via redirect', $p['item:r1']['text']);
        foreach (['r2', 'r3', 'r4'] as $id) {
            $this->assertSame('', $p['item:'.$id]['text'], $id);
        }

        $this->assertSame([], array_filter($this->recordedPaths(), fn ($u) => str_contains($u, 'evil.example') || str_starts_with($u, 'http://')));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://contoso.sharepoint.com/download') && ! $r->hasHeader('Authorization'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/items/r1/content') && $r->hasHeader('Authorization'));
    }

    // ---- Outlook sync ---------------------------------------------------------------

    public function test_outlook_sync_imports_mail_skips_private_confidential_and_drafts_and_counts_them(): void
    {
        $id = $this->link('outlook');
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(422)->assertJsonPath('error', 'no_scope');
        $this->chooseMail();
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        $p = $this->payloads('outlook');
        $this->assertEqualsCanonicalizing(['msg:m1', 'msg:m5'], array_keys($p));
        $this->assertSame('Budget', $p['msg:m1']['subject']);
        $this->assertSame('Bob <bob@x.example>', $p['msg:m1']['sender']);
        $this->assertSame('email', $p['msg:m1']['kind']);
        $this->assertSame('Inbox', $p['msg:m1']['folder']);
        $this->assertSame('Budget approved for Q1.', $p['msg:m1']['text']);
        $this->assertSame('2026-12-10T09:00:00Z', $p['msg:m1']['occurred_at']);
        $this->assertSame('(no subject)', $p['msg:m5']['subject']);
        $this->assertSame('Only a preview', $p['msg:m5']['text'], 'bodyPreview is the fallback when the body is empty');
        $this->assertSame(['item_id', 'kind', 'subject', 'sender', 'occurred_at', 'folder', 'web_link', 'text', '_src_connection', '_src_key', '_src_account'], array_keys($p['msg:m1']));
        $this->assertSame($id, $p['msg:m1']['_src_connection']);
        $this->assertStringNotContainsString('secret.recipient', json_encode(DB::table('hpbrain_operational_records')->get()), 'no recipient list is stored');

        $c = $this->conn('outlook');
        $this->assertSame('success', $c['last_sync_status']);
        $this->assertSame('Skipped: 2 private/confidential messages, 1 draft.', $c['last_sync_message']);
        $this->assertSame(2, $c['record_count']);

        $mailReq = $this->urlsMatching('/messages/delta')[0];
        parse_str((string) parse_url($mailReq, PHP_URL_QUERY), $q);
        $this->assertSame('id,subject,from,receivedDateTime,webLink,bodyPreview,body,sensitivity,isDraft,parentFolderId', $q['$select']);
        $this->assertMatchesRegularExpression('/^receivedDateTime ge \d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $q['$filter']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/messages/delta') && str_contains((string) $r->header('Prefer')[0], 'outlook.body-content-type="text"'));
        $this->assertSame([], $this->urlsMatching('calendarView'), 'calendar excluded unless chosen');
    }

    public function test_outlook_incremental_sync_uses_per_folder_delta_links_counts_removals_and_never_duplicates(): void
    {
        $this->link('outlook');
        $this->chooseMail(false, 90, ['INBOX', 'SENT']);
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        $s = $this->state('outlook');
        $this->assertSame(['INBOX', 'SENT'], $s['folder_ids']);
        $this->assertSame(['INBOX', 'SENT'], array_keys($s['links']));
        $this->assertSame(2, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->count(), 'the same two messages from both folders are one record each');

        $this->mailChanges = [
            ['id' => 'm1', '@removed' => ['reason' => 'deleted']],
            ['id' => 'nope', '@removed' => ['reason' => 'deleted']],
            ['id' => 'm6', 'subject' => 'New one', 'from' => ['emailAddress' => ['address' => 'a@x.example']], 'receivedDateTime' => '2026-12-12T08:00:00Z', 'body' => ['content' => 'hello'], 'sensitivity' => 'normal', 'isDraft' => false],
        ];
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        $second = array_filter($this->urlsMatching('/messages/delta'), fn ($u) => str_contains($u, 'deltatoken=MD'));
        $this->assertCount(2, $second, 'both folders resumed from their own links');
        $this->assertSame([], array_filter($second, fn ($u) => str_contains($u, 'filter')), 'no $filter on an incremental round');
        $this->assertSame(3, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->count(), 'm1 kept, m5 kept, m6 added');
        $this->assertSame('1 removed upstream (kept in Brain; removals are not propagated).', $this->conn('outlook')['last_sync_message']);
        $this->assertArrayHasKey('msg:m1', $this->payloads('outlook'));
    }

    public function test_outlook_calendar_is_included_only_when_chosen_and_private_and_cancelled_events_are_skipped(): void
    {
        $this->link('outlook');
        $this->chooseMail(true, 90);
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        $p = $this->payloads('outlook');
        $this->assertEqualsCanonicalizing(['evt:e1', 'msg:m1', 'msg:m5'], array_keys($p));
        $this->assertSame('event', $p['evt:e1']['kind']);
        $this->assertSame('Board meeting', $p['evt:e1']['subject']);
        $this->assertSame('Eve <eve@x.example>', $p['evt:e1']['sender']);
        $this->assertSame('Calendar', $p['evt:e1']['folder']);
        $this->assertSame('2026-12-20T09:00:00Z', $p['evt:e1']['occurred_at']);
        $this->assertSame("Location: Room 4\nEnds: 2026-12-20T10:00:00Z\nAgenda", $p['evt:e1']['text']);
        $this->assertStringContainsString('Skipped: 2 private/confidential messages, 1 draft, 1 private event, 1 cancelled event.', (string) $this->conn('outlook')['last_sync_message']);

        $cal = $this->urlsMatching('calendarView/delta')[0];
        parse_str((string) parse_url($cal, PHP_URL_QUERY), $q);
        $start = strtotime($q['startDateTime']);
        $end = strtotime($q['endDateTime']);
        $this->assertEqualsWithDelta(time() - 90 * 86400, $start, 120, 'window starts days_back ago');
        $this->assertEqualsWithDelta(time() + 30 * 86400, $end, 120, 'and ends 30 days ahead');
        $this->assertSame('subject,start,end,organizer,location,bodyPreview,webLink,sensitivity,isCancelled', $q['$select']);
        $this->assertSame('CD', explode('=', (string) $this->state('outlook')['calendar']['link'], 2)[1] ?? '', 'the calendar has its own delta link');

        // Incremental: calendar resumes from its link; an event deleted upstream is counted, not removed.
        $this->eventChanges = [['id' => 'e1', '@removed' => ['reason' => 'deleted']]];
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);
        $this->assertCount(1, array_filter($this->urlsMatching('calendarView/delta'), fn ($u) => str_contains($u, 'deltatoken=CD')));
        $this->assertArrayHasKey('evt:e1', $this->payloads('outlook'));
        $this->assertStringContainsString('1 removed upstream', (string) $this->conn('outlook')['last_sync_message']);
    }

    public function test_changing_days_back_or_the_folder_set_discards_the_delta_state(): void
    {
        $this->link('outlook');
        $this->chooseMail(false, 90);
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);
        $this->assertNotNull($this->state('outlook'));

        // Changing the scope clears the saved cursor at once ...
        $this->chooseMail(false, 30);
        $this->assertNull(DB::table('hpbrain_ms_connections')->value('delta_state_encrypted'));

        // ... and, belt and braces, a cursor that does not match the scope is never used.
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);
        DB::table('hpbrain_ms_connections')->update(['scope_json' => json_encode(['folder_ids' => ['INBOX', 'SENT'], 'folder_names' => ['INBOX' => 'Inbox', 'SENT' => 'Sent Items'], 'include_calendar' => false, 'days_back' => 30])]);
        $before = count($this->urlsMatching('/messages/delta'));
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        $new = array_slice($this->urlsMatching('/messages/delta'), $before);
        $this->assertCount(2, $new);

        foreach ($new as $u) {
            $this->assertStringContainsString('filter', $u, 'a full read (with the window filter), not a delta resume');
            $this->assertStringNotContainsString('deltatoken', $u);
        }

        $this->assertSame(['INBOX', 'SENT'], $this->state('outlook')['folder_ids']);
    }

    public function test_a_410_on_a_mail_folder_delta_restarts_that_folder_in_full_and_says_so(): void
    {
        $this->link('outlook');
        $this->chooseMail();
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        $this->mailGone = true;
        $this->on('#/messages/delta\?.*filter#', fn () => Http::response(['value' => $this->mail, '@odata.deltaLink' => self::GRAPH.'/me/mailFolders/INBOX/messages/delta?$deltatoken=MDfresh']));
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        $c = $this->conn('outlook');
        $this->assertSame('success', $c['last_sync_status']);
        $this->assertStringContainsString('full resync', (string) $c['last_sync_message']);
        $this->assertSame(2, $c['record_count']);
        $this->assertStringContainsString('MDfresh', $this->state('outlook')['links']['INBOX']);
    }

    public function test_a_selected_mail_folder_that_no_longer_exists_is_skipped_and_reported(): void
    {
        $this->link('outlook');
        $this->chooseMail(false, 90, ['INBOX', 'SENT']);
        $this->on('#/mailFolders/SENT/messages/delta#', fn () => Http::response([], 404));
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        $c = $this->conn('outlook');
        $this->assertSame('success', $c['last_sync_status']);
        $this->assertStringContainsString('1 selected folder no longer exists', (string) $c['last_sync_message']);
        $this->assertSame(2, $c['record_count']);
    }

    public function test_the_message_limit_is_reported_and_no_cursor_is_saved(): void
    {
        config(['brain.microsoft.max_messages' => 1]);
        $this->link('outlook');
        $this->chooseMail();
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        $c = $this->conn('outlook');
        $this->assertSame(1, $c['record_count']);
        $this->assertStringContainsString('limit was reached', (string) $c['last_sync_message']);
        $this->assertNull(DB::table('hpbrain_ms_connections')->value('delta_state_encrypted'));
    }

    public function test_a_sharepoint_cursor_that_belongs_to_another_scope_is_never_used(): void
    {
        $this->link('sharepoint');
        $this->chooseDrive();
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);
        $this->assertNotNull($this->state('sharepoint'));

        // Hand-edit the scope behind the API's back: the saved cursor (whole drive) must not be applied to a folder scope.
        $scope = json_decode((string) DB::table('hpbrain_ms_connections')->value('scope_json'), true);
        $scope['folder_id'] = 'F-DOCS';
        $scope['folder_path'] = '/Docs';
        DB::table('hpbrain_ms_connections')->update(['scope_json' => json_encode($scope)]);
        $before = count($this->urlsMatching('root/delta'));
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);

        $new = array_slice($this->urlsMatching('root/delta'), $before);
        $this->assertStringNotContainsString('token=D1', $new[0], 'started from the root, not from the old cursor');
        $this->assertSame('F-DOCS', $this->state('sharepoint')['folder_id']);
    }

    public function test_the_calendar_is_read_in_full_again_once_its_window_is_nearly_over(): void
    {
        $this->link('outlook');
        $this->chooseMail(true, 90);
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        // Window still wide: resume from the calendar's own link.
        $before = count($this->urlsMatching('calendarView/delta'));
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);
        $this->assertStringContainsString('deltatoken=CD', $this->urlsMatching('calendarView/delta')[$before]);

        // Window ends within 7 days: a fresh window (and full read) replaces it.
        $s = $this->state('outlook');
        $s['calendar']['window_end'] = time() + 2 * 86400;
        DB::table('hpbrain_ms_connections')->update(['delta_state_encrypted' => app('encrypter')->encryptString(json_encode($s))]);
        $before = count($this->urlsMatching('calendarView/delta'));
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        $u = $this->urlsMatching('calendarView/delta')[$before];
        $this->assertStringContainsString('startDateTime', $u);
        $this->assertStringNotContainsString('deltatoken', $u);
        $this->assertGreaterThan(time() + 20 * 86400, $this->state('outlook')['calendar']['window_end']);
        $this->assertSame(3, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->count(), 'upserted, not duplicated');
    }

    public function test_an_unreadable_saved_cursor_means_a_full_read_not_a_failure(): void
    {
        $this->link('outlook');
        $this->chooseMail();
        DB::table('hpbrain_ms_connections')->update(['delta_state_encrypted' => 'garbage-not-sealed']);
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        $this->assertSame('success', $this->conn('outlook')['last_sync_status']);
        $this->assertSame(2, $this->conn('outlook')['record_count']);
        $this->assertNotNull($this->state('outlook'), 'and a good cursor is saved afterwards');
    }

    // ---- auth failures and throttling -----------------------------------------------

    public function test_a_401_from_graph_refreshes_the_token_once_and_retries(): void
    {
        $this->link('outlook');
        $this->rotate = true;
        $calls = 0;
        $this->on('#/v1\.0/me/mailFolders\?#', function () use (&$calls) {
            return ++$calls === 1
                ? Http::response(['error' => ['code' => 'InvalidAuthenticationToken']], 401)
                : Http::response(['value' => [['id' => 'INBOX', 'displayName' => 'Inbox', 'totalItemCount' => 1]]]);
        });

        $this->tokenCalls = 0;
        $this->api('GET', 'microsoft/outlook/folders')->assertOk()->assertJsonPath('folders.0.id', 'INBOX');

        $this->assertSame(2, $calls);
        $this->assertSame(2, $this->tokenCalls, 'one token to start, one refresh after the 401');
        $this->assertSame('connected', $this->conn('outlook')['status']);
        $this->assertSame('rt-ROTATED', app('encrypter')->decryptString((string) DB::table('hpbrain_ms_connections')->value('refresh_token_encrypted')), 'a rotated refresh token is stored (sealed)');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'mailFolders?') && $r->header('Authorization')[0] === 'Bearer at-2');
    }

    public function test_a_repeated_401_marks_the_connection_for_reconnect(): void
    {
        $this->link('outlook');
        $this->on('#/v1\.0/me/mailFolders\?#', fn () => Http::response(['error' => ['code' => 'InvalidAuthenticationToken', 'message' => 'SECRET-TENANT']], 401));

        $res = $this->api('GET', 'microsoft/outlook/folders')->assertStatus(401)->assertJsonPath('error', 'reauthorize');
        $this->assertStringNotContainsString('SECRET-TENANT', $res->getContent());
        $this->assertSame('reauthorize', $this->conn('outlook')['status']);
    }

    public function test_invalid_grant_at_the_token_endpoint_marks_reauthorize_and_fails_the_sync_safely(): void
    {
        $this->link('sharepoint');
        $this->chooseDrive();
        $this->tokenError = 'invalid_grant';

        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);

        $c = $this->conn('sharepoint');
        $this->assertSame('reauthorize', $c['status']);
        $this->assertSame('failed', $c['last_sync_status']);
        $this->assertStringContainsString('Reconnect', (string) $c['last_sync_message']);
        $this->assertStringNotContainsString('AADSTS', json_encode($c));
        $this->assertSame(0, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->count());

        // Browsing reports the same, with a safe body.
        $res = $this->api('GET', 'microsoft/sharepoint/sites?search=pol')->assertStatus(401)->assertJsonPath('error', 'reauthorize');
        $this->assertStringNotContainsString('AADSTS', $res->getContent());
    }

    public function test_rejected_app_credentials_are_reported_without_pretending_the_user_must_sign_in_again(): void
    {
        $this->link('sharepoint');
        $this->chooseDrive();
        $this->tokenError = 'invalid_client';

        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);

        $c = $this->conn('sharepoint');
        $this->assertSame('error', $c['status']);
        $this->assertStringContainsString('app credentials', (string) $c['status_message']);
    }

    public function test_429_honours_retry_after_with_a_bounded_injectable_sleeper(): void
    {
        $this->link('outlook');
        $calls = 0;
        $this->on('#/v1\.0/me/mailFolders\?#', function () use (&$calls) {
            return ++$calls <= 2
                ? Http::response('', 429, ['Retry-After' => '7'])
                : Http::response(['value' => [['id' => 'INBOX', 'displayName' => 'Inbox', 'totalItemCount' => 1]]]);
        });

        $this->api('GET', 'microsoft/outlook/folders')->assertOk();
        $this->assertSame([7, 7], $this->sleeps);
        $this->assertSame(3, $calls);
    }

    public function test_throttling_gives_up_after_three_retries_and_503_is_retried_too(): void
    {
        $this->link('outlook');
        $calls = 0;
        $this->on('#/v1\.0/me/mailFolders\?#', function () use (&$calls) {
            $calls++;

            return Http::response('', 503, ['Retry-After' => '2']);
        });

        $this->api('GET', 'microsoft/outlook/folders')->assertStatus(502)->assertJsonPath('error', 'microsoft_unavailable');
        $this->assertSame(4, $calls, 'one try plus three retries');
        $this->assertSame([2, 2, 2], $this->sleeps);

        $this->sleeps = [];
        $this->on('#/v1\.0/me/mailFolders\?#', fn () => Http::response('', 429));
        $this->api('GET', 'microsoft/outlook/folders')->assertStatus(429)->assertJsonPath('error', 'rate_limited');
        $this->assertSame([2, 4, 6], $this->sleeps, 'without Retry-After: a small, growing back-off');
    }

    public function test_the_total_wait_is_capped(): void
    {
        $this->link('outlook');
        $this->on('#/v1\.0/me/mailFolders\?#', fn () => Http::response('', 429, ['Retry-After' => '3600']));

        $this->api('GET', 'microsoft/outlook/folders')->assertStatus(429);
        $this->assertSame([30, 30], $this->sleeps, 'each wait <= 30s, total <= 60s: the third wait would exceed it, so it gives up');
    }

    public function test_a_sync_hit_by_throttling_is_marked_retryable_and_fails_safely(): void
    {
        $this->link('outlook');
        $this->chooseMail();
        $this->on('#/messages/delta#', fn () => Http::response('', 429, ['Retry-After' => '1']));

        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        $c = $this->conn('outlook');
        $this->assertSame('failed', $c['last_sync_status']);
        $this->assertStringContainsString('rate-limiting', (string) $c['last_sync_message']);
        $this->assertSame('connected', $c['status'], 'a transient problem does not flag the connection');
    }

    // ---- sync control ----------------------------------------------------------------

    public function test_overlapping_syncs_are_refused_and_a_running_sync_shows_as_syncing(): void
    {
        $this->link('outlook');
        $this->chooseMail();
        DB::table('hpbrain_ms_connections')->update(['last_sync_status' => 'running', 'updated_date' => gmdate('Y-m-d H:i:s')]);

        $this->assertSame('syncing', $this->conn('outlook')['status']);
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(409)->assertJsonPath('error', 'sync_active');
        $this->assertSame([], $this->urlsMatching('/messages/delta'));

        // A crashed worker's stale "running" (older than 30 minutes) does not block forever.
        DB::table('hpbrain_ms_connections')->update(['updated_date' => gmdate('Y-m-d H:i:s', time() - 3600)]);
        $this->assertSame('connected', $this->conn('outlook')['status']);
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);
        $this->assertSame('success', $this->conn('outlook')['last_sync_status']);
    }

    public function test_the_two_services_sync_independently_in_separate_datasets(): void
    {
        $sp = $this->link('sharepoint');
        $ol = $this->link('outlook');
        $this->chooseDrive();
        $this->chooseMail();
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        $this->assertSame(6, DB::table('hpbrain_operational_records')->where('dataset', 'sharepoint_'.substr(str_replace('-', '', $sp), 0, 8).'_files')->count());
        $this->assertSame(2, DB::table('hpbrain_operational_records')->where('dataset', 'outlook_'.substr(str_replace('-', '', $ol), 0, 8).'_items')->count());
        $this->assertSame(6, $this->conn('sharepoint')['record_count']);
        $this->assertSame(2, $this->conn('outlook')['record_count']);
        $this->assertSame(['outlook:'.$ol, 'sharepoint:'.$sp], DB::table('hpbrain_data_sources')->orderBy('source_key')->pluck('source_key')->all());
    }

    // ---- disconnect and degradation ----------------------------------------------------

    public function test_disconnect_wipes_the_token_and_delta_state_but_keeps_imported_records_and_calls_nobody(): void
    {
        $this->link('sharepoint');
        $this->link('outlook');
        $this->chooseDrive();
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);
        $this->assertNotNull(DB::table('hpbrain_ms_connections')->where('service', 'sharepoint')->value('delta_state_encrypted'));
        $before = count($this->recordedPaths());

        $this->api('DELETE', 'microsoft/sharepoint')->assertOk()->assertJsonPath('disconnected', true);

        $this->assertSame(0, DB::table('hpbrain_ms_connections')->where('service', 'sharepoint')->count(), 'row, refresh token and delta state are gone');
        $this->assertSame(1, DB::table('hpbrain_ms_connections')->where('service', 'outlook')->count(), 'the other service is untouched');
        $this->api('GET', 'microsoft')->assertJsonPath('services.sharepoint', null);
        $this->assertSame(6, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->count());
        $this->assertCount($before, $this->recordedPaths(), 'there is nothing to revoke at Microsoft: no call is made');
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(404);
        $this->api('DELETE', 'microsoft/sharepoint')->assertOk();   // idempotent
    }

    public function test_a_missing_table_degrades_to_a_clear_state_without_leaking_sql(): void
    {
        Schema::drop('hpbrain_ms_connections');

        $body = $this->api('GET', 'microsoft')->assertOk()->assertJsonPath('ready', false)->assertJsonPath('services.sharepoint', null)->assertJsonPath('services.outlook', null)->getContent();
        $this->assertStringNotContainsString('SQLSTATE', $body);

        foreach ([['POST', 'microsoft/sharepoint/connect'], ['POST', 'microsoft/outlook/sync'], ['GET', 'microsoft/outlook/folders'], ['GET', 'microsoft/sharepoint/sites?search=ab'], ['PUT', 'microsoft/outlook/scope']] as [$m, $u]) {
            $data = $m === 'PUT' ? ['folder_ids' => ['INBOX'], 'include_calendar' => false, 'days_back' => 30] : [];
            $r = $this->api($m, $u, $data)->assertStatus(409)->assertJsonPath('error', 'migration_pending');
            $this->assertStringNotContainsString('SQLSTATE', $r->getContent());
        }

        $this->api('DELETE', 'microsoft/outlook')->assertOk();

        // Credentials can still be saved when only the connections table is missing; with neither table, saving says so.
        $this->api('PUT', 'microsoft/credentials', ['client_id' => 'a.b', 'client_secret' => 'longenough1'])->assertOk();
        Schema::drop('hpbrain_ms_settings');
        $this->api('GET', 'microsoft')->assertOk()->assertJsonPath('credentials.can_save', false)->assertJsonPath('credentials.source', 'server');
        $this->api('PUT', 'microsoft/credentials', ['client_id' => 'a.b', 'client_secret' => 'longenough1'])->assertStatus(409)->assertJsonPath('error', 'migration_pending');
        $this->api('DELETE', 'microsoft/credentials')->assertOk();
    }

    public function test_an_unreadable_stored_token_asks_for_a_reconnect_instead_of_failing(): void
    {
        $this->link('outlook');
        DB::table('hpbrain_ms_connections')->update(['refresh_token_encrypted' => 'not-a-valid-payload']);

        $this->api('GET', 'microsoft/outlook/folders')->assertStatus(401)->assertJsonPath('error', 'reauthorize');
        $this->assertSame('reauthorize', $this->conn('outlook')['status']);
    }

    public function test_no_request_ever_leaves_for_an_unexpected_host_and_secrets_are_not_in_urls(): void
    {
        $this->link('sharepoint');
        $this->link('outlook');
        $this->chooseDrive();
        $this->chooseMail(true);
        $this->api('POST', 'microsoft/sharepoint/sync')->assertStatus(202);
        $this->api('POST', 'microsoft/outlook/sync')->assertStatus(202);

        foreach ($this->recordedPaths() as $u) {
            $host = (string) parse_url($u, PHP_URL_HOST);
            // generativelanguage.googleapis.com: Self-Evolving KG's semantic-
            // match embedding call for newly-extracted document entities —
            // sends only a title/filename string, never file content, and
            // is the one other host this sync is now intentionally allowed
            // to reach (see MicrosoftService::enrichBatch()).
            $this->assertContains($host, ['login.microsoftonline.com', 'graph.microsoft.com', 'generativelanguage.googleapis.com'], $u);
            $this->assertStringNotContainsString('rt-SECRET', $u);
            $this->assertStringNotContainsString('csecret-value', $u);
        }
    }
}
