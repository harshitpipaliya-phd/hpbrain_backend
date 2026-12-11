<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\GraphQueryPort;
use App\Domain\Universal\EntityResolver;
use App\Support\Jwt;
use Database\Seeders\EntityMappingSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\BuildsBrainSchema;
use Tests\Support\BuildsErpFixture;
use Tests\TestCase;

/**
 * GET operations/{tenantId}/coverage — five separate, honestly-scoped
 * answers to "how much of this tenant's data does the Brain actually see".
 *
 * WHAT THIS PINS.
 *
 *   THE FIVE AXES NEVER COLLAPSE INTO ONE NUMBER. Source discovery, record
 *   processing, field completeness, data quality and freshness each carry
 *   their own supported/reason pair and their own percentage.
 *
 *   AN UNMAPPED ENTITY IS NAMED, NOT HIDDEN. This tenant's fixture leaves
 *   Student unmapped; the coverage report must say so by name.
 *
 *   NOTHING IS CLAIMED AS 100% WHEN A SOURCE HAS NEVER SYNCED, an import job
 *   has never run, or no operational record exists — each of those states
 *   is `supported: false` with a reason, never a fabricated percentage.
 */
final class DataCoverageTest extends TestCase
{
    use BuildsBrainSchema;
    use BuildsErpFixture;

    private const TENANT = '4';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
        $this->buildErpSchema();
        $this->seedErpFixture();
        (new EntityMappingSeeder())->run();
        Cache::store('file')->flush();
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-1', 'tenantId' => self::TENANT, 'role' => 'admin',
        ])];
    }

    private function fetch(): array
    {
        return $this->withHeaders($this->auth())
            ->getJson('/api/v1/operations/'.self::TENANT.'/coverage')
            ->assertOk()
            ->json();
    }

    /** @param array<string, mixed> $overrides */
    private function record(string $dataset, array $overrides = []): void
    {
        static $n = 0;
        $n++;

        DB::table('hpbrain_operational_records')->insert(array_merge([
            'id' => (string) Str::uuid(),
            'tenant_id' => self::TENANT,
            'org_id' => self::TENANT,
            'dataset' => $dataset,
            'natural_key' => $dataset.'-'.$n,
            'row_hash' => str_repeat('0', 64),
            'occurred_at' => '2026-06-01 09:00:00',
            'created_date' => '2026-06-01 09:00:00',
            'updated_date' => '2026-06-01 09:00:00',
        ], $overrides));
    }

    public function test_an_organization_with_nothing_connected_reports_gaps_not_fabricated_coverage(): void
    {
        $body = $this->fetch();

        self::assertFalse($body['recordProcessing']['supported']);
        self::assertNotEmpty($body['recordProcessing']['reason']);
        self::assertFalse($body['fieldCompleteness']['supported']);
        self::assertFalse($body['dataQuality']['supported']);
        self::assertSame([], $body['sourceDiscovery']['configuredSources']);
    }

    public function test_source_discovery_names_the_unmapped_entity_rather_than_hiding_it(): void
    {
        $body = $this->fetch();

        self::assertContains('Student', $body['sourceDiscovery']['universalEntities']['unmappedEntities']);
        self::assertLessThan(
            count(EntityResolver::ENTITIES),
            $body['sourceDiscovery']['universalEntities']['mapped'],
        );
        self::assertLessThan(100.0, $body['sourceDiscovery']['universalEntities']['coveragePct']);
    }

    public function test_field_completeness_and_record_processing_are_reported_separately(): void
    {
        $this->record('job_order', [
            'status' => 'Completed', 'occurred_at' => '2026-06-01 09:00:00', 'closed_at' => '2026-06-01 12:00:00',
            'category' => 'Category A', 'department_label' => 'Field Operations', 'subject_ref' => 'subject-1',
        ]);
        $this->record('job_order', [
            'status' => 'Open', 'occurred_at' => '2026-06-02 09:00:00',
            'category' => 'Category A', 'department_label' => 'Field Operations', 'subject_ref' => 'subject-2',
        ]);

        DB::table('hpbrain_import_jobs')->insert([
            'id' => 'job-1', 'tenant_id' => self::TENANT, 'import_type' => 'csv', 'entity_type' => 'OperationalRecord',
            'status' => 'completed_with_errors', 'total_rows' => 10, 'processed_rows' => 8,
            'success_count' => 6, 'error_count' => 1, 'duplicate_count' => 1,
            'error_report' => json_encode([['message' => 'row 7: missing subject reference']]),
            'started_by' => 'test', 'completed_date' => '2026-06-01 10:00:00', 'created_date' => '2026-06-01 09:00:00',
        ]);

        $body = $this->fetch();

        // Record processing: submitted vs actually processed.
        self::assertTrue($body['recordProcessing']['supported']);
        self::assertSame(10, $body['recordProcessing']['totalRowsSubmitted']);
        self::assertSame(8, $body['recordProcessing']['rowsProcessed']);
        self::assertEquals(80.0, $body['recordProcessing']['processingCoveragePct']);
        self::assertSame('2026-06-01 10:00:00', $body['recordProcessing']['lastSuccessfulImportAt']);
        self::assertNotEmpty($body['recordProcessing']['exclusionSamples']);

        // Data quality: of what was processed, how much was clean.
        self::assertTrue($body['dataQuality']['supported']);
        self::assertEquals(75.0, $body['dataQuality']['cleanRatePct']); // 6 of 8
        self::assertEquals(12.5, $body['dataQuality']['errorRatePct']); // 1 of 8
        self::assertEquals(12.5, $body['dataQuality']['duplicateRatePct']); // 1 of 8

        // Field completeness: an entirely separate measure from either of the above.
        self::assertTrue($body['fieldCompleteness']['supported']);
        $dataset = collect($body['fieldCompleteness']['datasets'])->firstWhere('dataset', 'job_order');
        self::assertNotNull($dataset);
        self::assertSame(2, $dataset['records']);
        self::assertGreaterThan(0, $dataset['fieldsPresent']);
        self::assertContains('supervisor', $dataset['missingFields'], 'No supervisor column was ever populated in this fixture.');
    }

    public function test_a_stale_source_is_flagged_by_name(): void
    {
        DB::table('hpbrain_data_sources')->insert([
            'id' => 'src-1', 'tenant_id' => self::TENANT, 'source_key' => 'erp.hrms',
            'source_type' => 'database', 'display_name' => 'HRMS', 'is_active' => 1,
            'last_synced_at' => now()->subDays(30)->format('Y-m-d H:i:s'),
            'created_by' => 'test', 'created_date' => now()->format('Y-m-d H:i:s'),
        ]);

        $body = $this->fetch();

        $source = collect($body['freshness']['configuredSources'])->firstWhere('sourceKey', 'erp.hrms');

        self::assertNotNull($source);
        self::assertTrue($source['isStale']);
        self::assertGreaterThanOrEqual(30, $source['daysSinceLastSync']);
    }

    public function test_a_recently_synced_source_is_not_flagged_stale(): void
    {
        DB::table('hpbrain_data_sources')->insert([
            'id' => 'src-2', 'tenant_id' => self::TENANT, 'source_key' => 'erp.hrms',
            'source_type' => 'database', 'display_name' => 'HRMS', 'is_active' => 1,
            'last_synced_at' => now()->subHours(2)->format('Y-m-d H:i:s'),
            'created_by' => 'test', 'created_date' => now()->format('Y-m-d H:i:s'),
        ]);

        $body = $this->fetch();

        $source = collect($body['freshness']['configuredSources'])->firstWhere('sourceKey', 'erp.hrms');

        self::assertFalse($source['isStale']);
    }

    public function test_coverage_for_one_tenant_never_reads_another_tenants_import_jobs_or_sources(): void
    {
        DB::table('hpbrain_import_jobs')->insert([
            'id' => 'job-foreign', 'tenant_id' => '9999', 'import_type' => 'csv', 'entity_type' => 'OperationalRecord',
            'status' => 'completed', 'total_rows' => 500, 'processed_rows' => 500, 'success_count' => 500,
            'started_by' => 'test', 'created_date' => '2026-06-01 09:00:00',
        ]);
        DB::table('hpbrain_data_sources')->insert([
            'id' => 'src-foreign', 'tenant_id' => '9999', 'source_key' => 'foreign.erp',
            'source_type' => 'database', 'display_name' => 'Foreign', 'is_active' => 1,
            'created_by' => 'test', 'created_date' => now()->format('Y-m-d H:i:s'),
        ]);

        $body = $this->fetch();

        self::assertFalse($body['recordProcessing']['supported'], 'No import job of this tenant exists.');
        self::assertSame([], $body['sourceDiscovery']['configuredSources']);
    }

    public function test_the_endpoint_refuses_another_tenants_path(): void
    {
        $this->withHeaders($this->auth())
            ->getJson('/api/v1/operations/9999/coverage')
            ->assertStatus(403)
            ->assertJson(['error' => 'tenant_mismatch']);
    }

    // ---- pipeline -----------------------------------------------------------

    /** @return array<string, array<string, mixed>> stages keyed by stage key */
    private function stages(array $body): array
    {
        return collect($body['pipeline']['stages'])->keyBy('key')->all();
    }

    private function importJob(string $id, string $tenant, array $overrides = []): void
    {
        DB::table('hpbrain_import_jobs')->insert(array_merge([
            'id' => $id, 'tenant_id' => $tenant, 'import_type' => 'csv', 'entity_type' => 'OperationalRecord',
            'status' => 'completed', 'total_rows' => 10, 'processed_rows' => 10, 'success_count' => 10,
            'started_by' => 'test', 'completed_date' => '2026-06-01 10:00:00', 'created_date' => '2026-06-01 09:00:00',
        ], $overrides));
    }

    private function signal(string $tenant): void
    {
        DB::table('hpbrain_signals')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'source' => 'test', 'classification' => 'x',
            'severity' => 'low', 'status' => 'new', 'created_by' => 'test',
            'created_date' => '2026-09-01 00:00:00', 'updated_date' => '2026-09-01 00:00:00',
        ]);
    }

    private function evidenceValue(array $stage, string $label): mixed
    {
        return collect($stage['evidence'])->firstWhere('label', $label)['value'] ?? '__missing__';
    }

    public function test_pipeline_has_the_contracted_stage_order_and_no_percentage_anywhere(): void
    {
        $body = $this->fetch();

        self::assertSame(
            ['source', 'connection', 'mapping', 'import', 'storage', 'intelligence', 'graph', 'api'],
            array_column($body['pipeline']['stages'], 'key'),
        );
        foreach ($body['pipeline']['stages'] as $stage) {
            self::assertContains($stage['status'], ['ok', 'attention', 'broken', 'pending', 'unverified', 'not_configured', 'not_applicable']);
            self::assertNotSame('', $stage['summary']);
        }

        $health = $body['pipeline']['health'];
        self::assertSame(8, $health['totalStages']);
        self::assertNotEmpty($health['basis']);
        self::assertSame(
            8 - $health['notApplicable'] - $health['unverified'] - count(array_filter($body['pipeline']['stages'], fn ($s) => $s['status'] === 'not_configured')),
            $health['countedStages'],
        );

        $keys = [];
        array_walk_recursive($body['pipeline'], function ($v, $k) use (&$keys): void {
            $keys[] = (string) $k;
        });
        foreach ($keys as $k) {
            self::assertStringNotContainsStringIgnoringCase('pct', $k);
        }
        // Existing keys are untouched.
        self::assertArrayHasKey('graphSparsity', $body);
        self::assertArrayHasKey('sourceDiscovery', $body);
    }

    public function test_storage_is_broken_when_jobs_processed_rows_but_no_records_exist(): void
    {
        $this->importJob('job-a', self::TENANT, ['processed_rows' => 42, 'total_rows' => 42, 'success_count' => 42]);

        $storage = $this->stages($this->fetch())['storage'];

        self::assertSame('broken', $storage['status']);
        self::assertStringContainsString('Import jobs report 42 rows processed from dataset or record imports, but no operational records are stored', $storage['summary']);
        self::assertSame(0, $this->evidenceValue($storage, 'operationalRecords'));
    }

    public function test_storage_is_ok_once_records_exist_and_not_configured_with_nothing(): void
    {
        self::assertSame('not_configured', $this->stages($this->fetch())['storage']['status']);

        $this->importJob('job-b', self::TENANT);
        $this->record('job_order');

        self::assertSame('ok', $this->stages($this->fetch())['storage']['status']);
    }

    public function test_signal_imports_are_judged_against_signals_not_operational_records(): void
    {
        // A signal import lands as Signals, never as operational records, so a
        // healthy tenant with only signal imports must not read as 'broken'.
        $this->importJob('job-sig', self::TENANT, ['entity_type' => 'signal', 'processed_rows' => 30, 'total_rows' => 30, 'success_count' => 30]);
        $this->signal(self::TENANT);

        $storage = $this->stages($this->fetch())['storage'];

        self::assertSame('ok', $storage['status']);
        self::assertSame(30, $this->evidenceValue($storage, 'rowsFromSignalImports'));
        self::assertSame(0, $this->evidenceValue($storage, 'rowsFromRecordImports'));
        self::assertSame(0, $this->evidenceValue($storage, 'operationalRecords'));
    }

    public function test_signal_imports_with_no_signals_stored_are_broken(): void
    {
        $this->importJob('job-sig2', self::TENANT, ['entity_type' => 'signal', 'processed_rows' => 30, 'total_rows' => 30, 'success_count' => 30]);

        $storage = $this->stages($this->fetch())['storage'];

        self::assertSame('broken', $storage['status']);
        self::assertStringContainsString('Signal imports report 30 rows processed but no signals are stored', $storage['summary']);
    }

    public function test_an_unmapped_optional_entity_does_not_make_source_attention(): void
    {
        $body = $this->fetch();
        $source = $this->stages($body)['source'];

        self::assertContains('Student', $body['sourceDiscovery']['universalEntities']['unmappedEntities']);
        self::assertSame('ok', $source['status']);
        self::assertSame('Student', $this->evidenceValue($source, 'unmappedOptional'));
        self::assertSame('none', $this->evidenceValue($source, 'unmappedRequired'));
    }

    public function test_a_failing_stage_degrades_to_unverified_without_leaking_its_message(): void
    {
        $graph = Mockery::mock(GraphQueryPort::class);
        $graph->shouldReceive('summary')->andThrow(new \RuntimeException('secret-password@db-host'));
        $graph->shouldReceive('overview')->andThrow(new \RuntimeException('secret-password@db-host'));
        $this->app->instance(GraphQueryPort::class, $graph);

        $body = $this->fetch();
        $stages = $this->stages($body);

        self::assertSame('unverified', $stages['intelligence']['status']);
        self::assertSame(\RuntimeException::class, $this->evidenceValue($stages['intelligence'], 'error'));
        self::assertSame('ok', $stages['api']['status'], 'One failing stage must not take the others down.');
        self::assertStringNotContainsString('secret-password', json_encode($body['pipeline']));
        self::assertGreaterThanOrEqual(1, $body['pipeline']['health']['unverified']);
    }

    public function test_pipeline_never_includes_another_tenants_jobs_records_or_signals(): void
    {
        $this->importJob('job-b1', '9999', ['processed_rows' => 500, 'total_rows' => 500, 'success_count' => 500]);
        $this->importJob('job-b2', '9999', ['status' => 'failed']);
        $this->record('job_order', ['tenant_id' => '9999', 'org_id' => '9999']);
        $this->signal('9999');
        DB::table('hpbrain_kg_graph_outbox')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => '9999', 'kind' => 'node', 'idempotency_key' => md5('b'),
            'status' => 'PENDING', 'created_date' => '2026-06-01 00:00:00',
        ]);

        $stages = $this->stages($this->fetch());

        self::assertSame('not_configured', $stages['import']['status']);
        self::assertSame('not_configured', $stages['storage']['status']);
        self::assertSame(0, $this->evidenceValue($stages['storage'], 'operationalRecords'));
        self::assertSame(0, $this->evidenceValue($stages['storage'], 'rowsProcessedByImportJobs'));
        self::assertSame(0, $this->evidenceValue($stages['intelligence'], 'signals'));
        self::assertSame('not_configured', $stages['intelligence']['status']);
        self::assertSame(0, $this->evidenceValue($stages['graph'], 'outbox.pending'));

        $this->withHeaders($this->auth())
            ->getJson('/api/v1/operations/9999/coverage')
            ->assertStatus(403)
            ->assertJson(['error' => 'tenant_mismatch']);
    }

    public function test_intelligence_reports_where_the_decision_loop_stops(): void
    {
        $this->signal(self::TENANT);

        $intel = $this->stages($this->fetch())['intelligence'];

        self::assertSame('attention', $intel['status']);
        self::assertStringContainsString('stops after: signals', $intel['summary']);
        self::assertSame(1, $this->evidenceValue($intel, 'signals'));
        self::assertSame('unverified', $this->evidenceValue($intel, 'eventConsumption'));
    }
}
