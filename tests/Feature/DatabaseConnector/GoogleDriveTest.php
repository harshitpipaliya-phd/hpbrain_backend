<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/** Google Drive connector, with Google fully faked: no network, no real account. */
final class GoogleDriveTest extends ConnectorTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('hpbrain_drive_connections')) {
            Schema::create('hpbrain_drive_connections', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('account_email')->nullable();
                $t->text('secret_encrypted')->nullable();
                $t->string('folder_id', 128)->nullable();
                $t->string('folder_name')->nullable();
                $t->string('status', 24)->default('connected');
                $t->string('status_message', 500)->nullable();
                $t->text('sync_state')->nullable();
                $t->dateTime('last_sync_at')->nullable();
                $t->string('last_sync_status', 24)->nullable();
                $t->string('last_sync_message', 500)->nullable();
                $t->integer('record_count')->default(0);
                $t->boolean('is_active')->default(true);
                $t->string('created_by', 64);
                $t->timestamp('created_date')->nullable();
                $t->timestamp('updated_date')->nullable();
            });
        }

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

        config(['brain.google_drive.client_id' => 'cid.apps.example', 'brain.google_drive.client_secret' => 'csecret',
            'brain.google_drive.redirect_uri' => 'http://localhost/api/v1/google-drive/callback', 'brain.google_drive.frontend_url' => 'http://app.test']);
        $this->app['config']->set('queue.default', 'sync');
    }

    private bool $faked = false;
    private array $files = [];
    private int $tokenStatus = 200;

    /** Stubs accumulate (first match wins), so state lives in properties the stubs read at call time. */
    private function fakeGoogle(array $files = [], int $tokenStatus = 200): void
    {
        $this->files = $files;
        $this->tokenStatus = $tokenStatus;

        if ($this->faked ?? false) {
            return;
        }

        $this->faked = true;
        Http::fake([
            'oauth2.googleapis.com/token' => fn () => Http::response($this->tokenStatus === 200 ? ['access_token' => 'at-1', 'refresh_token' => 'rt-SECRET'] : ['error' => 'invalid_grant'], $this->tokenStatus),
            'oauth2.googleapis.com/revoke' => Http::response([], 200),
            'www.googleapis.com/drive/v3/about*' => Http::response(['user' => ['emailAddress' => 'owner@school.example']]),
            'www.googleapis.com/drive/v3/files/F1*' => Http::response(['id' => 'F1', 'name' => 'Policies', 'mimeType' => 'application/vnd.google-apps.folder', 'trashed' => false]),
            'www.googleapis.com/drive/v3/files/DOC1/export*' => Http::response('Leave policy: 12 days.'),
            'www.googleapis.com/drive/v3/files/DOC2/export*' => Http::response('Fee policy text.'),
            'www.googleapis.com/drive/v3/files*' => function ($req) {
                $q = (string) ($req->data()['q'] ?? '');

                return Http::response(str_contains($q, "mimeType = 'application/vnd.google-apps.folder'")
                    ? ['files' => [['id' => 'F1', 'name' => 'Policies']]]
                    : ['files' => $this->files]);
            },
        ]);
    }

    private function connectDrive(string $tenant = self::TENANT_A): void
    {
        $this->fakeGoogle();
        $state = app('encrypter')->encryptString(json_encode(['t' => $tenant, 'u' => 'user-'.$tenant, 'n' => 'x', 'exp' => time() + 300]));
        $this->get('/api/v1/google-drive/callback?code=abc&state='.urlencode($state))->assertRedirect('http://app.test/?drive=connected');
    }

    private function docs(): array
    {
        return [
            ['id' => 'DOC1', 'name' => 'Leave policy', 'mimeType' => 'application/vnd.google-apps.document', 'modifiedTime' => '2026-12-01T10:00:00.000Z', 'webViewLink' => 'https://docs.google.com/d/DOC1'],
            ['id' => 'DOC2', 'name' => 'Fee policy', 'mimeType' => 'application/vnd.google-apps.document', 'modifiedTime' => '2026-12-02T10:00:00.000Z', 'webViewLink' => 'https://docs.google.com/d/DOC2'],
            ['id' => 'PDF1', 'name' => 'Scan.pdf', 'mimeType' => 'application/pdf', 'modifiedTime' => '2026-12-03T10:00:00.000Z', 'webViewLink' => 'https://drive.google.com/PDF1'],
        ];
    }

    public function test_reports_not_configured_and_refuses_to_start(): void
    {
        config(['brain.google_drive.client_id' => null, 'brain.google_drive.client_secret' => null]);

        $this->api('GET', 'google-drive')->assertOk()->assertJsonPath('configured', false)->assertJsonPath('connection', null);
        $this->api('POST', 'google-drive/connect')->assertStatus(409)->assertJsonPath('error', 'not_configured');
    }

    public function test_a_missing_table_degrades_to_a_clear_state_without_leaking_sql(): void
    {
        Schema::drop('hpbrain_drive_connections');

        $body = $this->api('GET', 'google-drive')->assertOk()->assertJsonPath('ready', false)->assertJsonPath('connection', null)->getContent();
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->api('POST', 'google-drive/connect')->assertStatus(409)->assertJsonPath('error', 'migration_pending');
        $this->api('GET', 'google-drive/folders')->assertStatus(409)->assertJsonPath('error', 'migration_pending');
    }

    public function test_connect_returns_a_read_only_offline_authorization_url(): void
    {
        $url = (string) $this->api('POST', 'google-drive/connect')->assertOk()->json('auth_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        $this->assertStringStartsWith('https://accounts.google.com/', $url);
        $this->assertStringContainsString('drive.readonly', $q['scope']);
        $this->assertStringNotContainsString('csecret', $url);
        $this->assertSame('offline', $q['access_type']);
        $this->assertNotEmpty($q['state']);
    }

    public function test_callback_links_the_tenant_in_the_signed_state_and_never_exposes_the_token(): void
    {
        $this->connectDrive(self::TENANT_A);

        $row = DB::table('hpbrain_drive_connections')->first();
        $this->assertSame(self::TENANT_A, $row->tenant_id);
        $this->assertSame('owner@school.example', $row->account_email);
        $this->assertStringNotContainsString('rt-SECRET', (string) $row->secret_encrypted, 'stored sealed, not plain');
        $this->assertSame('rt-SECRET', app('encrypter')->decryptString($row->secret_encrypted));

        $body = $this->api('GET', 'google-drive')->assertOk()->assertJsonPath('connection.account_email', 'owner@school.example')->getContent();
        $this->assertStringNotContainsString('rt-SECRET', $body);
        $this->assertStringNotContainsString('secret_encrypted', $body);
    }

    public function test_callback_rejects_forged_expired_or_denied_requests(): void
    {
        $this->fakeGoogle();
        $expired = app('encrypter')->encryptString(json_encode(['t' => '4', 'u' => 'u', 'n' => 'x', 'exp' => time() - 5]));

        $this->get('/api/v1/google-drive/callback?code=abc&state=forged')->assertRedirectContains('drive=error');
        $this->get('/api/v1/google-drive/callback?code=abc&state='.urlencode($expired))->assertRedirectContains('drive=error');
        $this->get('/api/v1/google-drive/callback?error=access_denied')->assertRedirect('http://app.test/?drive=denied');
        $this->assertSame(0, DB::table('hpbrain_drive_connections')->count());
    }

    public function test_requires_the_settings_permission_and_is_tenant_isolated(): void
    {
        $this->connectDrive(self::TENANT_A);

        $this->api('GET', 'google-drive', [], self::TENANT_A, 'viewer')->assertStatus(403);
        $this->api('GET', 'google-drive', [], self::TENANT_B)->assertOk()->assertJsonPath('connection', null);
        $this->api('GET', 'google-drive/folders', [], self::TENANT_B)->assertStatus(404)->assertJsonPath('error', 'not_connected');
        $this->api('POST', 'google-drive/sync', [], self::TENANT_B)->assertStatus(404);
        $this->api('PUT', 'google-drive/folder', ['folder_id' => 'F1'], self::TENANT_B)->assertStatus(404);
    }

    public function test_lists_folders_and_chooses_one_with_validation(): void
    {
        $this->connectDrive();

        $this->api('GET', 'google-drive/folders')->assertOk()->assertJsonPath('folders.0.name', 'Policies');
        $this->api('PUT', 'google-drive/folder', ['folder_id' => 'a b; drop'])->assertStatus(422)->assertJsonPath('error', 'bad_id');
        $this->api('PUT', 'google-drive/folder', ['folder_id' => 'F1'])->assertOk()->assertJsonPath('connection.folder_name', 'Policies');
    }

    public function test_sync_needs_a_folder_then_imports_files_with_provenance_and_does_not_duplicate(): void
    {
        $this->connectDrive();
        $this->api('POST', 'google-drive/sync')->assertStatus(422)->assertJsonPath('error', 'no_folder');
        $this->api('PUT', 'google-drive/folder', ['folder_id' => 'F1'])->assertOk();

        $this->fakeGoogle($this->docs());
        $this->api('POST', 'google-drive/sync')->assertStatus(202);

        $dataset = 'gdrive_'.substr(str_replace('-', '', (string) DB::table('hpbrain_drive_connections')->value('id')), 0, 8).'_files';
        $rows = DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->where('dataset', $dataset)->get();
        $this->assertCount(3, $rows);
        $payload = json_decode((string) $rows->first()->payload, true);
        $this->assertSame('owner@school.example', $payload['_src_account']);
        $this->assertStringStartsWith('file:', $payload['_src_key']);
        $this->assertSame(0, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_B)->count());

        $c = $this->api('GET', 'google-drive')->json('connection');
        $this->assertSame('success', $c['last_sync_status']);
        $this->assertSame(3, $c['record_count']);

        // Same files again: still 3 rows.
        $this->api('POST', 'google-drive/sync')->assertStatus(202);
        $this->assertSame(3, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->where('dataset', $dataset)->count());
    }

    public function test_a_revoked_google_grant_marks_the_connection_for_reconnect(): void
    {
        $this->connectDrive();
        $this->api('PUT', 'google-drive/folder', ['folder_id' => 'F1'])->assertOk();
        $this->fakeGoogle([], 400);

        $this->api('POST', 'google-drive/sync')->assertStatus(202);
        $c = $this->api('GET', 'google-drive')->json('connection');
        $this->assertSame('reauthorize', $c['status']);
        $this->assertSame('failed', $c['last_sync_status']);
        $this->assertStringContainsString('Reconnect', $c['last_sync_message']);
    }

    public function test_disconnect_wipes_the_stored_token_but_keeps_imported_records(): void
    {
        $this->connectDrive();
        $this->api('PUT', 'google-drive/folder', ['folder_id' => 'F1'])->assertOk();
        $this->fakeGoogle($this->docs());
        $this->api('POST', 'google-drive/sync')->assertStatus(202);

        $this->api('DELETE', 'google-drive')->assertOk()->assertJsonPath('disconnected', true);

        $this->assertNull(DB::table('hpbrain_drive_connections')->value('secret_encrypted'));
        $this->api('GET', 'google-drive')->assertJsonPath('connection', null);
        $this->assertGreaterThan(0, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->count());
        Http::assertSent(fn ($r) => str_contains((string) $r->url(), 'oauth2.googleapis.com/revoke'));
    }

    public function test_an_admin_can_enter_the_google_client_in_the_app_and_the_secret_is_never_returned(): void
    {
        config(['brain.google_drive.client_id' => null, 'brain.google_drive.client_secret' => null]);
        $this->api('GET', 'google-drive')->assertJsonPath('configured', false)->assertJsonPath('credentials.source', null);

        $res = $this->api('PUT', 'google-drive/credentials', ['client_id' => 'mine.apps.googleusercontent.com', 'client_secret' => 'GOCSPX-supersecret']);
        $res->assertOk()->assertJsonPath('configured', true)->assertJsonPath('credentials.source', 'app')->assertJsonPath('credentials.client_id', 'mine.apps.googleusercontent.com');
        $this->assertStringNotContainsString('supersecret', $res->getContent());
        $this->assertStringNotContainsString('supersecret', $this->api('GET', 'google-drive')->getContent());

        $stored = DB::table('hpbrain_drive_settings')->first();
        $this->assertSame(self::TENANT_A, $stored->tenant_id);
        $this->assertStringNotContainsString('supersecret', (string) $stored->client_secret_encrypted);
        $this->assertSame('GOCSPX-supersecret', app('encrypter')->decryptString($stored->client_secret_encrypted));

        // The sign-in URL uses THIS organization's client, not a server-wide one.
        $url = (string) $this->api('POST', 'google-drive/connect')->assertOk()->json('auth_url');
        $this->assertStringContainsString('client_id=mine.apps.googleusercontent.com', $url);
        $this->assertStringNotContainsString('supersecret', $url);

        // Another organization is unaffected.
        $this->api('GET', 'google-drive', [], self::TENANT_B)->assertJsonPath('configured', false)->assertJsonPath('credentials.client_id', null);
    }

    public function test_credentials_need_the_permission_and_valid_input_and_can_be_removed(): void
    {
        config(['brain.google_drive.client_id' => null, 'brain.google_drive.client_secret' => null]);

        $this->api('PUT', 'google-drive/credentials', ['client_id' => 'a.b', 'client_secret' => 'longenough1'], self::TENANT_A, 'viewer')->assertStatus(403);
        $this->api('PUT', 'google-drive/credentials', ['client_id' => 'bad id!', 'client_secret' => 'longenough1'])->assertStatus(422);
        $this->api('PUT', 'google-drive/credentials', ['client_id' => 'a.b', 'client_secret' => 'short'])->assertStatus(422);
        $this->assertSame(0, DB::table('hpbrain_drive_settings')->count());

        $this->api('PUT', 'google-drive/credentials', ['client_id' => 'a.b', 'client_secret' => 'longenough1'])->assertOk();
        $this->api('DELETE', 'google-drive/credentials')->assertOk()->assertJsonPath('configured', false);
        $this->assertSame(0, DB::table('hpbrain_drive_settings')->count());
    }

    public function test_changing_the_client_marks_an_existing_sign_in_for_reconnect(): void
    {
        $this->connectDrive();
        $this->api('PUT', 'google-drive/credentials', ['client_id' => 'new.client', 'client_secret' => 'longenough1'])->assertOk()->assertJsonPath('connection.status', 'reauthorize');
    }
}
