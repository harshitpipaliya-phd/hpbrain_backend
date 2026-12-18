<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Ai\AiProvider;
use App\Domain\Ai\AiRequest;
use App\Domain\Ai\AiResponse;
use App\Domain\GraphRag\Evaluation\GraphRagEvaluationCaseResult;
use App\Domain\GraphRag\Evaluation\GraphRagEvaluationDataset;
use App\Domain\GraphRag\Evaluation\GraphRagEvaluationResult;
use App\Domain\GraphRag\Evaluation\GraphRagEvaluationService;
use Illuminate\Console\Command;

/**
 * Evaluation & Integration layer, Enterprise Brain — runs
 * `GraphRagEvaluationDataset::cases()` through the real
 * `EvidenceOrchestrator`/citation pipeline (`GraphRagEvaluationService`),
 * prints the per-case and aggregate scores, and writes the full result to
 * `docs/shared-graph-rag/EVALUATION_BASELINE.md`.
 *
 * A DIFFERENT, NARROWER HARNESS THAN `ai:eval-rag`. `RagEvaluationCommand`
 * (`App\Services\EvaluationService`) targets `RetrievalService`/`AiGateway`
 * directly, bypassing the Evidence Contract entirely — it is not modified or
 * extended by this initiative, and this command does not replace it. The two
 * coexist, same as this codebase's pre-existing `EvaluationRunner` (general
 * AI capabilities) coexists with both.
 *
 * DETERMINISTIC, NO LIVE MODEL CALL. Binds the same echo-back fake
 * `AiProvider` `EbOrganizationalQueryEndToEndTest` uses before running the
 * dataset — see `GraphRagEvaluationService`'s own docblock for exactly what
 * that does and does not prove.
 */
final class GraphRagEvaluateCommand extends Command
{
    protected $signature = 'graphrag:evaluate {tenantId}';

    protected $description = 'Run the versioned GraphRAG evaluation dataset against the real Evidence Contract pipeline and write EVALUATION_BASELINE.md';

    public function handle(): int
    {
        $tenantId = (string) $this->argument('tenantId');

        $this->info('GraphRAG Evaluation — dataset v'.GraphRagEvaluationDataset::DATASET_VERSION.' — tenant '.$tenantId);

        config(['brain.ai.provider' => 'test-provider']);
        $this->laravel->instance(AiProvider::class, $this->fakeProvider());

        GraphRagEvaluationDataset::seedFixtures($tenantId);
        $this->info('Fixtures seeded.');

        /** @var GraphRagEvaluationService $service */
        $service = $this->laravel->make(GraphRagEvaluationService::class);
        $result = $service->run($tenantId);

        $this->printTable($result);
        $this->printAggregate($result);

        $path = $this->writeBaselineDoc($tenantId, $result);
        $this->info('Baseline written to '.$path);

        return self::SUCCESS;
    }

    /**
     * Echoes back every evidence id shown to it in `[type id]` bracket
     * notation — the exact device `EbOrganizationalQueryEndToEndTest::
     * withModel()` uses, so citation validation is exercised deterministically
     * without a real model call.
     */
    private function fakeProvider(): AiProvider
    {
        return new class implements AiProvider
        {
            public function complete(AiRequest $request): AiResponse
            {
                preg_match_all('/\[\S+ ([^\]]+)\]/', $request->userPrompt, $matches);
                $evidenceRefs = array_values(array_unique($matches[1] ?? []));

                return new AiResponse(
                    content: (string) json_encode(['answer' => 'grounded evaluation-harness answer', 'evidenceRefs' => $evidenceRefs]),
                    model: 'graphrag-eval-fake-model',
                );
            }
        };
    }

    private function printTable(GraphRagEvaluationResult $result): void
    {
        $rows = array_map(static function (GraphRagEvaluationCaseResult $c): array {
            return [
                $c->caseId,
                $c->caseType,
                $c->retrievalRelevancePassed ? 'PASS' : 'FAIL',
                $c->citationValidityPassed ? 'PASS' : 'FAIL',
                $c->workflowSuccessPassed ? 'PASS' : 'FAIL',
                $c->overallPassed() ? 'PASS' : 'FAIL',
                $c->expectedAnswerStatus.' / '.$c->actualAnswerStatus,
                $c->error ?? '',
            ];
        }, $result->caseResults);

        $this->table(
            ['Case', 'Type', 'Retrieval', 'Citation', 'Workflow', 'Overall', 'expected/actual status', 'error'],
            $rows,
        );
    }

    private function printAggregate(GraphRagEvaluationResult $result): void
    {
        $this->table(['Metric', 'Score'], [
            ['Total cases', (string) $result->totalCases()],
            ['Passed cases', (string) $result->passedCases()],
            ['Retrieval relevance pass rate', $result->retrievalRelevancePassRate().'%'],
            ['Citation validity pass rate', $result->citationValidityPassRate().'%'],
            ['Workflow success pass rate', $result->workflowSuccessPassRate().'%'],
            ['Overall pass rate', $result->overallPassRate().'%'],
        ]);
    }

    private function writeBaselineDoc(string $tenantId, GraphRagEvaluationResult $result): string
    {
        $path = base_path('docs/shared-graph-rag/EVALUATION_BASELINE.md');

        $lines = [];
        $lines[] = '# GraphRAG Evaluation Baseline';
        $lines[] = '';
        $lines[] = 'Generated by `php artisan graphrag:evaluate '.$tenantId.'` against dataset version `'
            .$result->datasetVersion.'` (`App\\Domain\\GraphRag\\Evaluation\\GraphRagEvaluationDataset`).';
        $lines[] = '';
        $lines[] = 'No live AI provider was called to produce these numbers — see '
            .'`GraphRagEvaluationService`\'s own docblock and `EVALUATION_INTEGRATION_REPORT.md`\'s '
            .'"what is NOT claimed" section.';
        $lines[] = '';
        $lines[] = '## Aggregate scores';
        $lines[] = '';
        $lines[] = '| Metric | Score |';
        $lines[] = '|---|---|';
        $lines[] = '| Total cases | '.$result->totalCases().' |';
        $lines[] = '| Passed cases | '.$result->passedCases().' |';
        $lines[] = '| Retrieval relevance pass rate | '.$result->retrievalRelevancePassRate().'% |';
        $lines[] = '| Citation validity pass rate | '.$result->citationValidityPassRate().'% |';
        $lines[] = '| Workflow success pass rate | '.$result->workflowSuccessPassRate().'% |';
        $lines[] = '| **Overall pass rate** | **'.$result->overallPassRate().'%** |';
        $lines[] = '';
        $lines[] = '## Per-case results';
        $lines[] = '';
        $lines[] = '| Case | Type | Workflow category | Retrieval | Citation | Workflow | Overall | Expected status | Actual status | Error |';
        $lines[] = '|---|---|---|---|---|---|---|---|---|---|';

        foreach ($result->caseResults as $c) {
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s | %s | %s | %s | %s | %s |',
                $c->caseId,
                $c->caseType,
                $c->workflowCategory,
                $c->retrievalRelevancePassed ? 'PASS' : 'FAIL',
                $c->citationValidityPassed ? 'PASS' : 'FAIL',
                $c->workflowSuccessPassed ? 'PASS' : 'FAIL',
                $c->overallPassed() ? 'PASS' : 'FAIL',
                $c->expectedAnswerStatus,
                $c->actualAnswerStatus,
                $c->error ?? '',
            );
        }

        $lines[] = '';
        $lines[] = '## Proposed acceptance thresholds (pending team sign-off)';
        $lines[] = '';
        $lines[] = 'Not yet agreed with the team — proposed here as a starting point for discussion, not a';
        $lines[] = 'merged policy or a CI gate:';
        $lines[] = '';
        $lines[] = '- Retrieval relevance pass rate: **>= 90%**';
        $lines[] = '- Citation validity pass rate: **>= 100%** (a fabricated citation surviving into `sources[]` is a';
        $lines[] = '  correctness bug, not a tunable quality target — see `EvidenceCitationBuilder`\'s own docblock).';
        $lines[] = '- Workflow success pass rate: **>= 90%**';
        $lines[] = '- Overall pass rate: **>= 90%**';
        $lines[] = '';
        $lines[] = 'These numbers are a proposal only. They have not been reviewed or approved by the team that';
        $lines[] = 'owns this product, and nothing in CI currently enforces them.';
        $lines[] = '';

        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }
}
