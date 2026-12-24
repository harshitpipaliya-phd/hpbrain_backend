<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Graph\Analytics\RelationshipRecommendationGovernanceService;
use App\Domain\Graph\Analytics\RelationshipRecommendationRepositoryInterface;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Self-Evolving KG relationship-ingest — the human review surface for
 * candidates RelationshipIngestService persisted as PENDING_APPROVAL.
 * `AuthenticateCrossProductCaller` accepts a real human token on this same
 * route group, not only a service token.
 *
 * approve() requires Controller::attributableReviewerId() — a human token,
 * or a service token carrying on_behalf_of — because APPROVED is read
 * elsewhere as "a human validated this." reject()/rollback() keep the
 * looser `auth.onBehalfOf` ?? actorId() pattern: declining or reverting a
 * candidate isn't asserting a validated fact, so a bare service-to-service
 * call (e.g. an automated re-validation sweep) can still do those.
 */
final class RelationshipRecommendationController extends Controller
{
    public function __construct(
        private readonly RelationshipRecommendationRepositoryInterface $repository,
        private readonly RelationshipRecommendationGovernanceService $governance,
    ) {}

    /** GET /graph/{tenantId}/relationship-recommendations?status= */
    public function index(Request $request, string $tenantId): JsonResponse
    {
        $query = DB::table('relationship_recommendations')->where('tenant_id', $tenantId);

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return response()->json(['data' => $query->orderByDesc('created_at')->limit(200)->get()]);
    }

    /** GET /graph/{tenantId}/relationship-recommendations/{id} */
    public function show(string $tenantId, string $id): JsonResponse
    {
        $record = $this->repository->findForTenant($tenantId, $id);
        if ($record === null) {
            return response()->json(['message' => 'Relationship recommendation not found.'], 404);
        }

        return response()->json(['data' => $record]);
    }

    public function approve(Request $request, string $tenantId, string $id): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        try {
            $reviewerId = $this->attributableReviewerId($request);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        try {
            $result = $this->governance->approve($tenantId, $id, $reviewerId, (string) ($validated['reason'] ?? ''));

            return response()->json(['data' => $result]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reject(Request $request, string $tenantId, string $id): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $reviewerId = (string) ($request->attributes->get('auth.onBehalfOf') ?? $this->actorId($request));

        try {
            $result = $this->governance->reject($tenantId, $id, $reviewerId, (string) ($validated['reason'] ?? ''));

            return response()->json(['data' => $result]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function rollback(Request $request, string $tenantId, string $id): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $reviewerId = (string) ($request->attributes->get('auth.onBehalfOf') ?? $this->actorId($request));

        try {
            $result = $this->governance->rollback($tenantId, $id, $reviewerId, (string) ($validated['reason'] ?? ''));

            return response()->json(['data' => $result]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
