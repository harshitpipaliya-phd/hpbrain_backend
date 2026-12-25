<?php

declare(strict_types=1);

namespace App\Domain\GraphHealth\Evaluation;

/**
 * The aggregate outcome of one `GraphHealthEvaluationService::run()` — the
 * dataset version it ran, every case's own result, and the overall and
 * per-caseType pass rates `graph-health:evaluate` prints and writes to
 * `docs/graph-health/EVALUATION_BASELINE.md`.
 */
final class GraphHealthEvaluationResult
{
    /** @param  array<int, GraphHealthEvaluationCaseResult>  $caseResults */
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
        return count(array_filter($this->caseResults, static fn (GraphHealthEvaluationCaseResult $c): bool => $c->overallPassed()));
    }

    public function overallPassRate(): float
    {
        return $this->rate($this->caseResults);
    }

    public function passRateFor(string $caseType): float
    {
        return $this->rate(array_values(array_filter(
            $this->caseResults,
            static fn (GraphHealthEvaluationCaseResult $c): bool => $c->caseType === $caseType,
        )));
    }

    /** @return array<int, string> */
    public function caseTypes(): array
    {
        return array_values(array_unique(array_map(
            static fn (GraphHealthEvaluationCaseResult $c): string => $c->caseType,
            $this->caseResults,
        )));
    }

    /** @param  array<int, GraphHealthEvaluationCaseResult>  $cases */
    private function rate(array $cases): float
    {
        if ($cases === []) {
            return 0.0;
        }

        return round((count(array_filter($cases, static fn (GraphHealthEvaluationCaseResult $c): bool => $c->overallPassed())) / count($cases)) * 100, 1);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $perCaseType = [];
        foreach ($this->caseTypes() as $caseType) {
            $perCaseType[$caseType] = $this->passRateFor($caseType);
        }

        return [
            'datasetVersion' => $this->datasetVersion,
            'totalCases' => $this->totalCases(),
            'passedCases' => $this->passedCases(),
            'overallPassRate' => $this->overallPassRate(),
            'passRateByCaseType' => $perCaseType,
            'cases' => array_map(static fn (GraphHealthEvaluationCaseResult $c): array => $c->toArray(), $this->caseResults),
        ];
    }
}
