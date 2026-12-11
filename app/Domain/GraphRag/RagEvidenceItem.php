<?php

declare(strict_types=1);

namespace App\Domain\GraphRag;

/**
 * Shared Evidence Contract (master prompt Phase 6) — Enterprise Brain's copy.
 * Hand-copied into K-12 (next_lms_erp) and G2G (hp_erp) with the same field
 * shape; no shared package, no network boundary, following the precedent
 * next_lms_erp's own docs/context-graph/CONTEXT_LAYER_DESIGN.md already set
 * for ContextAssemblyContract.
 *
 * NOT named EvidenceItem: next_lms_erp already has a differently-shaped
 * App\Domain\AI\Evidence\EvidenceItem (agentic Signal/Case/Recommendation
 * observations). "Rag" marks this as the Phase 6 grounding/citation
 * contract specifically, never that one.
 *
 * Every field an evidence item cannot truthfully populate is null — never a
 * plausible-looking default (see each product's own audit for what is and
 * is not actually available: e.g. sourceVersion stays null almost
 * everywhere, since most source tables here do not version rows).
 *
 * authorizationChecksPerformed is the literal list of permission checks
 * that ran for THIS item. permissionValidationStatus is a short derived
 * summary of that same list and must never claim more than the list shows —
 * a tenant-only check must never read as "fully validated".
 */
final class RagEvidenceItem
{
    public function __construct(
        public readonly string $evidenceId,
        public readonly string $evidenceType,
        public readonly string $productId,
        public readonly string $tenantId,
        public readonly string $sourceType,
        public readonly ?string $sourceId = null,
        public readonly ?string $sourceReference = null,
        public readonly ?string $sourceVersion = null,
        public readonly ?string $sourceTimestamp = null,
        /** @var array<int, string> */
        public readonly array $graphNodeIds = [],
        /** @var array<int, string> */
        public readonly array $graphRelationshipIds = [],
        /** @var array<string, mixed>|null */
        public readonly ?array $graphPath = null,
        public readonly ?string $documentId = null,
        public readonly ?string $documentChunkId = null,
        public readonly ?string $documentReference = null,
        public readonly string $evidenceContent = '',
        public readonly float $relevanceScore = 0.0,
        public readonly string $retrievalMethod = '',
        public readonly string $permissionValidationStatus = 'tenant_scope_checked',
        /** @var array<int, string> */
        public readonly array $authorizationChecksPerformed = ['tenant_scope'],
        /** @var array<string, mixed> */
        public readonly array $provenanceMetadata = [],
    ) {
    }

    /**
     * The identity used for deduplication and conflict detection (corrections
     * #3/#4): document evidence identifies by (documentId, documentChunkId)
     * together, never documentId alone; everything else identifies by its
     * own evidenceId, which is itself derived from the specific graph
     * node/relationship or source row it came from — never a generic
     * per-query or per-label bucket.
     */
    public function identityKey(): string
    {
        if ($this->documentId !== null) {
            return 'document:'.$this->documentId.':'.($this->documentChunkId ?? '');
        }

        return $this->evidenceType.':'.$this->evidenceId;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'evidenceId' => $this->evidenceId,
            'evidenceType' => $this->evidenceType,
            'productId' => $this->productId,
            'tenantId' => $this->tenantId,
            'sourceType' => $this->sourceType,
            'sourceId' => $this->sourceId,
            'sourceReference' => $this->sourceReference,
            'sourceVersion' => $this->sourceVersion,
            'sourceTimestamp' => $this->sourceTimestamp,
            'graphNodeIds' => $this->graphNodeIds,
            'graphRelationshipIds' => $this->graphRelationshipIds,
            'graphPath' => $this->graphPath,
            'documentId' => $this->documentId,
            'documentChunkId' => $this->documentChunkId,
            'documentReference' => $this->documentReference,
            'evidenceContent' => $this->evidenceContent,
            'relevanceScore' => $this->relevanceScore,
            'retrievalMethod' => $this->retrievalMethod,
            'permissionValidationStatus' => $this->permissionValidationStatus,
            'authorizationChecksPerformed' => $this->authorizationChecksPerformed,
            'provenanceMetadata' => $this->provenanceMetadata,
        ];
    }
}
