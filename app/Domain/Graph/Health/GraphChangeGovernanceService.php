<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Manages graph change tracking, version history, immutable audit trails,
 * and approval-based correction workflows.
 */
final class GraphChangeGovernanceService
{
    public function __construct(
        private readonly ?GraphGovernanceRepositoryInterface $repository = null,
        private readonly ?Neo4jGraphCorrectionWriter $writer = null,
    ) {}

    /** @var array<string, array<string, mixed>> */
    private array $proposals = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $versionHistory = [];

    /** @var array<int, array<string, mixed>> */
    private array $auditTrail = [];

    /**
     * Submit a correction recommendation for approval.
     *
     * @param  array<string, mixed>  $recommendation
     * @return array<string, mixed>
     */
    public function propose(array $recommendation, string $proposedBy = 'system'): array
    {
        $id = (string) ($recommendation['id'] ?? ('prop_' . substr(sha1(json_encode($recommendation) ?: ''), 0, 12)));
        $now = (new DateTimeImmutable())->format(DateTimeImmutable::ATOM);

        $proposal = [
            'proposal_id' => $id,
            'status' => 'pending_approval',
            'category' => (string) ($recommendation['category'] ?? 'graph_correction'),
            'action' => (string) ($recommendation['action'] ?? 'update'),
            'product' => (string) ($recommendation['product'] ?? 'default'),
            'target_ids' => $recommendation['target_ids'] ?? [],
            'proposed_patch' => $recommendation['proposed_patch'] ?? [],
            'rationale' => (string) ($recommendation['rationale'] ?? ''),
            'proposed_by' => $proposedBy,
            'proposed_at' => $now,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'applied_at' => null,
        ];

        $this->saveProposal($proposal);
        $this->recordAudit('proposal_created', $id, $proposedBy, [
            'action' => $proposal['action'],
            'product' => $proposal['product'],
        ], (string) ($proposal['tenant_id'] ?? 'default'));

        return $proposal;
    }

    /**
     * Approve a pending correction proposal.
     *
     * @return array<string, mixed>
     */
    public function approve(string $proposalId, string $reviewer, string $comment = ''): array
    {
        $proposal = $this->requireProposal($proposalId);
        if ($proposal['status'] !== 'pending_approval') {
            throw new InvalidArgumentException(sprintf('Proposal %s is not pending approval (current: %s).', $proposalId, $proposal['status']));
        }

        $now = (new DateTimeImmutable())->format(DateTimeImmutable::ATOM);
        $proposal['status'] = 'approved';
        $proposal['reviewed_by'] = $reviewer;
        $proposal['reviewed_at'] = $now;
        $proposal['review_comment'] = $comment;

        $this->saveProposal($proposal);
        $this->recordAudit('proposal_approved', $proposalId, $reviewer, ['comment' => $comment], (string) ($proposal['tenant_id'] ?? 'default'));

        return $proposal;
    }

    /**
     * Reject a pending correction proposal.
     *
     * @return array<string, mixed>
     */
    public function reject(string $proposalId, string $reviewer, string $reason = ''): array
    {
        $proposal = $this->requireProposal($proposalId);
        if ($proposal['status'] !== 'pending_approval') {
            throw new InvalidArgumentException(sprintf('Proposal %s is not pending approval (current: %s).', $proposalId, $proposal['status']));
        }

        $now = (new DateTimeImmutable())->format(DateTimeImmutable::ATOM);
        $proposal['status'] = 'rejected';
        $proposal['reviewed_by'] = $reviewer;
        $proposal['reviewed_at'] = $now;
        $proposal['review_comment'] = $reason;

        $this->saveProposal($proposal);
        $this->recordAudit('proposal_rejected', $proposalId, $reviewer, ['reason' => $reason], (string) ($proposal['tenant_id'] ?? 'default'));

        return $proposal;
    }

    /**
     * Apply an approved proposal, recording a new version snapshot and audit entry.
     *
     * @param  array<string, mixed>  $beforeState
     * @param  array<string, mixed>  $afterState
     * @return array<string, mixed>
     */
    public function applyApproved(
        string $proposalId,
        string $appliedBy,
        array $beforeState = [],
        array $afterState = [],
    ): array {
        $proposal = $this->requireProposal($proposalId);
        if ($proposal['status'] !== 'approved') {
            throw new InvalidArgumentException(sprintf('Proposal %s must be approved before applying (current: %s).', $proposalId, $proposal['status']));
        }

        $now = (new DateTimeImmutable())->format(DateTimeImmutable::ATOM);
        $proposal['status'] = 'applied';
        $proposal['applied_at'] = $now;
        $proposal['applied_by'] = $appliedBy;
        $this->saveProposal($proposal);

        $writeResult = $this->writer?->apply($proposal) ?? ['applied' => false, 'mode' => 'in_memory'];

        $entityKey = implode(',', $proposal['target_ids']) ?: $proposalId;
        $versionNumber = count($this->getVersionHistory($entityKey)) + 1;

        $versionRecord = [
            'version' => $versionNumber,
            'tenant_id' => (string) ($proposal['tenant_id'] ?? 'default'),
            'entity_key' => $entityKey,
            'proposal_id' => $proposalId,
            'before' => $beforeState,
            'after' => $afterState,
            'changed_by' => $appliedBy,
            'changed_at' => $now,
        ];
        if ($this->repository !== null) {
            $this->repository->appendVersion($versionRecord);
        } else {
            $this->versionHistory[$entityKey][] = $versionRecord;
        }

        $this->recordAudit('proposal_applied', $proposalId, $appliedBy, [
            'entity_key' => $entityKey,
            'version' => $versionNumber,
            'write_result' => $writeResult,
        ], (string) ($proposal['tenant_id'] ?? 'default'));

        return [
            'proposal' => $proposal,
            'version' => $versionRecord,
            'write_result' => $writeResult,
        ];
    }

    /**
     * Roll back an applied proposal.
     *
     * @return array<string, mixed>
     */
    public function rollback(string $proposalId, string $actor, string $reason = ''): array
    {
        $proposal = $this->requireProposal($proposalId);
        if ($proposal['status'] !== 'applied') {
            throw new InvalidArgumentException(sprintf('Proposal %s must be applied before rollback (current: %s).', $proposalId, $proposal['status']));
        }

        $rollbackResult = $this->writer?->rollback($proposal) ?? ['rolled_back' => false, 'mode' => 'in_memory'];
        $proposal['status'] = 'rolled_back';
        $this->saveProposal($proposal);

        $this->recordAudit('proposal_rolled_back', $proposalId, $actor, [
            'reason' => $reason,
            'rollback_result' => $rollbackResult,
        ], (string) ($proposal['tenant_id'] ?? 'default'));

        return [
            'proposal' => $proposal,
            'rollback_result' => $rollbackResult,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getProposals(?string $status = null): array
    {
        if ($this->repository !== null) {
            return $this->repository->listProposals($status);
        }

        $all = array_values($this->proposals);
        if ($status === null) {
            return $all;
        }

        return array_values(array_filter(
            $all,
            static fn (array $p): bool => $p['status'] === $status,
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getVersionHistory(string $entityKey): array
    {
        if ($this->repository !== null) {
            return $this->repository->getVersionHistory($entityKey);
        }

        return $this->versionHistory[$entityKey] ?? [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getAuditTrail(): array
    {
        if ($this->repository !== null) {
            return $this->repository->getAuditTrail();
        }

        return $this->auditTrail;
    }

    /**
     * @param  array<string, mixed>  $proposal
     */
    private function saveProposal(array $proposal): void
    {
        if ($this->repository !== null) {
            $this->repository->saveProposal($proposal);
        } else {
            $this->proposals[$proposal['proposal_id']] = $proposal;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requireProposal(string $proposalId): array
    {
        $proposal = $this->repository !== null
            ? $this->repository->findProposal($proposalId)
            : ($this->proposals[$proposalId] ?? null);

        if ($proposal === null) {
            throw new InvalidArgumentException(sprintf('Proposal %s not found.', $proposalId));
        }

        return $proposal;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordAudit(string $event, string $proposalId, string $actor, array $metadata = [], string $tenantId = 'default'): void
    {
        $record = [
            'tenant_id' => $tenantId,
            'event' => $event,
            'proposal_id' => $proposalId,
            'actor' => $actor,
            'metadata' => $metadata,
            'occurred_at' => (new DateTimeImmutable())->format(DateTimeImmutable::ATOM),
        ];

        if ($this->repository !== null) {
            $this->repository->appendAudit($record);
        } else {
            $this->auditTrail[] = $record;
        }
    }
}
