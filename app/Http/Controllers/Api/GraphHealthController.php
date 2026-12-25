<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Authorization\Role;
use App\Domain\Graph\Health\GraphChangeGovernanceService;
use App\Domain\Graph\Health\GraphHealthDashboardService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class GraphHealthController extends Controller
{
    public function __construct(
        private readonly GraphHealthDashboardService $dashboard,
        private readonly GraphChangeGovernanceService $governance,
    ) {}

    public function dashboard(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['sometimes', 'string'],
            'product' => ['sometimes', 'string', 'in:EB,K-12,G2G'],
            'offset' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:2000'],
            'nodes' => ['sometimes', 'array'],
            'edges' => ['sometimes', 'array'],
            'options' => ['sometimes', 'array'],
        ]);

        // `jwt`+`tenant` (routes/api.php) already verified the caller and
        // resolved their own tenant into these attributes — there is no
        // Eloquent user/guard in this app (see AuthenticateJwt's docblock),
        // so identity and tenant must come from here, never from $request->user().
        $authTenantId = $this->authTenantId($request);

        if ($authTenantId === '') {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $isPlatformAdmin = Role::tryFromName($request->attributes->get('auth.role')) === Role::ADMIN;
        $requestedTenantId = isset($validated['tenant_id']) ? (string) $validated['tenant_id'] : $authTenantId;

        if ($requestedTenantId === '' || (! $isPlatformAdmin && $requestedTenantId !== $authTenantId)) {
            return response()->json(['message' => 'Forbidden: unauthorized tenant access.'], 403);
        }

        if (! isset($validated['nodes'])) {
            $payload = $this->dashboard->buildDashboardForTenant($requestedTenantId, [
                'product' => $validated['product'] ?? null,
                'offset' => $validated['offset'] ?? 0,
                'limit' => $validated['limit'] ?? 500,
                ...($validated['options'] ?? []),
            ]);

            return response()->json($payload);
        }

        $payload = $this->dashboard->buildDashboard(
            $validated['nodes'] ?? [],
            $validated['edges'] ?? [],
            $validated['options'] ?? [],
        );

        return response()->json($payload);
    }

    public function propose(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'recommendation' => ['required', 'array'],
        ]);

        $proposal = $this->governance->propose(
            $validated['recommendation'],
            $this->actorId($request),
            $this->requireAuthTenant($request),
        );

        return response()->json($proposal, 201);
    }

    /**
     * Governance acts (approve/reject/apply/rollback below) never take the
     * actor from the request body — gated on permission:decision.approve in
     * routes/api.php, and the actor is always the verified caller
     * (`auth.userId`), the same binding DecisionController uses for the
     * identical reason: a request body is the caller's own claim, and an
     * audit trail built from a claim rather than a verified identity is not
     * an audit trail.
     *
     * TENANT ISOLATION (confirmed gap, fixed this pass): none of these five
     * actions checked the caller's tenant against the proposal's own tenant
     * at any layer — any authenticated caller holding
     * `permission:decision.approve` in ANY tenant could act on a DIFFERENT
     * tenant's proposal simply by knowing its id. These routes have no
     * `{tenantId}` segment (unlike RelationshipRecommendationController's
     * `/graph/{tenantId}/...` routes, where EnsureTenantScope does this),
     * so the fix is the same resolved-from-the-token tenant dashboard()
     * above already uses, passed through to the governance service, which
     * now refuses a cross-tenant proposal exactly like "not found". No
     * empty-tenant guard is needed here: this whole route group sits behind
     * the `tenant` middleware alias (EnsureTenantScope, bootstrap/app.php:59),
     * which already answers 401 `tenant_unresolved` before any controller
     * code runs if `auth.tenantId` is ever missing.
     */
    private function requireAuthTenant(Request $request): string
    {
        return $this->authTenantId($request);
    }

    public function approve(Request $request, string $proposalId): JsonResponse
    {
        $validated = $request->validate([
            'comment' => ['sometimes', 'string'],
        ]);

        try {
            $proposal = $this->governance->approve(
                $proposalId,
                $this->requireAuthTenant($request),
                $this->actorId($request),
                $validated['comment'] ?? '',
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($proposal);
    }

    public function reject(Request $request, string $proposalId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['sometimes', 'string'],
        ]);

        try {
            $proposal = $this->governance->reject(
                $proposalId,
                $this->requireAuthTenant($request),
                $this->actorId($request),
                $validated['reason'] ?? '',
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($proposal);
    }

    public function apply(Request $request, string $proposalId): JsonResponse
    {
        $validated = $request->validate([
            'before_state' => ['sometimes', 'array'],
            'after_state' => ['sometimes', 'array'],
        ]);

        try {
            $result = $this->governance->applyApproved(
                $proposalId,
                $this->requireAuthTenant($request),
                $this->actorId($request),
                $validated['before_state'] ?? [],
                $validated['after_state'] ?? [],
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }

    public function rollback(Request $request, string $proposalId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['sometimes', 'string'],
        ]);

        try {
            $result = $this->governance->rollback(
                $proposalId,
                $this->requireAuthTenant($request),
                $this->actorId($request),
                $validated['reason'] ?? '',
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }
}
