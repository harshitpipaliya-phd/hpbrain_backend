<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\ContextGraph\ContextGraphService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Phase 1 KG/CG — GET context-graph/{tenantId}/{subjectType}/{subjectId}.
 *
 * THE TENANT COMES FROM THE TOKEN, NEVER FROM THE PATH — same invariant
 * GraphController states for every other graph read; {tenantId} stays in
 * the URL only because it is the shape every route in this family uses.
 * {subjectType}/{subjectId} DO come from the path: unlike the tenant, they
 * are not implied by the caller's identity.
 */
final class ContextGraphController extends Controller
{
    public function __construct(private readonly ContextGraphService $service)
    {
    }

    public function show(Request $request, string $tenantId, string $subjectType, string $subjectId): JsonResponse
    {
        if (! in_array($subjectType, ContextGraphService::SUBJECT_TYPES, true)) {
            return response()->json([
                'error'     => 'unsupported_subject_type',
                'supported' => ContextGraphService::SUBJECT_TYPES,
            ], 422);
        }

        try {
            return response()->json($this->service->build($this->tenantId($request), $subjectType, $subjectId));
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'context_graph_unavailable', 'message' => $e->getMessage()], 503);
        }
    }
}
