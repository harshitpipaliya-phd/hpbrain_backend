<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Findings;

use InvalidArgumentException;

/**
 * EB's own copy of the Finding value object — same invariants as K-12's and
 * G2G's. `tenantScope['tenant_id']` is EB's own real tenant column name
 * (not `sub_institute_id`), kept as-is rather than renamed for false
 * cross-product uniformity.
 */
final class Finding
{
    public function __construct(
        public readonly string $id,
        public readonly bool $persisted,
        public readonly array $tenantScope,
        public readonly string $findingType,
        public readonly string $claimKind,
        public readonly string $classification,
        public readonly array $classificationBasis,
        public readonly string $statement,
        public readonly ?float $confidence,
        public readonly array $confidenceBasis,
        public readonly array $evidence,
        public readonly array $graphPaths,
        public readonly array $sourceRef,
        public readonly string $detectedAt,
        public readonly array $review,
        public readonly array $limitations,
        public readonly bool $assertsCausation,
        public readonly string $explanation,
        public readonly ?string $rootCauseFamily = null,
    ) {
        $this->assertValid();
    }

    private function assertValid(): void
    {
        if (! in_array($this->classification, FindingVocabulary::CLASSIFICATIONS, true)) {
            throw new InvalidArgumentException("Finding: unknown classification \"{$this->classification}\".");
        }

        if (! in_array($this->claimKind, FindingVocabulary::CLAIM_KINDS, true)) {
            throw new InvalidArgumentException("Finding: unknown claim_kind \"{$this->claimKind}\".");
        }

        $tenant = $this->tenantScope['tenant_id'] ?? null;
        if ($tenant === null || $tenant === '') {
            throw new InvalidArgumentException('Finding: tenant_scope.tenant_id is required.');
        }

        if ($this->evidence === []) {
            throw new InvalidArgumentException("Finding {$this->id}: a finding without evidence is an opinion.");
        }

        if ($this->limitations === []) {
            throw new InvalidArgumentException("Finding {$this->id}: limitations must not be empty.");
        }

        if ($this->claimKind === FindingVocabulary::FORECAST) {
            if ($this->classification !== FindingVocabulary::PREDICTION) {
                throw new InvalidArgumentException("Finding {$this->id}: claim_kind=forecast must classify as PREDICTION.");
            }
            if ($this->assertsCausation) {
                throw new InvalidArgumentException("Finding {$this->id}: a PREDICTION must never assert causation.");
            }
        }

        if ($this->claimKind === FindingVocabulary::EXPLANATORY_INFERENCE && $this->classification === FindingVocabulary::VALIDATED_FACT) {
            throw new InvalidArgumentException("Finding {$this->id}: an explanatory_inference claim can never classify as VALIDATED_FACT.");
        }

        if ($this->confidence !== null && ($this->confidence < 0.0 || $this->confidence > 1.0)) {
            throw new InvalidArgumentException("Finding {$this->id}: confidence must be between 0 and 1.");
        }

        if (! in_array($this->review['status'] ?? null, FindingVocabulary::REVIEW_STATUSES, true)) {
            throw new InvalidArgumentException("Finding {$this->id}: unknown review.status.");
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'persisted' => $this->persisted,
            'tenant_scope' => $this->tenantScope,
            'finding_type' => $this->findingType,
            'claim_kind' => $this->claimKind,
            'classification' => $this->classification,
            'classification_basis' => $this->classificationBasis,
            'statement' => $this->statement,
            'confidence' => $this->confidence,
            'confidence_basis' => $this->confidenceBasis,
            'evidence' => $this->evidence,
            'graph_paths' => $this->graphPaths,
            'source_ref' => $this->sourceRef,
            'detected_at' => $this->detectedAt,
            'review' => $this->review,
            'limitations' => $this->limitations,
            'asserts_causation' => $this->assertsCausation,
            'explanation' => $this->explanation,
            'root_cause_family' => $this->rootCauseFamily,
        ];
    }
}
