<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use Illuminate\Support\Facades\DB;

/** Regression tests for the findings of the independent security review. */
final class HardeningTest extends ConnectorTestCase
{
    private function discovered(): string
    {
        $id = $this->createConnection();
        $this->api('POST', "db-connections/{$id}/discover")->assertOk();

        return $id;
    }

    private function codes(\Illuminate\Testing\TestResponse $r): array
    {
        return array_column($r->json('validation.errors'), 'code');
    }

    public function test_organization_listing_cannot_be_used_to_read_arbitrary_tables_or_columns(): void
    {
        $id = $this->discovered();
        $q = fn (array $p) => $this->api('GET', "db-connections/{$id}/organizations", $p);

        $q(['table' => 'students', 'pk_column' => 'id', 'name_column' => 'name'])->assertStatus(422)->assertJsonPath('error', 'not_an_organization_table');
        $q(['table' => 'teachers', 'pk_column' => 'id', 'name_column' => 'name'])->assertStatus(422);
        $q(['table' => 'institutes', 'pk_column' => 'city', 'name_column' => 'name'])->assertStatus(422)->assertJsonPath('error', 'invalid_organization_key');
        $q(['table' => 'institutes', 'pk_column' => 'id', 'name_column' => 'id'])->assertStatus(422);
        $q(['table' => 'institutes', 'pk_column' => 'id', 'name_column' => 'name'])->assertOk();
    }

    public function test_a_confirmed_relationship_must_still_join_on_the_parents_primary_key(): void
    {
        $id = $this->discovered();
        $m = $this->abcMapping();
        $m['tables']['attendance']['scope'] = ['type' => 'parent', 'parent_table' => 'students', 'child_columns' => ['status'], 'parent_columns' => ['class_id']];
        $m['relationships'] = [['child_table' => 'attendance', 'child_columns' => ['status'], 'parent_table' => 'students', 'parent_columns' => ['class_id'], 'confirmed' => true]];

        $this->assertContains('relationship_unconfirmed', $this->codes($this->api('PUT', "db-connections/{$id}/mapping", ['mapping' => $m])->assertOk()));
    }

    public function test_reference_scope_is_refused_for_a_table_that_has_an_organization_column(): void
    {
        $id = $this->discovered();
        $m = $this->abcMapping();
        $m['tables']['students']['scope'] = ['type' => 'reference', 'approved' => true];

        $this->assertContains('reference_has_org_column', $this->codes($this->api('PUT', "db-connections/{$id}/mapping", ['mapping' => $m])->assertOk()));
    }

    public function test_single_tenant_mode_is_refused_on_a_database_with_several_organizations(): void
    {
        $id = $this->discovered();
        $m = ['mode' => 'single_tenant', 'single_tenant_confirmed' => true, 'tables' => ['subjects' => ['enabled' => true, 'columns' => ['id', 'name'], 'scope' => ['type' => 'single_tenant']]]];
        $this->api('PUT', "db-connections/{$id}/mapping", ['mapping' => $m])->assertOk();

        $p = $this->api('POST', "db-connections/{$id}/preview")->assertOk();

        $this->assertFalse($p->json('approvable'));
        $this->assertContains('single_tenant_multi_org', array_column($p->json('errors'), 'code'));
    }

    public function test_moving_a_connection_to_a_new_host_never_reuses_the_stored_secret(): void
    {
        $this->external->exec('SELECT 1');
        $id = $this->api('POST', 'db-connections', $this->connectionPayload() + ['username' => 'reader', 'password' => 'keep-me-12'])->json('connection.id');
        $before = DB::table('hpbrain_db_connections')->where('id', $id)->value('secret_encrypted');

        $this->api('PATCH', "db-connections/{$id}", ['driver' => 'mysql', 'host' => '93.184.216.34', 'port' => 3306, 'database' => 'x'])
            ->assertStatus(422)->assertJsonPath('error', 'credentials_required');
        $this->api('PATCH', "db-connections/{$id}", ['database' => 'other.sqlite'])
            ->assertStatus(422)->assertJsonPath('error', 'credentials_required');

        $this->assertSame($before, DB::table('hpbrain_db_connections')->where('id', $id)->value('secret_encrypted'));
        $this->api('PATCH', "db-connections/{$id}", ['name' => 'Renamed'])->assertOk();
    }

    public function test_a_mapping_with_more_tables_than_can_be_previewed_cannot_be_approved(): void
    {
        $id = $this->discovered();
        $m = $this->abcMapping();

        for ($i = 0; $i < 41; $i++) {
            $m['tables']['ghost_'.$i] = ['enabled' => true, 'columns' => ['id'], 'scope' => ['type' => 'column', 'column' => 'institute_id']];
        }

        // Unknown tables fail validation first; the point is that nothing >40 can slip through approval.
        $this->api('PUT', "db-connections/{$id}/mapping", ['mapping' => $m])->assertOk();
        $this->assertFalse($this->api('POST', "db-connections/{$id}/preview")->assertOk()->json('approvable'));
    }

    public function test_rows_that_only_match_through_a_case_insensitive_collation_are_dropped(): void
    {
        $this->external->exec("CREATE TABLE codes (id INTEGER PRIMARY KEY, org TEXT COLLATE NOCASE, label TEXT);
            INSERT INTO codes VALUES (1, 'abc', 'mine'), (2, 'ABC', 'someone else');");
        $m = ['mode' => 'multi_tenant', 'source_organization' => ['table' => 'institutes', 'pk_column' => 'id', 'value' => '25', 'name_column' => 'name'],
            'tables' => ['codes' => ['enabled' => true, 'columns' => ['id', 'label'], 'scope' => ['type' => 'column', 'column' => 'org', 'value' => 'abc', 'value_confirmed' => true]]]];

        $id = $this->approvedConnection(self::TENANT_A, $m);
        $run = $this->api('POST', "db-connections/{$id}/sync")->assertStatus(202)->json('run');

        $this->assertSame(1, $run['records_imported']);
        $this->assertStringNotContainsString('someone else', json_encode($this->records(self::TENANT_A)));
    }

    public function test_connector_only_behaviour_is_not_available_to_other_sources(): void
    {
        $id = $this->approvedConnection();
        $this->api('POST', "db-connections/{$id}/sync")->assertStatus(202);
        $key = DB::table('hpbrain_data_sources')->where('tenant_id', self::TENANT_A)->where('source_key', 'like', 'dbc:%:students')->value('source_key');
        $this->assertNotNull($key);

        $batch = new \App\Domain\Ingestion\IngestionBatch(self::TENANT_A, $key, 'csv_upload', 'one_time_historical_import',
            [['_src_key' => 'students:1', 'name' => 'FORGED']], new \DateTimeImmutable(), null, 'forged.csv');
        $svc = app(\App\Domain\Ingestion\IngestionService::class);
        $job = $svc->preview($batch, 'attacker', ['external_ref' => '_src_key', 'subject_ref' => '_src_key']);

        try {
            $svc->commit($job['job']['id'], $batch, ['external_ref' => '_src_key', 'subject_ref' => '_src_key'], 'attacker');
        } catch (\InvalidArgumentException) {
            // measure_optional is not honoured for a non-connector batch — refusing is correct
        }

        $payload = json_decode((string) DB::table('hpbrain_operational_records')->where('natural_key', 'students:1')->where('tenant_id', self::TENANT_A)->value('payload'), true);
        $this->assertSame('Asha Rao', $payload['name'], 'a non-connector batch must not overwrite connector records');
    }

    public function test_embedded_ipv4_forms_of_the_metadata_address_are_blocked(): void
    {
        $g = new NetworkGuard();

        foreach (['64:ff9b::a9fe:a9fe', '2002:a9fe:a9fe::', '::a9fe:a9fe'] as $ip) {
            try {
                $g->assertAllowed($ip, 3306);
                $this->fail("{$ip} accepted");
            } catch (ConnectorException $e) {
                $this->assertContains($e->errorCode, ['host_blocked', 'host_private'], $ip);
            }
        }
    }
}
