<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Findings\Sources;

/**
 * EB's own FindingSource contract. A draft returned here IS a SufficiencyCheck
 * `$caseFrame` (what_changed, who_is_affected, when_did_it_start,
 * how_large_is_the_gap, what_evidence_supports_it, what_would_falsify_it,
 * what_is_the_root_cause_family), plus the Finding-specific fields
 * (tenant_scope, finding_type, claim_kind, confidence(_basis), evidence,
 * graph_paths, source_ref, review, limitations). A source never decides its
 * own classification or sufficiency.
 */
interface FindingSource
{
    public function key(): string;

    /** @return array{available: bool, reason: ?string, drafts: array<int, array<string, mixed>>} */
    public function fetch(array $filters, string $tenantId): array;
}
