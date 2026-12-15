<?php

declare(strict_types=1);

namespace App\Domain\SharedContext;

/**
 * The Shared Context Graph's integration contract — one logical shape,
 * implemented independently (hand-copied, never a shared package) in each of
 * the three sibling products. See `next_lms_erp/docs/context-graph/
 * CONTEXT_LAYER_DESIGN.md` §5 for the design this implements and
 * `SHARED_CONTEXT_MODEL.md` for the `ContextObject` schema.
 *
 * NO NEW NETWORK SERVICE. This interface is called in-process by this
 * product's own controllers/services. K-12 and G2G each have their own,
 * separately-implemented copy of this same shape.
 */
interface ContextAssemblyContract
{
    /**
     * @param  array{tenant_id: string, user_id: string, task_id?: string, entity_type?: string, entity_id?: string}  $scope
     *         `tenant_id`/`user_id` MUST already be server-verified by the
     *         caller (from `EnsureTenantScope`/`AuthenticateJwt`'s request
     *         attributes) — never raw request input.
     * @param  array<string, mixed>  $hints  caller-supplied, descriptive only,
     *         never trusted for authorization (e.g. `intentHint`).
     */
    public function assemble(array $scope, array $hints = []): ContextObject|Rejected;

    /**
     * Thin pass-through to this product's own decision-history query.
     *
     * TENANT IS AN EXPLICIT PARAMETER, NOT IMPLICIT. The logical design in
     * `CONTEXT_LAYER_DESIGN.md` §5 sketches `historyFor(decisionId)` alone;
     * this adds `$tenantId` because every other read in this product scopes
     * by tenant as a predicate (see `ContextEngine`'s own docblock) and a
     * decision-history lookup must not be the one exception that trusts its
     * caller to have already checked ownership.
     *
     * @return array<int, array<string, mixed>>
     */
    public function historyFor(string $tenantId, string $decisionId): array;
}
