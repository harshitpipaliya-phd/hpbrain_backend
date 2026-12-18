<?php

declare(strict_types=1);

namespace App\Domain\GraphRag\Evaluation;

/**
 * The aggregate outcome of one `GraphRagEvaluationService::run()` — the
 * dataset version it ran, every case's own result, and the three per-
 * dimension pass rates plus the combined overall rate `graphrag:evaluate`
 * prints and writes to `docs/shared-graph-rag/EVALUATION_BASELINE.md`.
 */
final class GraphRagEvaluationResult
{
    /** @param  array<int, GraphRagEvaluationCaseResult>  $caseResults */
    public function __construct(
        public readonly string $datasetVersion,
        public readonly array $caseResults,
    ) {
    }

    public function totalCases(): int
    {
        return count($this->caseResults);
    }

    public function passedCases(): int
    {
        return count(array_filter($this->caseResults, static fn (GraphRagEvaluationCaseResult $c): bool => $c->overallPassed()));
    }

    public function retrievalRelevancePassRate(): float
    {
        return $this->rate(static fn (GraphRagEvaluationCaseResult $c): bool => $c->retrievalRelevancePassed);
    }

    public function citationValidityPassRate(): float
    {
        return $this->rate(static fn (GraphRagEvaluationCaseResult $c): bool => $c->citationValidityPassed);
    }

    public function workflowSuccessPassRate(): float
    {
        return $this->rate(static fn (GraphRagEvaluationCaseResult $c): bool => $c->workflowSuccessPassed);
    }

    public function overallPassRate(): float
    {
        return $this->rate(static fn (GraphRagEvaluationCaseResult $c): bool => $c->overallPassed());
    }

    /** @param  callable(GraphRagEvaluationCaseResult): bool  $predicate */
    private function rate(callable $predicate): float
    {
        if ($this->caseResults === []) {
            return 0.0;
        }

        return round((count(array_filter($this->caseResults, $predicate)) / count($this->caseResults)) * 100, 1);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'datasetVersion' => $this->datasetVersion,
            'totalCases' => $this->totalCases(),
            'passedCases' => $this->passedCases(),
            'retrievalRelevancePassRate' => $this->retrievalRelevancePassRate(),
            'citationValidityPassRate' => $this->citationValidityPassRate(),
            'workflowSuccessPassRate' => $this->workflowSuccessPassRate(),
            'overallPassRate' => $this->overallPassRate(),
            'cases' => array_map(static fn (GraphRagEvaluationCaseResult $c): array => $c->toArray(), $this->caseResults),
        ];
    }
}
