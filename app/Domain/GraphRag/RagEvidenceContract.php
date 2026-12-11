<?php

declare(strict_types=1);

namespace App\Domain\GraphRag;

/**
 * The in-process contract each product implements separately, in its own
 * repo — no shared package, no network boundary. See
 * next_lms_erp/docs/context-graph/CONTEXT_LAYER_DESIGN.md for the precedent
 * this follows (ContextAssemblyContract), extended here to graph + document
 * evidence rather than context layers alone.
 */
interface RagEvidenceContract
{
    /**
     * @param  array<string, mixed>  $scope  tenant/actor/role/subject — resolved server-side by the caller, never trusted from client input
     * @param  array<string, mixed>  $hints
     */
    public function retrieve(array $scope, string $query, array $hints = []): RagEvidenceResult|Rejected;
}
