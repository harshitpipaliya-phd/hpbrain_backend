<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\SharedContext\ContextAssemblyContract;
use App\Domain\SharedContext\Rejected;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/shared-context/{tenantId} — the Shared Context Graph's
 * versioned Context Object for the caller's current scope.
 *
 * `tenantId`/`userId`/`role` come only from the request attributes
 * `EnsureTenantScope`/`AuthenticateJwt` already verified — exactly the same
 * split `ResolvesCurrentContext`/`ContextController` use, and for the same
 * reason: a caller-supplied value here would be an authorization bypass, not
 * a lookup that finds nothing.
 *
 * THIS IS THE HTTP SURFACE; THE CLASS IS THE REUSABLE ONE. Any controller or
 * service in this codebase can call `app(ContextAssemblyContract::class)
 * ->assemble()` directly — this endpoint exists only so the capability is
 * independently reachable/testable over HTTP, matching `ContextController`'s
 * own one-endpoint shape.
 */
final class SharedContextController extends Controller
{
    public function __construct(private readonly ContextAssemblyContract $contextAssembler)
    {
    }

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'taskId' => ['nullable', 'string', 'max:36'],
            'entityType' => ['nullable', 'string', 'max:50'],
            'entityId' => ['nullable', 'string', 'max:36'],
            'module' => ['nullable', 'string', 'max:100'],
            'intentHint' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $this->contextAssembler->assemble([
            'tenant_id' => $this->tenantId($request),
            'user_id' => $this->actorId($request),
            'role' => $request->attributes->get('auth.role'),
            'session_id' => $request->attributes->get('auth.sessionId'),
            'task_id' => $data['taskId'] ?? null,
            'entity_type' => $data['entityType'] ?? null,
            'entity_id' => $data['entityId'] ?? null,
            'module' => $data['module'] ?? null,
        ], [
            'intentHint' => $data['intentHint'] ?? null,
        ]);

        if ($result instanceof Rejected) {
            return response()->json($result->toArray(), $this->statusFor($result->reason));
        }

        return response()->json($result->toArray());
    }

    private function statusFor(string $reason): int
    {
        return match ($reason) {
            Rejected::AMBIGUOUS_SCOPE => 422,
            Rejected::UNAUTHORIZED => 403,
            default => 404,
        };
    }
}
