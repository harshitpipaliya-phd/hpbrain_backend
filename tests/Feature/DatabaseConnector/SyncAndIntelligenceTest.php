<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\ConnectorService;
use App\Domain\DatabaseConnector\ScopedReader;
use App\Domain\Intelligence\OrganizationDataProfiler;
use App\Repositories\DbConnectionRepository;

/** Ingestion through the existing pipeline: scoping, provenance, idempotency, incremental, drift, failures. */
final class SyncAndIntelligenceTest extends ConnectorTestCase
{
    private function sync(string $id, string $tenant = self::TENANT_A): array
    {
        return $this->api('POST', "db-connections/{$id}/sync", [], $tenant)->assertStatus(202)->json('run');
    }

    /** @return array<string, array<string, mixed>> */
    private function byTable(array $run): array
    {
        return collect($run['tables_detail'])->keyBy('table')->all();
    }

    public function test_initial_sync_imports_only_the_selected_organizations_rows(): void
    {
        $id = $this->approvedConnection();
        $run = $this->sync($id);

        $this->assertSame('success', $run['status'], json_encode($run));
        $t = $this->byTable($run);
        $this->assertSame(3, $t['students']['imported']);
        $this->assertSame(2, $t['teachers']['imported']);
        $this->assertSame(3, $t['attendance']['imported']);
        $this->assertSame(8, $run['records_imported']);

        $all = json_encode($this->records(self::TENANT_A));
        foreach (['Dev Shah', 'Esha Roy', 'Fay Kapoor', 'T. Khan'] as $other) {
            $this->assertStringNotContainsString($other, $all, "{$other} belongs to another source organization");
        }

        $this->assertCount(8, $this->records(self::TENANT_A));
        $this->assertSame([], $this->records(self::TENANT_B));
    }

    public function test_secret_columns_are_never_ingested_and_provenance_is_kept(): void
    {
        $id = $this->approvedConnection();
        $this->sync($id);

        $rec = collect($this->records(self::TENANT_A, 'dbc_%_students'))->firstWhere('natural_key', 'students:1');
        $this->assertNotNull($rec);
        $payload = json_decode($rec['payload'], true);

        $this->assertArrayNotHasKey('password_hash', $payload);
        $this->assertSame('students', $payload['_src_table']);
        $this->assertSame('students:1', $payload['_src_key']);
        $this->assertSame($id, $payload['_src_connection']);
        $this->assertSame('25', $payload['_src_org']);
        $this->assertSame('Asha Rao', $payload['name']);
        $this->assertSame('students:1', $rec['subject_ref'], 'with no mapped subject the record key is the honest subject');
        $this->assertStringStartsWith('db:'.$id.':students', (string) $rec['source_file']);
        $this->assertNotNull($rec['import_job_id']);
        $this->assertNull($rec['occurred_at'], 'no timestamp was mapped, so none is invented');
    }

    public function test_the_ingested_data_reaches_the_existing_intelligence_profiler(): void
    {
        $id = $this->approvedConnection();
        $this->sync($id);

        $datasets = collect(app(OrganizationDataProfiler::class)->datasets(self::TENANT_A));
        $names = $datasets->pluck('dataset')->all();

        $this->assertCount(3, $names);
        foreach ($names as $n) {
            $this->assertMatchesRegularExpression('/^dbc_[0-9a-f]{8}_/', $n);
        }
        $this->assertSame(3, $datasets->first(fn ($d) => str_ends_with($d['dataset'], '_students'))['records']);
        $this->assertSame([], app(OrganizationDataProfiler::class)->datasets(self::TENANT_B), 'another organization sees nothing');
    }

    public function test_repeating_a_sync_creates_no_duplicates_and_reports_everything_skipped(): void
    {
        $id = $this->approvedConnection();
        $this->sync($id);
        $before = $this->records(self::TENANT_A);

        $second = $this->sync($id);

        $this->assertSame('success', $second['status']);
        $this->assertSame(0, $second['records_imported']);
        $this->assertSame(0, $second['records_updated']);
        $this->assertSame(8, $second['records_skipped']);
        $this->assertCount(8, $this->records(self::TENANT_A));
        $this->assertEquals(array_column($before, 'id'), array_column($this->records(self::TENANT_A), 'id'));
    }

    public function test_a_changed_source_row_updates_in_place_without_duplicating(): void
    {
        $id = $this->approvedConnection();
        $this->sync($id);
        $this->external->exec("UPDATE students SET name = 'Asha R. Rao' WHERE id = 1");

        $run = $this->sync($id);

        $this->assertSame(1, $run['records_updated']);
        $this->assertSame(0, $run['records_imported']);
        $rows = array_values(array_filter($this->records(self::TENANT_A, 'dbc_%_students'), fn ($r) => $r['natural_key'] === 'students:1'));
        $this->assertCount(1, $rows);
        $this->assertSame('Asha R. Rao', json_decode($rows[0]['payload'], true)['name']);
    }

    public function test_incremental_sync_reads_only_rows_changed_since_the_checkpoint(): void
    {
        $m = $this->abcMapping();
        $m['tables']['students']['watermark_column'] = 'updated_at';
        $id = $this->approvedConnection(self::TENANT_A, $m);

        $first = $this->byTable($this->sync($id));
        $this->assertSame('initial', $first['students']['mode']);
        $this->assertSame(3, $first['students']['read']);

        $this->external->exec("UPDATE students SET name = 'Cara N.', updated_at = '2026-06-01 00:00:00' WHERE id = 3");
        $this->external->exec("INSERT INTO students (id, institute_id, name, updated_at) VALUES (10, 25, 'New Kid', '2026-06-02 00:00:00')");
        $this->external->exec("INSERT INTO students (id, institute_id, name, updated_at) VALUES (11, 26, 'Other Org', '2026-06-03 00:00:00')");

        $second = $this->byTable($this->sync($id));

        $this->assertSame('incremental', $second['students']['mode']);
        $this->assertSame(2, $second['students']['read'], 'only the changed and the new row of THIS organization are read');
        $this->assertSame(1, $second['students']['imported']);
        $this->assertSame(1, $second['students']['updated']);
        $this->assertStringNotContainsString('Other Org', json_encode($this->records(self::TENANT_A)));

        $third = $this->byTable($this->sync($id));
        $this->assertSame(1, $third['students']['read'], '>= checkpoint re-reads only the boundary row, which dedupes to a skip');
        $this->assertSame(0, $third['students']['imported'] + $third['students']['updated']);
    }

    public function test_schema_changes_after_approval_block_the_sync_and_demand_review(): void
    {
        $id = $this->approvedConnection();
        $this->sync($id);
        $count = count($this->records(self::TENANT_A));

        $this->external->exec('ALTER TABLE students ADD COLUMN guardian TEXT');
        $run = $this->sync($id);

        $this->assertSame('blocked', $run['status']);
        $this->assertStringContainsString('schema changed', strtolower($run['error_message']));
        $this->assertCount($count, $this->records(self::TENANT_A));
        $this->api('GET', "db-connections/{$id}")->assertJsonPath('connection.mapping_status', 'needs_review');
        $this->api('POST', "db-connections/{$id}/sync")->assertStatus(409);
    }

    public function test_a_renamed_or_removed_source_organization_stops_ingestion(): void
    {
        $id = $this->approvedConnection();
        $this->external->exec("UPDATE institutes SET name = 'Totally Different School' WHERE id = 25");
        $run = $this->sync($id);
        $this->assertSame('blocked', $run['status']);
        $this->assertStringContainsString('name changed', $run['error_message']);
        $this->assertSame([], $this->records(self::TENANT_A));

        $this->external->exec("UPDATE institutes SET name = 'ABC School' WHERE id = 25");
        $this->external->exec('PRAGMA foreign_keys = OFF');
        $this->external->exec('DELETE FROM institutes WHERE id = 25');
        $run = $this->sync($id);
        $this->assertSame('blocked', $run['status']);
        $this->assertStringContainsString('no longer exists', $run['error_message']);
    }

    public function test_an_unavailable_source_fails_the_run_visibly_and_flags_the_connection(): void
    {
        $id = $this->approvedConnection();
        unset($this->external);
        gc_collect_cycles();
        unlink($this->fixtureDir.DIRECTORY_SEPARATOR.'school_erp.sqlite');

        $run = $this->sync($id);

        $this->assertSame('failed', $run['status']);
        $this->assertNotEmpty($run['error_message']);
        $this->assertNotNull($run['finished_at']);
        $this->api('GET', "db-connections/{$id}/sync-runs")->assertOk()->assertJsonPath('runs.0.status', 'failed');
    }

    public function test_sync_history_reports_counts_duration_and_organization(): void
    {
        $id = $this->approvedConnection();
        $this->sync($id);

        $runs = $this->api('GET', "db-connections/{$id}/sync-runs")->assertOk()->json('runs');

        $this->assertCount(1, $runs);
        $this->assertSame('ABC School', $runs[0]['source_org_label']);
        $this->assertSame('25', $runs[0]['source_org_value']);
        $this->assertSame(8, $runs[0]['records_imported']);
        $this->assertNotNull($runs[0]['duration_ms']);
        $this->assertCount(3, $runs[0]['tables_detail']);
        $this->api('GET', "db-connections/{$id}")->assertJsonPath('connection.record_count', 8)->assertJsonPath('connection.last_sync_status', 'success');
    }

    public function test_single_tenant_mode_reads_the_whole_confirmed_dedicated_database(): void
    {
        $pdo = new \PDO('sqlite:'.$this->fixtureDir.DIRECTORY_SEPARATOR.'dedicated.sqlite');
        $pdo->exec("CREATE TABLE subjects (id INTEGER PRIMARY KEY, name TEXT); INSERT INTO subjects VALUES (1,'Maths'),(2,'Science');");
        unset($pdo);

        $m = ['mode' => 'single_tenant', 'single_tenant_confirmed' => true, 'tables' => [
            'subjects' => ['enabled' => true, 'columns' => ['id', 'name'], 'scope' => ['type' => 'single_tenant']],
        ]];
        $id = $this->api('POST', 'db-connections', $this->connectionPayload('Dedicated', 'dedicated.sqlite'))->json('connection.id');
        $this->api('POST', "db-connections/{$id}/discover")->assertOk();
        $this->api('PUT', "db-connections/{$id}/mapping", ['mapping' => $m])->assertOk();
        $p = $this->api('POST', "db-connections/{$id}/preview")->assertOk();
        $this->assertTrue($p->json('approvable'), json_encode($p->json('errors')));
        $this->api('POST', "db-connections/{$id}/approve", ['confirm' => true, 'mapping_hash' => $p->json('mapping_hash')])->assertOk();
        $run = $this->sync($id);

        $this->assertSame('success', $run['status']);
        $this->assertSame(2, $run['records_imported']);
    }

    public function test_reference_tables_import_only_after_individual_approval(): void
    {
        $m = $this->abcMapping();
        $m['tables']['subjects'] = ['enabled' => true, 'columns' => ['id', 'name'], 'scope' => ['type' => 'reference', 'approved' => true]];
        $id = $this->approvedConnection(self::TENANT_A, $m);

        $this->assertSame(2, $this->byTable($this->sync($id))['subjects']['imported']);
    }

    public function test_the_reader_cannot_build_an_unscoped_query_even_if_asked_directly(): void
    {
        $id = $this->createConnection();
        $this->api('POST', "db-connections/{$id}/discover")->assertOk();
        $row = app(DbConnectionRepository::class)->find(self::TENANT_A, $id);
        $snap = app(ConnectorService::class)->snapshotOf($row);
        $db = app(ConnectorService::class)->open($row);

        $cases = [
            'no scope' => ['students' => ['enabled' => true, 'columns' => ['id'], 'scope' => ['type' => null]]],
            'empty value' => ['students' => ['enabled' => true, 'columns' => ['id'], 'scope' => ['type' => 'column', 'column' => 'institute_id', 'value' => '']]],
            'unapproved reference' => ['students' => ['enabled' => true, 'columns' => ['id'], 'scope' => ['type' => 'reference', 'approved' => false]]],
            'unconfirmed single-tenant' => ['students' => ['enabled' => true, 'columns' => ['id'], 'scope' => ['type' => 'single_tenant']]],
            'disabled table' => ['students' => ['enabled' => false, 'columns' => ['id'], 'scope' => ['type' => 'column', 'column' => 'institute_id', 'value' => '25']]],
        ];

        foreach ($cases as $label => $tables) {
            $reader = new ScopedReader($db, $snap, ['mode' => 'multi_tenant', 'source_organization' => [], 'tables' => $tables]);

            try {
                $reader->count('students');
                $this->fail("{$label}: an unscoped read was allowed");
            } catch (ConnectorException $e) {
                $this->assertContains($e->errorCode, ['unscoped_table', 'table_not_mapped'], $label);
            }
        }

        $db->close();
    }

    public function test_the_external_handle_refuses_anything_that_is_not_a_single_select(): void
    {
        $id = $this->createConnection();
        $db = app(ConnectorService::class)->open(app(DbConnectionRepository::class)->find(self::TENANT_A, $id));

        foreach (['DELETE FROM students', 'UPDATE students SET name = 1', 'DROP TABLE students', 'SELECT 1; DROP TABLE students', 'SELECT 1 -- x', 'PRAGMA writable_schema = 1', 'INSERT INTO students (id) VALUES (99)'] as $sql) {
            try {
                $db->select($sql);
                $this->fail("accepted: {$sql}");
            } catch (ConnectorException $e) {
                $this->assertSame('query_rejected', $e->errorCode);
            }
        }

        $this->assertTrue($db->readOnlySession);
        $db->close();
        $this->assertSame(6, (int) $this->external->query('SELECT COUNT(*) FROM students')->fetchColumn());
    }

    public function test_injection_in_filter_values_is_bound_not_executed(): void
    {
        $m = $this->abcMapping();
        $m['tables']['teachers']['scope']['value'] = "25' OR '1'='1";
        $m['tables']['teachers']['scope']['value_confirmed'] = true;
        $id = $this->approvedConnection(self::TENANT_A, $m);
        $run = $this->sync($id);

        $this->assertSame(0, $this->byTable($run)['teachers']['imported'], 'the injected value matched no teacher row');
        $this->assertSame(3, (int) $this->external->query('SELECT COUNT(*) FROM teachers')->fetchColumn());
        $this->assertStringNotContainsString('T. Khan', json_encode($this->records(self::TENANT_A)));
    }
}
