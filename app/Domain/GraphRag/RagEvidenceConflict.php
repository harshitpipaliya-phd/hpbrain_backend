<?php

declare(strict_types=1);

namespace App\Domain\GraphRag;

/**
 * Two or more RagEvidenceItems that genuinely disagree (correction #4's
 * conservative rule — see EvidenceOrchestrator::detectConflicts()): same
 * subject, same dimension, no legitimate temporal/version explanation for
 * the difference. $values is raw and keyed by evidenceId — never merged or
 * averaged, so the disagreement itself is preserved for the generation
 * layer to state, not silently resolved.
 */
final class RagEvidenceConflict
{
    public function __construct(
        public readonly string $conflictId,
        public readonly string $subjectKey,
        /** @var array<int, string> */
        public readonly array $conflictingEvidenceIds,
        public readonly string $conflictDimension,
        /** @var array<string, mixed> evidenceId => raw value */
        public readonly array $values,
        public readonly string $detectedBy,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'conflictId' => $this->conflictId,
            'subjectKey' => $this->subjectKey,
            'conflictingEvidenceIds' => $this->conflictingEvidenceIds,
            'conflictDimension' => $this->conflictDimension,
            'values' => $this->values,
            'detectedBy' => $this->detectedBy,
        ];
    }
}
