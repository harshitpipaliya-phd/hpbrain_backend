<?php

declare(strict_types=1);

namespace App\Domain\GraphHealth\Evaluation;

/**
 * One dataset case, scored against one real run of
 * `GraphHealthEvaluationService::run()` — the governance lifecycle
 * (`GraphChangeGovernanceService`) and the quality-dashboard pipeline
 * (`GraphHealthDashboardService`), never a reimplementation of either. A
 * case is a SEQUENCE of steps (propose, approve, reject, apply, rollback,
 * or a quality-scan probe), each with its own expected outcome — unlike
 * `GraphRagEvaluationCaseResult`, which scores one independent query.
 * `overallPassed()` requires every step to pass and no unexpected exception.
 */
final class GraphHealthEvaluationCaseResult
{
    /** @param  array<int, array{action: string, expected: string, actual: string, passed: bool}>  $stepResults */
    public function __construct(
        public readonly string $caseId,
        public readonly string $caseType,
        public readonly array $stepResults,
        public readonly ?string $error = null,
    ) {
    }

    public function overallPassed(): bool
    {
        if ($this->error !== null) {
            return false;
        }

        foreach ($this->stepResults as $step) {
            if (! $step['passed']) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'caseId' => $this->caseId,
            'caseType' => $this->caseType,
            'stepResults' => $this->stepResults,
            'error' => $this->error,
            'overallPassed' => $this->overallPassed(),
        ];
    }
}
