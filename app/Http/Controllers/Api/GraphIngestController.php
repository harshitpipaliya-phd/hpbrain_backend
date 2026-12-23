<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Graph\Analytics\RelationshipIngestService;
use App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Self-Evolving KG — the cross-product ingestion half of the bridge
 * `AuthenticateCrossProductCaller` already authenticates for K-12/G2G (the
 * quarantine *review* endpoints below are the other, already-built half).
 *
 * Unlike quarantine review (a human admin's action, attributed via
 * `on_behalf_of`), ingestion is a machine-triggered batch operation — a
 * scheduled artisan command in the calling product, no browser involved.
 * It is gated behind the SAME `jwt.cross_product`+`tenant`+`permission:*`
 * stack as quarantine, reusing `permission:update` (not a new CREATE grant
 * on Role::SERVICE — a deliberate decision to keep this role's blast radius
 * unchanged if a service credential ever leaks).
 */
final class GraphIngestController extends Controller
{
    public function __construct(
        private readonly GraphEnrichmentPipelineService $pipeline,
        private readonly RelationshipIngestService $relationshipIngest,
    ) {}

    public function document(Request $request, string $tenantId): JsonResponse
    {
        return $this->ingest($request, $tenantId, 'document', 'document');
    }

    public function connector(Request $request, string $tenantId): JsonResponse
    {
        return $this->ingest($request, $tenantId, 'connector', 'connector');
    }

    public function activity(Request $request, string $tenantId): JsonResponse
    {
        return $this->ingest($request, $tenantId, 'activity', 'system_activity');
    }

    /**
     * Self-Evolving KG relationship-ingest — deliberately NOT routed through
     * ingest()/GraphEnrichmentPipelineService. See RelationshipIngestService's
     * own docblock for why: that pipeline auto-accepts relationships at
     * ~0.90 confidence with no review, which would defeat the entire point
     * of this endpoint (nothing may reach Neo4j before an EB reviewer
     * explicitly approves it — see RelationshipRecommendationGovernanceService).
     */
    public function relationship(Request $request, string $tenantId): JsonResponse
    {
        $validated = $request->validate([
            'source_product' => ['required', 'string', 'in:K-12,G2G'],
            'dedup_key' => ['required', 'string', 'max:191'],
            'relationship' => ['required', 'array'],
        ]);

        // Same caller-identity check as document()/connector()/activity() above.
        $callerId = (string) $request->attributes->get('auth.userId');
        $expectedCallerId = 'service:'.strtolower($validated['source_product']);

        if ($callerId !== $expectedCallerId) {
            return response()->json(['error' => 'source_product_mismatch'], 422);
        }

        $relationship = $validated['relationship'];
        if ($relationship === []) {
            return response()->json(['error' => 'empty_payload'], 422);
        }

        try {
            $result = $this->relationshipIngest->ingest(
                $tenantId,
                $validated['source_product'],
                $validated['dedup_key'],
                $relationship
            );
        } catch (Throwable $e) {
            return response()->json(['error' => 'ingest_failed', 'message' => $e->getMessage()], 500);
        }

        if (! $result['ok']) {
            return response()->json(['error' => $result['error']], 422);
        }

        if ($result['deduped']) {
            return response()->json(['status' => 'deduped']);
        }

        return response()->json([
            'status' => 'processed',
            'result' => [
                'relationshipCreated' => true,
                'recommendationId' => $result['recommendation_id'],
            ],
        ]);
    }

    private function ingest(Request $request, string $tenantId, string $bodyKey, string $sourceType): JsonResponse
    {
        $validated = $request->validate([
            'source_product' => ['required', 'string', 'in:K-12,G2G'],
            'dedup_key' => ['required', 'string', 'max:191'],
            $bodyKey => ['required', 'array'],
        ]);

        // The real tenant/source-isolation check: `source_product` in the
        // body is a claim, not a fact — it must match who actually
        // authenticated, derived from the service JWT's own `iss` claim
        // (AuthenticateCrossProductCaller sets auth.userId to
        // "service:k-12"/"service:g2g", never from request body data). A
        // human reviewer token (no "service:" prefix) has no legitimate use
        // for this machine-ingestion endpoint and is rejected the same way.
        $callerId = (string) $request->attributes->get('auth.userId');
        $expectedCallerId = 'service:'.strtolower($validated['source_product']);

        if ($callerId !== $expectedCallerId) {
            return response()->json(['error' => 'source_product_mismatch'], 422);
        }

        // DocumentExtractor/ConnectorDataExtractor both expect the
        // document/connector object UNWRAPPED (document_id/title/content/...
        // or source_id/records[]/...) — not nested under a "document"/
        // "connector" body key. $bodyKey is only the validation/request
        // shape; $payload here is exactly what GraphEnrichmentEngine passes
        // straight through to the extractor.
        $payload = $validated[$bodyKey];
        if ($payload === []) {
            return response()->json(['error' => 'empty_payload'], 422);
        }

        try {
            $result = $this->pipeline->process(
                sourceType: $sourceType,
                payload: $payload,
                tenant: $tenantId,
                domainContext: $validated['source_product'],
                dedupKey: $validated['dedup_key'],
            );
        } catch (Throwable $e) {
            return response()->json(['error' => 'ingest_failed', 'message' => $e->getMessage()], 500);
        }

        if ($result === null) {
            return response()->json(['error' => 'empty_payload'], 422);
        }

        if ($result['deduped']) {
            return response()->json(['status' => 'deduped']);
        }

        $enrichment = $result['enrichment'];

        return response()->json([
            'status' => 'processed',
            'result' => [
                'entitiesCreated' => $enrichment->entitiesCreated,
                'entitiesUpdated' => $enrichment->entitiesUpdated,
                'duplicatesMerged' => $enrichment->duplicatesMerged,
                'relationshipsAdded' => $enrichment->relationshipsAdded,
                'rejectedCount' => $enrichment->rejectedCount,
                'quarantinedCount' => $enrichment->quarantinedCount,
            ],
        ]);
    }
}
