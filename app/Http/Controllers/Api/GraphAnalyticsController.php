<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Graph\Analytics\GraphAnalyticsService;
use App\Domain\Graph\Analytics\ProductIntelligenceValidator;
use App\Domain\Graph\Analytics\RelationshipDiscoveryService;
use App\Domain\Graph\Analytics\RelationshipRecommendationService;
use App\Domain\Graph\Analytics\TemporalGraphService;
use App\Http\Controllers\Controller;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class GraphAnalyticsController extends Controller
{
    public function __construct(
        private readonly RelationshipDiscoveryService $discovery,
        private readonly GraphAnalyticsService $analytics,
        private readonly TemporalGraphService $temporal,
        private readonly RelationshipRecommendationService $recommendations,
        private readonly ProductIntelligenceValidator $validator,
    ) {}

    public function discover(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['required', 'string'],
            'label' => ['required', 'string'],
            'mode' => ['sometimes', 'string', 'in:indirect,missing'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $mode = $validated['mode'] ?? 'indirect';
        $limit = (int) ($validated['limit'] ?? 25);

        $results = $mode === 'missing'
            ? $this->discovery->discoverMissingRelationships($validated['tenant_id'], $validated['label'], 2, $limit)
            : $this->discovery->discoverIndirectRelationships($validated['tenant_id'], $validated['label'], $limit);

        return response()->json([
            'mode' => $mode,
            'count' => count($results),
            'discoveries' => $results,
        ]);
    }

    public function centrality(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['required', 'string'],
            'label' => ['required', 'string'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $nodes = $this->analytics->degreeCentrality(
            $validated['tenant_id'],
            $validated['label'],
            (int) ($validated['limit'] ?? 25),
        );

        return response()->json([
            'metric' => 'degree_centrality',
            'count' => count($nodes),
            'nodes' => $nodes,
        ]);
    }

    public function temporalSnapshot(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'as_of' => ['required', 'date'],
            'edges' => ['required', 'array'],
        ]);

        $active = $this->temporal->snapshotAsOf(
            $validated['edges'],
            new DateTimeImmutable($validated['as_of']),
        );

        return response()->json([
            'as_of' => $validated['as_of'],
            'active_count' => count($active),
            'edges' => $active,
        ]);
    }

    public function evaluateRecommendation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'candidate' => ['required', 'array'],
            'candidate.source_id' => ['required', 'string'],
            'candidate.target_id' => ['required', 'string'],
            'candidate.type' => ['required', 'string'],
            'existing_edges' => ['sometimes', 'array'],
        ]);

        $result = $this->recommendations->evaluateCandidate(
            $validated['candidate'],
            $validated['existing_edges'] ?? [],
        );

        return response()->json($result);
    }

    public function validateProduct(Request $request, string $product): JsonResponse
    {
        $payload = $request->all();

        $result = match (strtoupper($product)) {
            'K12', 'K-12' => $this->validator->validateK12LearningGaps($payload['records'] ?? []),
            'G2G' => $this->validator->validateG2GBusinessOpportunities($payload['candidates'] ?? []),
            'EB' => $this->validator->validateEBOrganisationalRisks($payload['centrality_nodes'] ?? []),
            default => null,
        };

        if ($result === null) {
            return response()->json(['error' => 'unsupported_product'], 422);
        }

        return response()->json($result);
    }
}
