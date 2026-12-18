<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\Enrichment\GraphEnrichmentEngine;
use App\Domain\Graph\Enrichment\GraphEnrichmentOutboxAdapter;
use App\Domain\Graph\Sync\GraphOutbox;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

final class GraphEnrichmentOutboxTest extends TestCase
{
    use BuildsBrainSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
    }

    public function test_persists_new_entities_relationships_and_provenance_to_graph_outbox(): void
    {
        $engine = new GraphEnrichmentEngine();
        $adapter = new GraphEnrichmentOutboxAdapter(new GraphOutbox());

        $result = $engine->enrich('connector', [
            'source_id' => 'sis-1',
            'source_name' => 'PowerSchool',
            'records' => [
                [
                    'type' => 'school',
                    'id' => 'sch-1',
                    'name' => 'Lincoln High',
                    'attributes' => ['code' => 'LHS-1'],
                ],
                [
                    'type' => 'pupil',
                    'id' => 'stu-1',
                    'name' => 'Maya Lin',
                    'attributes' => ['enrolment_number' => 'ENR-1'],
                    'relationships' => [
                        [
                            'type' => 'attends',
                            'target_type' => 'school',
                            'target_id' => 'sch-1',
                        ],
                    ],
                ],
            ],
        ], 'tenant-k12', 'K-12');

        $summary = $adapter->persist($result);

        $this->assertSame(2, $summary['nodes_enqueued']);
        $this->assertSame(1, $summary['relationships_enqueued']);
        $this->assertSame(3, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-k12')->count());

        $studentRow = DB::table('hpbrain_kg_graph_outbox')
            ->where('tenant_id', 'tenant-k12')
            ->where('entity_id', 'stu-1')
            ->first();

        $this->assertNotNull($studentRow);
        $props = json_decode((string) $studentRow->properties, true);
        $this->assertSame('Maya Lin', $props['name']);
        $this->assertSame('K-12', $props['domain_context']);
        $this->assertNotEmpty($props['provenance']);
        $this->assertGreaterThanOrEqual(0.85, $props['confidence']);
    }

    public function test_idempotent_retries_and_updates_do_not_duplicate_outbox_rows(): void
    {
        $engine = new GraphEnrichmentEngine();
        $adapter = new GraphEnrichmentOutboxAdapter(new GraphOutbox());

        $result = $engine->enrich('connector', [
            'source_id' => 'erp-1',
            'records' => [
                [
                    'type' => 'enterprise',
                    'id' => 'org-1',
                    'name' => 'Acme Corp',
                    'attributes' => ['code' => 'ACME'],
                ],
            ],
        ], 'tenant-eb', 'EB');

        $adapter->persist($result);
        // Retry same delta
        $adapter->persist($result);

        $this->assertSame(1, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-eb')->count());

        // Incremental update to existing entity
        $updateResult = $engine->enrich('connector', [
            'source_id' => 'crm-1',
            'records' => [
                [
                    'type' => 'enterprise',
                    'id' => 'org-1',
                    'name' => 'Acme Corp',
                    'attributes' => ['region' => 'EMEA'],
                ],
            ],
        ], 'tenant-eb', 'EB');

        $adapter->persist($updateResult);
        $this->assertSame(1, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-eb')->count());

        $row = DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-eb')->first();
        $props = json_decode((string) $row->properties, true);
        $this->assertSame('EMEA', $props['attributes']['region']);
        $this->assertCount(2, $props['provenance']);
    }

    public function test_tenant_isolation_and_rejected_records_not_persisted(): void
    {
        $engine = new GraphEnrichmentEngine();
        $adapter = new GraphEnrichmentOutboxAdapter(new GraphOutbox());

        $badResult = $engine->enrich('connector', [
            'source_id' => 'bad',
            'records' => [
                ['type' => 'UnknownLabel', 'id' => 'x-1', 'name' => 'Bad'],
            ],
        ], 'tenant-a', 'K-12');

        $summary = $adapter->persist($badResult);
        $this->assertSame(0, $summary['nodes_enqueued']);
        $this->assertSame(0, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-a')->count());
    }
}
