<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\Enrichment\GraphEnrichmentEngine;
use App\Domain\Graph\Enrichment\GraphEnrichmentOutboxAdapter;
use App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService;
use App\Domain\Graph\Sync\GraphOutbox;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Ingestion\IngestionService;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

final class GraphEnrichmentIngestionHookTest extends TestCase
{
    use BuildsBrainSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();

        app()->singleton(GraphEnrichmentPipelineService::class, fn () => new GraphEnrichmentPipelineService(
            new GraphEnrichmentEngine(),
            new GraphEnrichmentOutboxAdapter(new GraphOutbox()),
        ));
    }

    public function test_ingestion_commit_automatically_enriches_outbox_when_success_gt_zero(): void
    {
        $service = app(IngestionService::class);
        $batch = new IngestionBatch(
            tenantId: 'tenant-ing-1',
            sourceKey: 'sis-import',
            sourceType: 'csv_upload',
            syncType: 'incremental_sync',
            rows: [
                ['title' => 'Math Attendance Drop', 'state' => 'open'],
            ],
            fetchedAt: new \DateTimeImmutable(),
        );

        $result = $service->commit('job-101', $batch, ['title' => 'title', 'state' => 'state'], 'actor-1');

        $this->assertSame(1, $result['success']);
        $this->assertCount(1, $result['signal_ids']);

        $signalId = $result['signal_ids'][0];
        $this->assertSame(
            1,
            DB::table('hpbrain_kg_graph_outbox')
                ->where('tenant_id', 'tenant-ing-1')
                ->where('entity_id', $signalId)
                ->count()
        );
    }

    public function test_failed_or_zero_success_ingestion_does_not_trigger_enrichment(): void
    {
        $service = app(IngestionService::class);
        $batch = new IngestionBatch(
            tenantId: 'tenant-ing-2',
            sourceKey: 'sis-import',
            sourceType: 'csv_upload',
            syncType: 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable(),
        );

        $result = $service->commit('job-102', $batch, ['title' => 'title', 'state' => 'state'], 'actor-1');

        $this->assertSame(0, $result['success']);
        $this->assertSame(0, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-ing-2')->where('label', 'Signal')->count());
    }

    public function test_invalid_field_map_throws_and_does_not_trigger_enrichment(): void
    {
        $service = app(IngestionService::class);
        $batch = new IngestionBatch(
            tenantId: 'tenant-ing-3',
            sourceKey: 'sis-import',
            sourceType: 'csv_upload',
            syncType: 'incremental_sync',
            rows: [['foo' => 'bar']],
            fetchedAt: new \DateTimeImmutable(),
        );

        try {
            $service->commit('job-103', $batch, [], 'actor-1');
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            $this->assertSame(0, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-ing-3')->count());
        }
    }
}
