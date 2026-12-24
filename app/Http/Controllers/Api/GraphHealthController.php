<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Authorization\Role;
use App\Domain\Graph\Health\GraphChangeGovernanceService;
use App\Domain\Graph\Health\GraphHealthDashboardService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
     */
    public function approve(Request $request, string $proposalId): JsonResponse
    {
        $validated = $request->validate([
            'comment' => ['sometimes', 'string'],
        ]);

        $proposal = $this->governance->approve(
            $proposalId,
            $this->actorId($request),
            $validated['comment'] ?? '',
        );

        return response()->json($proposal);
    }

    public function reject(Request $request, string $proposalId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['sometimes', 'string'],
        ]);

        $proposal = $this->governance->reject(
            $proposalId,
            $this->actorId($request),
            $validated['reason'] ?? '',
        );

        return response()->json($proposal);
    }

    public function apply(Request $request, string $proposalId): JsonResponse
    {
        $validated = $request->validate([
            'before_state' => ['sometimes', 'array'],
            'after_state' => ['sometimes', 'array'],
        ]);

        $result = $this->governance->applyApproved(
            $proposalId,
            $this->actorId($request),
            $validated['before_state'] ?? [],
            $validated['after_state'] ?? [],
        );

        return response()->json($result);
    }

    public function rollback(Request $request, string $proposalId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['sometimes', 'string'],
        ]);

        $result = $this->governance->rollback(
            $proposalId,
            $this->actorId($request),
            $validated['reason'] ?? '',
        );

        return response()->json($result);
    }
}
