<?php

declare(strict_types=1);

namespace Tests\Feature\GraphRag;

use App\Domain\GraphRag\Evaluation\GraphRagEvaluationDataset;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\BuildsAiIntelligenceSchema;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Evaluation & Integration layer, Enterprise Brain — proves
 * `php artisan graphrag:evaluate` and `php artisan graphrag:benchmark` run
 * successfully end to end, entirely against this suite's own in-memory
 * SQLite schema (`BuildsBrainSchema`/`BuildsAiIntelligenceSchema`) — never
 * against this repo's real, shared, remote MySQL/Neo4j instances (see
 * `phpunit.xml`'s own docblock for why that distinction matters here).
 *
 * This doubles as this initiative's own regression guard: a future change
 * that breaks either command's happy path fails CI here, rather than only
 * being discovered the next time someone runs the command by hand.
 */
final class GraphRagEvaluationAndBenchmarkCommandsTest extends TestCase
{
    use BuildsBrainSchema;
    use BuildsAiIntelligenceSchema;

    private const TENANT = 'tenant-graphrag-command-test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
        $this->buildAiIntelligenceSchema();
    }

    public function test_graphrag_evaluate_runs_end_to_end_and_every_dataset_case_passes(): void
    {
        $exitCode = Artisan::call('graphrag:evaluate', ['tenantId' => self::TENANT]);

        self::assertSame(0, $exitCode, Artisan::output());

        $path = base_path('docs/shared-graph-rag/EVALUATION_BASELINE.md');
        self::assertFileExists($path);

        $doc = (string) file_get_contents($path);
        self::assertStringContainsString('GraphRAG Evaluation Baseline', $doc);
        self::assertStringContainsString(GraphRagEvaluationDataset::DATASET_VERSION, $doc);
        self::assertStringContainsString('Proposed acceptance thresholds (pending team sign-off)', $doc);

        // The harness is fully deterministic (fake AI provider, versioned
        // fixtures): every one of this dataset's cases is expected to pass
        // against the real pipeline. A drop below 100% here means either a
        // real regression in the Evidence Contract, or the dataset/service
        // genuinely needs updating — either way, worth looking at rather
        // than silently tolerating.
        self::assertStringContainsString('**100%**', $doc, 'every dataset case is expected to pass deterministically; see the written baseline for which one did not');
    }

    public function test_graphrag_benchmark_runs_end_to_end_with_a_small_iteration_count(): void
    {
        $exitCode = Artisan::call('graphrag:benchmark', ['tenantId' => self::TENANT, '--iterations' => 3]);

        self::assertSame(0, $exitCode, Artisan::output());

        $path = base_path('docs/shared-graph-rag/BENCHMARK_RESULTS.md');
        self::assertFileExists($path);

        $doc = (string) file_get_contents($path);
        self::assertStringContainsString('GraphRAG Benchmark Results', $doc);
        self::assertStringContainsString('NOT a CI gate', $doc);
        self::assertStringContainsString('EvidenceOrchestrator::build() alone', $doc);
    }
}
