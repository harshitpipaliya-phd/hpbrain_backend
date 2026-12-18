<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Events\EventPublisher;
use App\Domain\Events\LoopEvent;
use App\Domain\Graph\Enrichment\GraphEnrichmentEngine;
use App\Domain\Graph\Enrichment\GraphEnrichmentOutboxAdapter;
use App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService;
use App\Domain\Graph\Sync\GraphOutbox;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

final class GraphEnrichmentLegacyHooksTest extends TestCase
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

    public function test_event_publisher_automatically_enriches_k12_g2g_and_eb_to_outbox(): void
    {
        $publisher = app(EventPublisher::class);

        $k12Id = $publisher->emit(
            LoopEvent::OBSERVATION_MADE,
            'tenant-k12',
            'Signal',
            'sig-k12-99',
            'actor-1',
            ['domain_context' => 'K-12', 'name' => 'Attendance Drop'],
        );

        $g2gId = $publisher->emit(
            LoopEvent::EVIDENCE_RECORDED,
            'tenant-g2g',
            'Evidence',
            'ev-g2g-99',
            'actor-2',
            ['domain_context' => 'G2G', 'name' => 'Ministry Audit'],
        );

        $ebId = $publisher->emit(
            LoopEvent::DELIBERATED,
            'tenant-eb',
            'Case',
            'case-eb-99',
            'actor-3',
            ['domain_context' => 'EB', 'name' => 'Revenue Variance'],
        );

        $this->assertNotNull($k12Id);
        $this->assertNotNull($g2gId);
        $this->assertNotNull($ebId);

        $this->assertSame(1, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-k12')->where('entity_id', 'sig-k12-99')->count());
        $this->assertSame(1, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-g2g')->where('entity_id', 'ev-g2g-99')->count());
        $this->assertSame(1, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-eb')->where('entity_id', 'case-eb-99')->count());
    }

    public function test_duplicate_event_emission_does_not_duplicate_enrichment(): void
    {
        $publisher = app(EventPublisher::class);

        $first = $publisher->emit(
            LoopEvent::OBSERVATION_MADE,
            'tenant-k12',
            'Signal',
            'sig-dup-1',
            'actor-1',
            ['domain_context' => 'K-12', 'name' => 'Dup Signal'],
        );

        $second = $publisher->emit(
            LoopEvent::OBSERVATION_MADE,
            'tenant-k12',
            'Signal',
            'sig-dup-1',
            'actor-1',
            ['domain_context' => 'K-12', 'name' => 'Dup Signal'],
        );

        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertSame(1, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-k12')->where('entity_id', 'sig-dup-1')->count());
    }
}
