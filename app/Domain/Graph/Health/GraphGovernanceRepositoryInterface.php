<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

/**
 * Persistence contract for graph health governance proposals,
 * entity version history, and immutable audit trails.
 */
interface GraphGovernanceRepositoryInterface
{
    /** @param array<string, mixed> $proposal */
    public function saveProposal(array $proposal): void;

    /** @return array<string, mixed>|null */
    public function findProposal(string $proposalId): ?array;

    /** @return array<int, array<string, mixed>> */
    public function listProposals(?string $status = null, ?string $tenantId = null): array;

    /** @param array<string, mixed> $versionRecord */
    public function appendVersion(array $versionRecord): void;

    /** @return array<int, array<string, mixed>> */
    public function getVersionHistory(string $entityKey, ?string $tenantId = null): array;

    /** @param array<string, mixed> $auditRecord */
    public function appendAudit(array $auditRecord): void;

    /** @return array<int, array<string, mixed>> */
    public function getAuditTrail(?string $tenantId = null): array;
}
