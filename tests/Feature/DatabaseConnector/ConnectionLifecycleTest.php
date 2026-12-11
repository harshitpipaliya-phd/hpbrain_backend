<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use Illuminate\Support\Facades\DB;

/** Connections: test, save, secure storage, discovery, organization discovery, network safety. */
final class ConnectionLifecycleTest extends ConnectorTestCase
{
    public function test_drivers_endpoint_only_offers_what_this_server_can_actually_use(): void
    {
        $drivers = collect($this->api('GET', 'db-connectors/drivers')->assertOk()->json('drivers'))->keyBy('driver');

        $this->assertTrue($drivers['sqlite']['available']);

        foreach (['pgsql' => 'pdo_pgsql', 'sqlsrv' => 'pdo_sqlsrv'] as $driver => $ext) {
            $this->assertSame(extension_loaded($ext), $drivers[$driver]['available'], "{$driver} availability must follow {$ext}");

            if (! extension_loaded($ext)) {
                $this->assertStringContainsString($ext, $drivers[$driver]['unavailable_reason']);
            }
        }
    }

    public function test_sqlite_is_disabled_unless_the_operator_names_a_directory(): void
    {
        config(['brain.db_connector.sqlite_base_path' => null]);

        $this->api('POST', 'db-connections', $this->connectionPayload())->assertStatus(422)->assertJsonPath('error', 'driver_unavailable');
    }

    public function test_save_connection_tests_it_first_and_never_returns_credentials(): void
    {
        $payload = $this->connectionPayload() + ['username' => 'reader', 'password' => 'S3cret-Pass!word'];
        $r = $this->api('POST', 'db-connections', $payload)->assertStatus(201);

        $body = $r->getContent();
        $this->assertStringNotContainsString('S3cret-Pass!word', $body);
        $this->assertStringNotContainsString('secret_encrypted', $body);
        $r->assertJsonPath('connection.status', 'connected')->assertJsonPath('connection.has_credentials', true);

        $id = $r->json('connection.id');

        foreach (['', "/{$id}"] as $suffix) {
            $this->assertStringNotContainsString('S3cret-Pass!word', $this->api('GET', 'db-connections'.$suffix)->getContent());
        }
    }

    public function test_credentials_are_stored_encrypted_and_round_trip(): void
    {
        $payload = $this->connectionPayload() + ['username' => 'reader', 'password' => 'S3cret-Pass!word'];
        $id = $this->api('POST', 'db-connections', $payload)->json('connection.id');

        $stored = (string) DB::table('hpbrain_db_connections')->where('id', $id)->value('secret_encrypted');

        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('S3cret-Pass!word', $stored);
        $this->assertStringNotContainsString('reader', $stored);

        $open = app(\App\Domain\DatabaseConnector\CredentialVault::class)->open($stored);
        $this->assertSame(['username' => 'reader', 'password' => 'S3cret-Pass!word'], $open);

        // A different application key cannot read it, and says so safely.
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->app->forgetInstance('encrypter');

        try {
            app(\App\Domain\DatabaseConnector\CredentialVault::class)->open($stored);
            $this->fail('A different key must not decrypt the credentials.');
        } catch (\App\Domain\DatabaseConnector\ConnectorException $e) {
            $this->assertSame('credentials_unreadable', $e->errorCode);
            $this->assertStringNotContainsString('S3cret', $e->getMessage());
        }
    }

    public function test_credential_rotation_replaces_the_secret_without_exposing_it(): void
    {
        $id = $this->api('POST', 'db-connections', $this->connectionPayload() + ['username' => 'reader', 'password' => 'old-pass'])->json('connection.id');
        $before = DB::table('hpbrain_db_connections')->where('id', $id)->value('secret_encrypted');

        $r = $this->api('PATCH', "db-connections/{$id}", ['username' => 'reader2', 'password' => 'new-pass-123'])->assertOk();
        $this->assertStringNotContainsString('new-pass-123', $r->getContent());

        $after = DB::table('hpbrain_db_connections')->where('id', $id)->value('secret_encrypted');
        $this->assertNotSame($before, $after);
        $this->assertSame('new-pass-123', app(\App\Domain\DatabaseConnector\CredentialVault::class)->open($after)['password']);
        $r->assertJsonPath('connection.username_hint', 're***');
    }

    public function test_invalid_connections_are_rejected_with_safe_messages(): void
    {
        $this->api('POST', 'db-connections', $this->connectionPayload('Nope', 'missing.sqlite'))
            ->assertStatus(422)->assertJsonPath('error', 'database_not_found');

        foreach (['../school_erp.sqlite', '..\\school_erp.sqlite', '/etc/passwd', 'C:\\Windows\\win.ini'] as $evil) {
            $r = $this->api('POST', 'db-connections', $this->connectionPayload('Evil', $evil));
            $this->assertSame(422, $r->getStatusCode(), 'path "'.addcslashes($evil, "\0..\37").'" was accepted: '.$r->getContent());
        }

        $this->assertSame(0, DB::table('hpbrain_db_connections')->count(), 'a failed test must never leave a saved connection behind');

        // The HTTP stack strips NUL bytes, but the domain layer must not rely on that.
        try {
            \App\Domain\DatabaseConnector\ConnectionConfig::fromInput(['driver' => 'sqlite', 'database' => "school_erp.sqlite\0.png"], app(\App\Domain\DatabaseConnector\DriverRegistry::class));
            $this->fail('NUL byte in a file name must be rejected');
        } catch (\App\Domain\DatabaseConnector\ConnectorException $e) {
            $this->assertSame('invalid_database', $e->errorCode);
        }
    }

    public function test_duplicate_connection_names_are_refused_within_an_organization_only(): void
    {
        $this->createConnection(self::TENANT_A, 'Shared name');
        $this->api('POST', 'db-connections', $this->connectionPayload('Shared name'))->assertStatus(409)->assertJsonPath('error', 'name_taken');
        $this->api('POST', 'db-connections', $this->connectionPayload('Shared name'), self::TENANT_B)->assertStatus(201);
    }

    public function test_ssrf_destinations_are_refused_before_any_connection_is_attempted(): void
    {
        foreach (['127.0.0.1', '10.0.0.5', '192.168.1.10', '172.16.0.9', '169.254.169.254', '[::1]', '::ffff:10.0.0.1', '0.0.0.0'] as $host) {
            $r = $this->api('POST', 'db-connectors/test', ['driver' => 'mysql', 'host' => $host, 'port' => 3306, 'database' => 'x', 'username' => 'u', 'password' => 'p']);
            $r->assertStatus(422);
            $this->assertContains($r->json('error'), ['host_blocked', 'host_private'], "host {$host}");
        }

        $this->api('POST', 'db-connectors/test', ['driver' => 'mysql', 'host' => 'db.example.com/../x', 'port' => 3306, 'database' => 'x', 'username' => 'u', 'password' => 'p'])
            ->assertStatus(422)->assertJsonPath('error', 'invalid_host');
        $this->api('POST', 'db-connectors/test', ['driver' => 'mysql', 'host' => '8.8.8.8', 'port' => 22, 'database' => 'x', 'username' => 'u', 'password' => 'p'])
            ->assertStatus(422)->assertJsonPath('error', 'invalid_port');
    }

    public function test_metadata_endpoint_is_never_reachable_even_when_the_operator_allowlists_the_network(): void
    {
        config(['brain.db_connector.allowed_cidrs' => ['169.254.0.0/16', '10.0.0.0/8']]);
        $guard = new \App\Domain\DatabaseConnector\NetworkGuard();

        try {
            $guard->assertAllowed('169.254.169.254', 3306);
            $this->fail('The cloud metadata address must never be reachable.');
        } catch (\App\Domain\DatabaseConnector\ConnectorException $e) {
            $this->assertSame('host_blocked', $e->errorCode);
        }
    }

    public function test_discovery_reads_tables_columns_keys_relationships_and_organization_candidates(): void
    {
        $id = $this->createConnection();
        $r = $this->api('POST', "db-connections/{$id}/discover")->assertOk();
        $tables = collect($r->json('tables'))->keyBy('name');

        $this->assertEqualsCanonicalizing(['institutes', 'students', 'teachers', 'attendance', 'subjects', 'audit_trail'], $tables->keys()->all());
        $this->assertSame(['id'], $tables['students']['primary_key']);
        $this->assertSame([], $tables['audit_trail']['primary_key']);
        $this->assertSame('institutes', $tables['students']['foreign_keys'][0]['ref_table']);
        $this->assertSame(['institute_id'], $tables['students']['foreign_keys'][0]['columns']);
        $this->assertSame('students', $tables['attendance']['foreign_keys'][0]['ref_table']);

        $this->assertSame('institute_id', $tables['students']['tenant_columns'][0]['column']);
        $this->assertSame('high', $tables['students']['tenant_columns'][0]['confidence']);
        $this->assertSame('school_code', $tables['teachers']['tenant_columns'][0]['column']);
        $this->assertSame([], $tables['attendance']['tenant_columns'], 'attendance has no organization column; it must not be guessed');
        $this->assertSame([], $tables['subjects']['tenant_columns']);
        $this->assertContains('password_hash', $tables['students']['sensitive_columns']);

        $this->assertSame('institutes', $r->json('organization_tables.0.table'));
        $this->assertSame('name', $r->json('organization_tables.0.name_column'));
    }

    public function test_discovery_detects_schema_changes_on_refresh(): void
    {
        $id = $this->createConnection();
        $this->api('POST', "db-connections/{$id}/discover")->assertOk()->assertJsonPath('schema_changed', null);
        $this->api('POST', "db-connections/{$id}/discover")->assertOk()->assertJsonPath('schema_changed', null);

        $this->external->exec('ALTER TABLE students ADD COLUMN guardian TEXT');
        $this->api('POST', "db-connections/{$id}/discover")->assertOk()->assertJsonPath('schema_changed', true);
    }

    public function test_source_organizations_are_listed_and_similar_names_are_flagged(): void
    {
        $id = $this->createConnection();
        $this->api('POST', "db-connections/{$id}/discover")->assertOk();

        $r = $this->api('GET', "db-connections/{$id}/organizations", ['table' => 'institutes', 'pk_column' => 'id', 'name_column' => 'name'])->assertOk();
        $orgs = collect($r->json('organizations'))->keyBy('value');

        $this->assertCount(3, $orgs);
        $this->assertSame(1, $orgs['25']['similar_name_count']);
        $this->assertSame(1, $orgs['27']['similar_name_count']);
        $this->assertSame(0, $orgs['26']['similar_name_count']);

        $search = $this->api('GET', "db-connections/{$id}/organizations", ['table' => 'institutes', 'pk_column' => 'id', 'name_column' => 'name', 'search' => 'xyz'])->json('organizations');
        $this->assertSame(['26'], array_column($search, 'value'));

        $related = collect($this->api('GET', "db-connections/{$id}/organizations/related", ['value' => '25'])->assertOk()->json('related'))->keyBy('table');
        $this->assertSame(3, $related['students']['rows']);
        $this->assertSame(2, $related['teachers']['rows']);
    }

    public function test_organization_search_and_identifiers_are_parameterised(): void
    {
        $id = $this->createConnection();
        $this->api('POST', "db-connections/{$id}/discover")->assertOk();

        $r = $this->api('GET', "db-connections/{$id}/organizations", ['table' => 'institutes', 'pk_column' => 'id', 'name_column' => 'name', 'search' => "x%' OR '1'='1"])->assertOk();
        $this->assertSame([], $r->json('organizations'));

        foreach ([['table' => 'institutes; DROP TABLE students', 'pk_column' => 'id'], ['table' => 'institutes', 'pk_column' => 'id) FROM students --']] as $bad) {
            $this->api('GET', "db-connections/{$id}/organizations", $bad)->assertStatus(422);
        }

        $this->assertSame(6, (int) $this->external->query('SELECT COUNT(*) FROM students')->fetchColumn());
    }

    public function test_connection_failures_are_reported_safely_and_flag_the_connection(): void
    {
        $id = $this->createConnection();
        unset($this->external); // release the SQLite file lock (Windows)
        gc_collect_cycles();
        unlink($this->fixtureDir.DIRECTORY_SEPARATOR.'school_erp.sqlite');

        $this->api('POST', "db-connections/{$id}/test")->assertStatus(422)->assertJsonPath('error', 'database_not_found');
        $this->api('POST', "db-connections/{$id}/discover")->assertStatus(422);
    }

    public function test_disconnect_erases_the_secret_and_stops_syncing_but_keeps_imported_records(): void
    {
        $id = $this->approvedConnection();
        $this->api('POST', "db-connections/{$id}/sync")->assertStatus(202);
        $imported = count($this->records(self::TENANT_A));
        $this->assertGreaterThan(0, $imported);

        $this->api('DELETE', "db-connections/{$id}")->assertOk();

        $this->assertNull(DB::table('hpbrain_db_connections')->where('id', $id)->value('secret_encrypted'));
        $this->assertCount($imported, $this->records(self::TENANT_A), 'imported records are kept as provenance');
        $this->api('POST', "db-connections/{$id}/sync")->assertStatus(404);
        $this->assertSame(0, DB::table('hpbrain_data_sources')->where('tenant_id', self::TENANT_A)->where('is_active', 1)->count());
    }

    public function test_actions_are_audited_without_secrets(): void
    {
        $id = $this->api('POST', 'db-connections', $this->connectionPayload() + ['username' => 'reader', 'password' => 'Audit-Secret-9'])->json('connection.id');
        $this->api('PATCH', "db-connections/{$id}", ['password' => 'Audit-Secret-10'])->assertOk();

        $log = DB::table('hpbrain_audit_logs')->where('entity_type', 'db_connection')->get();
        $this->assertGreaterThanOrEqual(2, $log->count());
        $this->assertContains('db_connector.rotate_credentials', $log->pluck('action')->all());

        foreach ($log as $row) {
            $this->assertStringNotContainsString('Audit-Secret', json_encode((array) $row));
        }
    }

    public function test_a_role_without_settings_manage_is_denied(): void
    {
        $this->api('GET', 'db-connections', [], self::TENANT_A, 'viewer')->assertStatus(403);
        $this->api('POST', 'db-connections', $this->connectionPayload(), self::TENANT_A, 'viewer')->assertStatus(403);
        $this->assertContains($this->json('GET', '/api/v1/db-connections')->getStatusCode(), [401, 403], 'anonymous callers must be refused');
    }
}
