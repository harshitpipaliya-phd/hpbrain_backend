<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use Illuminate\Support\Facades\DB;

/**
 * One external database, two Brain organizations. Each must see, change and
 * ingest only its own connection, mapping, history, records and intelligence.
 */
final class CrossTenantIsolationTest extends ConnectorTestCase
{
    private function xyzMapping(): array
    {
        $m = $this->abcMapping();
        $m['source_organization']['value'] = '26';
        $m['tables']['teachers']['scope']['value'] = '26';
        $m['tables']['teachers']['scope']['value_confirmed'] = true;

        return $m;
    }

    public function test_two_organizations_map_two_source_organizations_from_one_database_without_mixing(): void
    {
        $a = $this->approvedConnection(self::TENANT_A, null, 'ABC ERP');
        $b = $this->approvedConnection(self::TENANT_B, $this->xyzMapping(), 'XYZ ERP');

        $this->api('POST', "db-connections/{$a}/sync")->assertStatus(202);
        $this->api('POST', "db-connections/{$b}/sync", [], self::TENANT_B)->assertStatus(202);

        $ra = json_encode($this->records(self::TENANT_A));
        $rb = json_encode($this->records(self::TENANT_B));

        foreach (['Asha Rao', 'Ben Iyer', 'Cara Nair', 'T. Mehta'] as $n) {
            $this->assertStringContainsString($n, $ra);
            $this->assertStringNotContainsString($n, $rb);
        }

        foreach (['Dev Shah', 'Esha Roy', 'T. Khan'] as $n) {
            $this->assertStringContainsString($n, $rb);
            $this->assertStringNotContainsString($n, $ra);
        }

        $this->assertSame(0, DB::table('hpbrain_operational_records')->whereNotIn('tenant_id', [self::TENANT_A, self::TENANT_B])->count());
    }

    public function test_one_organization_cannot_touch_anothers_connection_through_any_endpoint(): void
    {
        $a = $this->approvedConnection(self::TENANT_A);
        $this->api('POST', "db-connections/{$a}/sync")->assertStatus(202);
        $before = DB::table('hpbrain_db_connections')->where('id', $a)->first();

        $calls = [
            ['GET', "db-connections/{$a}", []], ['PATCH', "db-connections/{$a}", ['name' => 'hijack', 'password' => 'x']],
            ['DELETE', "db-connections/{$a}", []], ['POST', "db-connections/{$a}/test", []], ['POST', "db-connections/{$a}/discover", []],
            ['GET', "db-connections/{$a}/schema", []], ['GET', "db-connections/{$a}/organizations", ['table' => 'institutes', 'pk_column' => 'id']],
            ['GET', "db-connections/{$a}/organizations/related", ['value' => '25']], ['GET', "db-connections/{$a}/mapping", []],
            ['PUT', "db-connections/{$a}/mapping", ['mapping' => $this->abcMapping()]], ['POST', "db-connections/{$a}/mapping/validate", []],
            ['POST', "db-connections/{$a}/preview", []], ['POST', "db-connections/{$a}/approve", ['confirm' => true, 'mapping_hash' => str_repeat('a', 64)]],
            ['POST', "db-connections/{$a}/sync", []], ['PATCH', "db-connections/{$a}/schedule", ['enabled' => true]], ['GET', "db-connections/{$a}/sync-runs", []],
        ];

        foreach ($calls as [$method, $uri, $body]) {
            $r = $this->api($method, $uri, $body, self::TENANT_B);
            $this->assertSame(404, $r->getStatusCode(), "{$method} {$uri} must be 404 for another organization");
            $this->assertStringNotContainsString('ABC ERP', $r->getContent());
        }

        $after = DB::table('hpbrain_db_connections')->where('id', $a)->first();
        $this->assertEquals($before, $after, 'the foreign requests changed nothing');
        $this->assertSame([], $this->api('GET', 'db-connections', [], self::TENANT_B)->json('connections'));
    }

    public function test_a_tenant_id_smuggled_into_a_request_cannot_switch_organization(): void
    {
        $this->approvedConnection(self::TENANT_A);

        $r = $this->withToken($this->token(self::TENANT_B))->withHeaders(['X-Tenant-Id' => self::TENANT_A])
            ->json('POST', '/api/v1/db-connections', $this->connectionPayload('Smuggler') + ['tenant_id' => self::TENANT_A, 'tenantId' => self::TENANT_A]);

        $r->assertStatus(201)->assertJsonPath('connection.brain_organization_id', self::TENANT_B);
        $this->assertSame(self::TENANT_B, DB::table('hpbrain_db_connections')->where('name', 'Smuggler')->value('tenant_id'));
        $this->assertSame(1, DB::table('hpbrain_db_connections')->where('tenant_id', self::TENANT_A)->count());
    }

    public function test_a_source_organization_id_edited_after_approval_is_not_trusted(): void
    {
        $b = $this->approvedConnection(self::TENANT_B, $this->xyzMapping(), 'XYZ ERP');
        $row = DB::table('hpbrain_db_connections')->where('id', $b)->first();
        $m = json_decode($row->mapping, true);
        $m['source_organization']['value'] = '25';
        DB::table('hpbrain_db_connections')->where('id', $b)->update(['mapping' => json_encode($m)]);

        $run = $this->api('POST', "db-connections/{$b}/sync", [], self::TENANT_B)->assertStatus(202)->json('run');

        $this->assertSame('blocked', $run['status']);
        $this->assertSame([], $this->records(self::TENANT_B));
    }

    public function test_sync_history_and_records_are_partitioned_per_organization(): void
    {
        $a = $this->approvedConnection(self::TENANT_A);
        $b = $this->approvedConnection(self::TENANT_B, $this->xyzMapping(), 'XYZ ERP');
        $this->api('POST', "db-connections/{$a}/sync")->assertStatus(202);
        $this->api('POST', "db-connections/{$b}/sync", [], self::TENANT_B)->assertStatus(202);

        $this->assertCount(1, $this->api('GET', "db-connections/{$a}/sync-runs")->json('runs'));
        $this->assertSame('25', $this->api('GET', "db-connections/{$a}/sync-runs")->json('runs.0.source_org_value'));
        $this->assertSame('26', $this->api('GET', "db-connections/{$b}/sync-runs", [], self::TENANT_B)->json('runs.0.source_org_value'));
        $this->assertSame(8, $this->api('GET', 'db-connections')->json('connections.0.record_count'));
        $this->assertCount(1, $this->api('GET', 'db-connections', [], self::TENANT_B)->json('connections'));
    }

    public function test_multiple_databases_can_feed_one_organization_without_dataset_collisions(): void
    {
        copy($this->fixtureDir.DIRECTORY_SEPARATOR.'school_erp.sqlite', $this->fixtureDir.DIRECTORY_SEPARATOR.'second_erp.sqlite');

        $one = $this->approvedConnection(self::TENANT_A, null, 'ERP one');
        $two = $this->api('POST', 'db-connections', $this->connectionPayload('ERP two', 'second_erp.sqlite'))->json('connection.id');
        $this->api('POST', "db-connections/{$two}/discover")->assertOk();
        $this->api('PUT', "db-connections/{$two}/mapping", ['mapping' => $this->abcMapping()])->assertOk();
        $p = $this->api('POST', "db-connections/{$two}/preview")->json();
        $this->api('POST', "db-connections/{$two}/approve", ['confirm' => true, 'mapping_hash' => $p['mapping_hash']])->assertOk();

        $this->api('POST', "db-connections/{$one}/sync")->assertStatus(202);
        $this->api('POST', "db-connections/{$two}/sync")->assertStatus(202);

        $datasets = DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->distinct()->pluck('dataset');
        $this->assertCount(6, $datasets, 'each connection keeps its own datasets');
        $this->assertSame(16, DB::table('hpbrain_operational_records')->where('tenant_id', self::TENANT_A)->count());
    }
}
