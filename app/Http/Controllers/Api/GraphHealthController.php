<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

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
        $user = $request->user();
        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'tenant_id' => ['sometimes', 'string'],
            'product' => ['sometimes', 'string', 'in:EB,K-12,G2G'],
            'offset' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:2000'],
            'nodes' => ['sometimes', 'array'],
            'edges' => ['sometimes', 'array'],
            'options' => ['sometimes', 'array'],
        ]);

        $authTenantId = (string) ($request->attributes->get('tenant_id') ?? $user->tenant_id ?? $user->institute_id ?? '');
        $isPlatformAdmin = (bool) ($user->is_platform_admin ?? false);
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
            'proposed_by' => ['sometimes', 'string'],
        ]);

        $proposal = $this->governance->propose(
            $validated['recommendation'],
            $validated['proposed_by'] ?? 'system',
        );

        return response()->json($proposal, 201);
    }

    public function approve(Request $request, string $proposalId): JsonResponse
    {
        $validated = $request->validate([
            'reviewer' => ['required', 'string'],
            'comment' => ['sometimes', 'string'],
        ]);

        $proposal = $this->governance->approve(
            $proposalId,
            $validated['reviewer'],
            $validated['comment'] ?? '',
        );

        return response()->json($proposal);
    }

    public function reject(Request $request, string $proposalId): JsonResponse
    {
        $validated = $request->validate([
            'reviewer' => ['required', 'string'],
            'reason' => ['sometimes', 'string'],
        ]);

        $proposal = $this->governance->reject(
            $proposalId,
            $validated['reviewer'],
            $validated['reason'] ?? '',
        );

        return response()->json($proposal);
    }

    public function apply(Request $request, string $proposalId): JsonResponse
    {
        $validated = $request->validate([
            'applied_by' => ['required', 'string'],
            'before_state' => ['sometimes', 'array'],
            'after_state' => ['sometimes', 'array'],
        ]);

        $result = $this->governance->applyApproved(
            $proposalId,
            $validated['applied_by'],
            $validated['before_state'] ?? [],
            $validated['after_state'] ?? [],
        );

        return response()->json($result);
    }

    public function rollback(Request $request, string $proposalId): JsonResponse
    {
        $validated = $request->validate([
            'actor' => ['required', 'string'],
            'reason' => ['sometimes', 'string'],
        ]);

        $result = $this->governance->rollback(
            $proposalId,
            $validated['actor'],
            $validated['reason'] ?? '',
        );

        return response()->json($result);
    }
}
