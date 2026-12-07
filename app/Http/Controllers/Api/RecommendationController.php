<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Ai\AiGateway;
use App\Domain\Graph\GraphQueryPort;
use App\Domain\Recommendation\EsoBindingRule;
use App\Http\Controllers\Concerns\BuildsGraphRagNarrative;
use App\Http\Controllers\Controller;
use App\Repositories\RecommendationRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Response shapes must match the Express originals exactly — web/src/api/*.ts
 * consumes them literally (ADR-007).
 *
 * Golden-path step 5. Invariant 3 is the one that bites here: every action is
 * executable. A recommendation whose category is `intervene` or `escalate` is
 * telling a human to act, and telling someone to act without naming the ESO
 * that defines the act is advice, not an action.
 */
final class RecommendationController extends Controller
{
    use BuildsGraphRagNarrative;

    /** AiGateway service name — the hpbrain_ai_executions row for this verb is traced under this. */
    private const REASONING_SERVICE = 'recommendation_reasoning_trail';

    public function __construct(private readonly RecommendationRepository $repository)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(
            $this->repository->list($this->tenantId($request), $request->query('status'))
        );
    }

    public function show(Request $request, string $tenantId, string $id): JsonResponse
    {
        $row = $this->repository->findById($this->tenantId($request), $id);

        return $row
            ? response()->json($row)
            : response()->json(['error' => 'recommendation_not_found'], 404);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tenantId'        => ['required', 'string', 'min:1'],
            'reasoningStepId' => ['required', 'string', 'size:36'],
            'category'        => ['required', Rule::in(['watch', 'investigate', 'intervene', 'escalate'])],
            'title'           => ['required', 'string', 'min:5', 'max:300'],
            'description'     => ['nullable', 'string', 'max:5000'],
            'priority'        => ['required', Rule::in(['low', 'medium', 'high', 'critical'])],
            'confidence'      => ['required', 'numeric', 'between:0,1'],
            'impact'          => ['nullable', 'string', 'max:1000'],
            'cost'            => ['nullable', 'string', 'max:1000'],
            'risk'            => ['nullable', 'string', 'max:1000'],
            'dependencies'    => ['nullable', 'array'],
            // Deliberately NOT `required_if`. The presence rule is enforced
            // below so the caller gets `eso_binding_required` — a named
            // invariant violation — rather than a generic field error that
            // reads like a typo.
            'esoId'           => ['nullable', 'string', 'size:36'],
        ]);

        $tenant = $this->tenantId($request);

        // A body tenantId is never trusted; if present it must match the token.
        if ($data['tenantId'] !== $tenant) {
            return response()->json(['error' => 'tenant_mismatch'], 422);
        }

        // The foreign key proves the reasoning step exists; it says nothing
        // about who owns it. A recommendation anchored to another tenant's
        // reasoning would cite reasoning this tenant never did.
        $ownsStep = DB::table('hpbrain_reasoning_steps')
            ->where('tenant_id', $tenant)
            ->where('id', $data['reasoningStepId'])
            ->exists();

        if (! $ownsStep) {
            return response()->json(['error' => 'reasoning_step_not_found'], 422);
        }

        $esoId = $data['esoId'] ?? null;

        // The rule lives in EsoBindingRule because the RECOMMEND verb writes to
        // this table too, and one invariant with two implementations drifts.
        if (! EsoBindingRule::isSatisfied($data['category'], $esoId)) {
            return response()->json([
                'error'    => 'eso_binding_required',
                'category' => $data['category'],
            ], 422);
        }

        if ($esoId !== null) {
            $ownsEso = DB::table('hpbrain_eso_definitions')
                ->where('tenant_id', $tenant)
                ->where('id', $esoId)
                ->exists();

            if (! $ownsEso) {
                return response()->json(['error' => 'eso_not_found'], 422);
            }
        }

        $row = [
            'id'                => Uuid::uuid4()->toString(),
            'tenant_id'         => $tenant,
            'reasoning_step_id' => $data['reasoningStepId'],
            'category'          => $data['category'],
            'title'             => $data['title'],
            'description'       => $data['description'] ?? null,
            'priority'          => $data['priority'],
            'confidence'        => $data['confidence'],
            'impact'            => $data['impact'] ?? null,
            'cost'              => $data['cost'] ?? null,
            'risk'              => $data['risk'] ?? null,
            'dependencies'      => json_encode($data['dependencies'] ?? []),
            // Invariant 3 is now a property of the DATA, not just of this
            // request. Nullable on purpose: `watch` and `investigate` name no
            // ESO, and forcing one would make every observation invent an
            // action. The column carries a real foreign key to
            // hpbrain_eso_definitions (2026_07_30_000100).
            'eso_id'            => $esoId,
            'status'            => 'pending',
            // tenantId always comes from the token, never the body — a client
            // must not be able to write into another tenant by changing a
            // payload field.
            'created_by'        => $this->actorId($request),
        ];

        $this->repository->insert($row);

        // Re-read so `dependencies` comes back as an array, the way every read
        // surface returns it.
        return response()->json($this->repository->findById($tenant, $row['id']), 201);
    }

    /**
     * GET recommendations/{tenantId}/{id}/reasoning-trail — "show me the
     * reasoning trail" (Phase 5 GraphRAG, roadmap doc 5.5).
     *
     * Same shape as SignalController::explainReasoning(): retrieval is
     * GraphQueryPort::reasoningTrail() (resolved through the interface),
     * generation is AiGateway::completeWithRag() grounded only in what the
     * trail returned. A recommendation reached with no onward or backward
     * links (no signal/case it traces to, no decision made on it) is
     * `no_evidence` — there is no trail to show.
     */
    public function reasoningTrail(Request $request, string $tenantId, string $id, GraphQueryPort $graph, AiGateway $ai): JsonResponse
    {
        $tenant = $this->tenantId($request);

        try {
            $trail = $graph->reasoningTrail($tenant, 'Recommendation', $id);
        } catch (Throwable $e) {
            return response()->json(['error' => 'graph_unavailable', 'message' => $e->getMessage()], 503);
        }

        if (($trail['origin']['key'] ?? null) === null) {
            return response()->json(['error' => 'recommendation_not_found'], 404);
        }

        if (count($trail['trail'] ?? []) <= 1) {
            return response()->json($trail + ['narrative' => null, 'narrativeStatus' => 'no_evidence']);
        }

        $result = $this->narrateFromDocuments(
            $request,
            $ai,
            $tenant,
            self::REASONING_SERVICE,
            'You are walking someone through the reasoning trail behind one recommendation in an organization\'s '
                .'intelligence graph — what it was derived from, and what happened to it. Use only the steps and '
                .'facts given in the retrieved context — never invent a cause, a date, or a relationship not '
                .'present in it.',
            sprintf('Show and explain the reasoning trail for Recommendation "%s".', $id),
            $this->reasoningTrailDocuments($trail),
        );

        return response()->json($trail + $result);
    }
}
