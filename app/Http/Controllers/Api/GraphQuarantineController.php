<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Graph\Enrichment\QuarantineRepository;
use App\Domain\Graph\Enrichment\QuarantineReviewService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

final class GraphQuarantineController extends Controller
{
    public function __construct(
        private readonly QuarantineRepository $repository,
        private readonly QuarantineReviewService $reviewService,
    ) {}

    public function index(string $tenantId): JsonResponse
    {
        return response()->json([
            'data' => $this->repository->listPending($tenantId),
        ]);
    }

    public function show(string $tenantId, string $id): JsonResponse
    {
        $record = $this->repository->findForTenant($tenantId, $id);
        if ($record === null) {
            return response()->json(['message' => 'Quarantine record not found.'], 404);
        }

        return response()->json(['data' => $record]);
    }

    public function approve(Request $request, string $tenantId, string $id): JsonResponse
    {
        $validated = $request->validate([
            'target_entity_id' => ['required', 'string', 'max:128'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        // `jwt` already verified the caller (routes/api.php) — this app has
        // no Eloquent user/guard at all (AuthenticateJwt sets request
        // attributes only), so $request->user() is always null and the old
        // check here made every call 401 regardless of who sent it.
        //
        // approve() specifically requires an attributable reviewer (human
        // token, or a service token carrying on_behalf_of) — APPROVED is
        // read elsewhere as "a human validated this," so a bare service
        // token must not be able to reach it. reject() below keeps the
        // looser auth.onBehalfOf ?? (actorId() ?: auth()->id()) fallback on
        // purpose.
        try {
            $reviewerId = $this->attributableReviewerId($request);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        try {
            $updated = $this->reviewService->approve(
                tenantId: $tenantId,
                quarantineId: $id,
                reviewerId: (string) $reviewerId,
                explicitTargetEntityId: (string) $validated['target_entity_id'],
                isAuthorized: true,
                notes: $validated['notes'] ?? null,
            );

            return response()->json(['data' => $updated]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reject(Request $request, string $tenantId, string $id): JsonResponse
    {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $reviewerId = $request->attributes->get('auth.onBehalfOf')
            ?? ($this->actorId($request) ?: (string) auth()->id());

        try {
            $updated = $this->reviewService->reject(
                tenantId: $tenantId,
                quarantineId: $id,
                reviewerId: (string) $reviewerId,
                isAuthorized: true,
                notes: $validated['notes'] ?? null,
            );

            return response()->json(['data' => $updated]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
