<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\Enrichment\GraphEnrichmentEngine;
use App\Domain\Graph\Enrichment\GraphEnrichmentOutboxAdapter;
use App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService;
use App\Domain\Graph\Sync\GraphOutbox;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

final class GraphEnrichmentPipelineIntegrationTest extends TestCase
{
    use BuildsBrainSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
    }

    public function test_k12_connector_document_and_activity_pipelines_enrich_outbox(): void
    {
        $service = $this->makeService();

        $conn = $service->process('connector', [
            'source_id' => 'k12-sis',
            'records' => [
                ['type' => 'school', 'id' => 'sch-1', 'name' => 'Oakridge High'],
                [
                    'type' => 'pupil',
                    'id' => 'stu-1',
                    'name' => 'Aarav',
                    'relationships' => [['type' => 'attends', 'target_type' => 'school', 'target_id' => 'sch-1']],
                ],
            ],
        ], 'tenant-k12', 'K-12', 'k12-sis-batch-1');

        $doc = $service->process('document', [
            'document_id' => 'doc-k12-1',
            'document_type' => 'curriculum',
            'title' => 'STEM Curriculum 2026',
            'content' => 'Mathematics and Science standards.',
        ], 'tenant-k12', 'K-12', 'doc-k12-1');

        $act = $service->process('system_activity', [
            'activity_id' => 'act-k12-1',
            'event' => 'attendance_drop',
            'events' => [
                ['entity_type' => 'Signal', 'entity_id' => 'sig-k12-1', 'entity_name' => 'Low Attendance'],
            ],
        ], 'tenant-k12', 'K-12', 'act-k12-1');

        $this->assertNotNull($conn);
        $this->assertNotNull($doc);
        $this->assertNotNull($act);
        // 4, not 5: 'doc-k12-1' has no summary/tags/author and empty
        // completeness beyond the always-injected domain_context — it
        // scores below GraphEnrichmentEngine::REVIEW_CONFIDENCE_THRESHOLD
        // and is now correctly quarantined for review (quarantineRepository
        // is null in makeService() below, so quarantining just skips the
        // outbox write here, no DB write attempted) rather than silently
        // auto-accepted. This is the intended Self-Evolving KG behavior
        // change, not a regression.
        $this->assertSame(4, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-k12')->count());
    }

    public function test_g2g_pipelines_enrich_outbox_with_tenant_isolation(): void
    {
        $service = $this->makeService();

        $service->process('connector', [
            'source_id' => 'g2g-dir',
            'records' => [
                ['type' => 'agency', 'id' => 'ag-1', 'name' => 'Ministry of Education'],
            ],
        ], 'tenant-g2g', 'G2G', 'g2g-dir-1');

        $service->process('document', [
            'document_id' => 'reg-1',
            'document_type' => 'regulation',
            'title' => 'Data Sharing Mandate',
            'mentions' => [
                ['type' => 'initiative', 'id' => 'init-1', 'name' => 'Open Data'],
            ],
        ], 'tenant-g2g', 'G2G', 'reg-1');

        $service->process('system_activity', [
            'activity_id' => 'act-g2g-1',
            'event' => 'compliance_check',
            'events' => [
                ['entity_type' => 'Evidence', 'entity_id' => 'ev-g2g-1', 'entity_name' => 'Audit Passed'],
            ],
        ], 'tenant-g2g', 'G2G', 'act-g2g-1');

        // 2, not 4: 'reg-1' (the regulation document itself) AND its
        // 'init-1' mention both have no attributes beyond domain_context
        // and no non-fallback evidence, so both now score below the
        // review threshold and are quarantined instead of auto-accepted —
        // same intended behavior change as the K12 test above.
        $this->assertSame(2, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-g2g')->count());
        $this->assertSame(0, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-k12')->count());
    }

    public function test_eb_pipelines_and_unchanged_payload_deduplication(): void
    {
        $service = $this->makeService();

        $payload = [
            'source_id' => 'eb-erp',
            'records' => [
                ['type' => 'enterprise', 'id' => 'ent-1', 'name' => 'Acme Corp'],
            ],
        ];

        $first = $service->process('connector', $payload, 'tenant-eb', 'EB', 'eb-erp-1');
        $duplicate = $service->process('connector', $payload, 'tenant-eb', 'EB', 'eb-erp-1');

        $this->assertNotNull($first);
        $this->assertFalse($first['deduped']);
        // A retried/identical payload now returns {deduped: true, ...}
        // instead of null — the Self-Evolving KG ingestion fix needed a
        // caller (the new cross-product ingest endpoint) to be able to
        // tell "nothing to do" (empty payload, still null) from "already
        // done" (this), which plain null couldn't distinguish. No existing
        // caller branched on null specifically meaning "deduped" before
        // this change, so this is a safe, additive contract change.
        $this->assertNotNull($duplicate);
        $this->assertTrue($duplicate['deduped']);
        $this->assertNull($duplicate['enrichment']);

        $service->process('document', [
            'document_id' => 'sop-1',
            'document_type' => 'sop',
            'title' => 'Incident Response SOP',
        ], 'tenant-eb', 'EB', 'sop-1');

        $service->process('system_activity', [
            'activity_id' => 'act-eb-1',
            'event' => 'kpi_alert',
            'events' => [
                ['entity_type' => 'kpi', 'entity_id' => 'kpi-1', 'entity_name' => 'Q4 ARR'],
            ],
        ], 'tenant-eb', 'EB', 'act-eb-1');

        // 2, not 3: 'sop-1' has no content/summary/tags/author at all, so
        // it now scores below the review threshold and is quarantined
        // instead of auto-accepted — same intended behavior change.
        $this->assertSame(2, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-eb')->count());
    }

    private function makeService(): GraphEnrichmentPipelineService
    {
        return new GraphEnrichmentPipelineService(
            new GraphEnrichmentEngine(),
            new GraphEnrichmentOutboxAdapter(new GraphOutbox()),
        );
    }
}
