<?php

declare(strict_types=1);

namespace App\Domain\GraphRag\Evaluation;

/**
 * One dataset case, scored against one real run of the Shared Evidence
 * Contract pipeline (`GraphRagEvaluationService::run()`). Three independent
 * checks, matching the Evaluation & Integration brief exactly:
 *
 *   - retrieval relevance: every id the case declared in `expectedEvidenceIds`
 *     is actually present in `RagEvidenceResult::evidenceIds()`.
 *   - evidence grounding / citation validity: nothing the model cited was
 *     ungrounded (always true by `GroundedClaims`' own construction — kept
 *     here as a real, re-checked invariant rather than assumed), and nothing
 *     genuinely grounded was wrongly dropped.
 *   - workflow success: the pipeline's actual `answerStatus` equals the
 *     case's `expectedAnswerStatus`.
 *
 * `overallPassed()` requires all three, and no unexpected exception.
 */
final class GraphRagEvaluationCaseResult
{
    /**
     * @param  array<int, string>  $missingEvidenceIds  expected ids never found in the real retrieval
     * @param  array<int, string>  $fabricatedRefsRejected  claimed refs the model cited that were correctly dropped as ungrounded
     * @param  array<int, string>  $actualEvidenceIds  every id RagEvidenceResult::evidenceIds() actually returned
     */
    public function __construct(
        public readonly string $caseId,
        public readonly string $caseType,
        public readonly string $workflowCategory,
        public readonly bool $retrievalRelevancePassed,
        public readonly array $missingEvidenceIds,
        public readonly bool $citationValidityPassed,
        public readonly array $fabricatedRefsRejected,
        public readonly bool $workflowSuccessPassed,
        public readonly string $expectedAnswerStatus,
        public readonly string $actualAnswerStatus,
        public readonly array $actualEvidenceIds,
        public readonly ?string $error = null,
    ) {
    }

    public function overallPassed(): bool
    {
        return $this->error === null
            && $this->retrievalRelevancePassed
            && $this->citationValidityPassed
            && $this->workflowSuccessPassed;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'caseId' => $this->caseId,
            'caseType' => $this->caseType,
            'workflowCategory' => $this->workflowCategory,
            'retrievalRelevancePassed' => $this->retrievalRelevancePassed,
            'missingEvidenceIds' => $this->missingEvidenceIds,
            'citationValidityPassed' => $this->citationValidityPassed,
            'fabricatedRefsRejected' => $this->fabricatedRefsRejected,
            'workflowSuccessPassed' => $this->workflowSuccessPassed,
            'expectedAnswerStatus' => $this->expectedAnswerStatus,
            'actualAnswerStatus' => $this->actualAnswerStatus,
            'actualEvidenceIds' => $this->actualEvidenceIds,
            'error' => $this->error,
            'overallPassed' => $this->overallPassed(),
        ];
    }
}
