<?php

declare(strict_types=1);

namespace App\Domain\Graph\Analytics;

use App\Domain\Graph\GraphVocabulary;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Self-Evolving KG relationship-ingest — the receiving half of the contract
 * K-12's `EbEnrichmentIngestClient::ingestRelationship()` and G2G's own
 * sibling client already POST to
 * (`POST /api/v1/graph/{tenantId}/ingest/relationship`).
 *
 * DELIBERATELY NOT `GraphEnrichmentPipelineService`. That pipeline
 * auto-accepts relationships into the outbox at ~0.90 confidence
 * (`ConfidenceScorer`'s connector weight), ignoring `review_status: draft`
 * and the incoming confidence entirely, with no relationship quarantine.
 * Using it here would silently bypass the whole point of this endpoint:
 * nothing may reach Neo4j before an EB reviewer approves it, regardless of
 * what the SENDING product's own `review_status` claims (K-12's own push
 * command sends both draft and already-approved rows — EB's approval gate
 * is the only thing standing between a draft candidate and the live graph).
 *
 * Every ingested row is stored `PENDING_APPROVAL`, never auto-approved,
 * never auto-rejected — see RelationshipRecommendationGovernanceService for
 * the review half.
 *
 * Dedup reuses `hpbrain_kg_enrichment_ingestion_log` exactly as
 * document/activity ingestion does (tenant_id + source_type='relationship'
 * + dedup_hash) — not replicated as a new table, and not the
 * `relationship_recommendations` table's own
 * (tenant, source, target, type) unique key, which exists to collapse
 * genuinely duplicate EDGES, a different concern from "did we already
 * process this exact push."
 */
final class RelationshipIngestService
{
    public const SOURCE_TYPE = 'relationship';

    public function __construct(
        private readonly RelationshipRecommendationRepositoryInterface $recommendations,
    ) {
    }

    /**
     * @param  array<string, mixed>  $relationship
     * @return array{ok: bool, deduped: bool, recommendation_id: ?string, error: ?string}
     */
    public function ingest(string $tenantId, string $sourceProduct, string $dedupKey, array $relationship): array
    {
        foreach (['source_label', 'source_id', 'target_label', 'target_id', 'type'] as $key) {
            if (! isset($relationship[$key]) || $relationship[$key] === '') {
                return ['ok' => false, 'deduped' => false, 'recommendation_id' => null, 'error' => "missing:{$key}"];
            }
        }

        $sourceLabel = (string) $relationship['source_label'];
        $targetLabel = (string) $relationship['target_label'];
        $type = (string) $relationship['type'];

        if (! GraphVocabulary::isKnownLabel($sourceLabel) || ! GraphVocabulary::isKnownLabel($targetLabel)) {
            return ['ok' => false, 'deduped' => false, 'recommendation_id' => null, 'error' => 'unknown_label'];
        }

        if (! array_key_exists($type, GraphVocabulary::RELATIONSHIPS)) {
            return ['ok' => false, 'deduped' => false, 'recommendation_id' => null, 'error' => 'unknown_relationship_type'];
        }

        $dedupHash = hash('sha256', $dedupKey);
        $payloadHash = hash('sha256', (string) json_encode($relationship, JSON_THROW_ON_ERROR));

        $existingLog = DB::table('hpbrain_kg_enrichment_ingestion_log')
            ->where('tenant_id', $tenantId)
            ->where('source_type', self::SOURCE_TYPE)
            ->where('dedup_hash', $dedupHash)
            ->first();

        if ($existingLog !== null) {
            $summary = $existingLog->result_summary ? json_decode((string) $existingLog->result_summary, true) : null;

            return [
                'ok' => true,
                'deduped' => true,
                'recommendation_id' => $summary['recommendation_id'] ?? null,
                'error' => null,
            ];
        }

        $actorId = 'service:'.strtolower($sourceProduct);

        $recommendationId = $this->recommendations->upsertCandidate($tenantId, [
            'source_label' => $sourceLabel,
            'source_id' => (string) $relationship['source_id'],
            'target_label' => $targetLabel,
            'target_id' => (string) $relationship['target_id'],
            'type' => $type,
            'status' => RelationshipRecommendationService::STATUS_PENDING_APPROVAL,
            'confidence' => isset($relationship['confidence']) ? (float) $relationship['confidence'] : 0.0,
            'evidence_valid' => ! empty($relationship['evidence']),
            'evidence_ids' => [],
            'contradictions' => [],
        ], $actorId);

        // Provenance only (source_product/discovery_method/evidence/external_relationship_id)
        // — never touches status/confidence/evidence_valid, which upsertCandidate() itself
        // already refuses to overwrite on an existing row. A re-push (new dedup_key, same
        // edge) refreshes WHERE this came from without silently reopening a review decision.
        DB::table('relationship_recommendations')->where('id', $recommendationId)->update([
            'source_product' => $sourceProduct,
            'discovery_method' => isset($relationship['discovery_method']) ? (string) $relationship['discovery_method'] : null,
            'evidence' => isset($relationship['evidence']) ? json_encode($relationship['evidence']) : null,
            'external_relationship_id' => isset($relationship['relationship_id']) ? (string) $relationship['relationship_id'] : null,
        ]);

        DB::table('hpbrain_kg_enrichment_ingestion_log')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'source_type' => self::SOURCE_TYPE,
            'dedup_hash' => $dedupHash,
            'payload_hash' => $payloadHash,
            'processed_at' => now(),
            'result_summary' => json_encode(['recommendation_id' => $recommendationId]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['ok' => true, 'deduped' => false, 'recommendation_id' => $recommendationId, 'error' => null];
    }
}
