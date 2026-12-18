<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\Enrichment\GraphEnrichmentEngine;
use App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService;
use App\Domain\Graph\Enrichment\QuarantineRepository;
use ReflectionProperty;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

final class GraphEnrichmentRuntimeDiTest extends TestCase
{
    use BuildsBrainSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
    }

    public function test_container_resolves_enrichment_engine_with_quarantine_repository(): void
    {
        $engine = app(GraphEnrichmentEngine::class);
        $this->assertInstanceOf(GraphEnrichmentEngine::class, $engine);

        $prop = new ReflectionProperty($engine, 'quarantineRepository');
        $this->assertInstanceOf(QuarantineRepository::class, $prop->getValue($engine));
    }

    public function test_container_resolves_enrichment_pipeline_service(): void
    {
        $service = app(GraphEnrichmentPipelineService::class);
        $this->assertInstanceOf(GraphEnrichmentPipelineService::class, $service);
    }
}
