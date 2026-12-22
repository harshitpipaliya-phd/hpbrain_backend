<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Coordinates pipeline-triggered Knowledge Graph enrichment across K-12, G2G,
 * and EB workflows, deduplicating unchanged payloads before invoking
 * GraphEnrichmentEngine and GraphEnrichmentOutboxAdapter.
 *
 * Self-Evolving KG ingestion: `$lastPayloadHashes` alone was never retry-safe
 * — it lives on this `scoped()` service, discarded every request, so a
 * retried HTTP call (a fresh request = a fresh instance) got zero dedup
 * protection from it. `hpbrain_kg_enrichment_ingestion_log` is the real,
 * persisted fix, checked/recorded here so EVERY caller (the existing
 * internal IngestionService/EventPublisher call sites, not just the new
 * cross-product ingest endpoint) gets retry safety, not just the new one.
 */
final class GraphEnrichmentPipelineService
{
    private const LOG_TABLE = 'hpbrain_kg_enrichment_ingestion_log';

    /** @var array<string, string> */
    private array $lastPayloadHashes = [];

    public function __construct(
        private readonly GraphEnrichmentEngine $engine,
        private readonly GraphEnrichmentOutboxAdapter $outboxAdapter,
    ) {}

    /**
     * Enrich and persist to GraphOutbox if the payload has relevant data and
     * has not already been processed identically for this tenant/source.
     *
     * @param  array<string, mixed>  $payload
     * @return array{deduped: bool, enrichment: ?EnrichmentResult, outbox: ?array{nodes_enqueued: int, relationships_enqueued: int, tenant: string}}|null
     *         null only for a genuinely empty payload; a deduped retry now
     *         returns {deduped: true, enrichment: null, outbox: null}
     *         instead of null, so a caller that cares (the ingest
     *         controller) can tell "nothing to do" from "already done" —
     *         existing callers that only null-check are unaffected, since
     *         neither ever branched on which reason a null used to mean.
     */
    public function process(
        string $sourceType,
        array $payload,
        string $tenant,
        string $domainContext = 'K-12',
        ?string $dedupKey = null,
    ): ?array {
        if ($payload === []) {
            return null;
        }

        $payloadHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $dedupHash = $dedupKey !== null ? hash('sha256', $dedupKey) : null;

        if ($dedupKey !== null && $dedupHash !== null) {
            $cacheKey = "{$tenant}:{$sourceType}:{$dedupKey}";
            if (($this->lastPayloadHashes[$cacheKey] ?? null) === $payloadHash) {
                return ['deduped' => true, 'enrichment' => null, 'outbox' => null];
            }
            $this->lastPayloadHashes[$cacheKey] = $payloadHash;

            if ($this->alreadyProcessed($tenant, $sourceType, $dedupHash)) {
                return ['deduped' => true, 'enrichment' => null, 'outbox' => null];
            }
        }

        $result = $this->engine->enrich($sourceType, $payload, $tenant, $domainContext);
        $outbox = $this->outboxAdapter->persist($result);

        if ($dedupHash !== null) {
            $this->recordProcessed($tenant, $sourceType, $dedupHash, $payloadHash, $result, $outbox);
        }

        return [
            'deduped' => false,
            'enrichment' => $result,
            'outbox' => $outbox,
        ];
    }

    private function alreadyProcessed(string $tenant, string $sourceType, string $dedupHash): bool
    {
        try {
            return DB::table(self::LOG_TABLE)
                ->where('tenant_id', $tenant)
                ->where('source_type', $sourceType)
                ->where('dedup_hash', $dedupHash)
                ->exists();
        } catch (Throwable) {
            // Missing table on a fresh install, or a narrow test building
            // only the tables its own scenario needs — never block
            // ingestion over this side channel, same tolerance GraphOutbox
            // already applies to its own table.
            return false;
        }
    }

    /**
     * @param  array{nodes_enqueued: int, relationships_enqueued: int, tenant: string}  $outbox
     */
    private function recordProcessed(
        string $tenant,
        string $sourceType,
        string $dedupHash,
        string $payloadHash,
        EnrichmentResult $result,
        array $outbox,
    ): void {
        try {
            DB::table(self::LOG_TABLE)->insertOrIgnore([
                'id' => Uuid::uuid4()->toString(),
                'tenant_id' => $tenant,
                'source_type' => $sourceType,
                'dedup_hash' => $dedupHash,
                'payload_hash' => $payloadHash,
                'processed_at' => gmdate('Y-m-d H:i:s'),
                'result_summary' => json_encode([
                    'entities_created' => $result->entitiesCreated,
                    'entities_updated' => $result->entitiesUpdated,
                    'duplicates_merged' => $result->duplicatesMerged,
                    'relationships_added' => $result->relationshipsAdded,
                    'rejected_count' => $result->rejectedCount,
                    'quarantined_count' => $result->quarantinedCount,
                    'nodes_enqueued' => $outbox['nodes_enqueued'] ?? 0,
                    'relationships_enqueued' => $outbox['relationships_enqueued'] ?? 0,
                ], JSON_THROW_ON_ERROR),
                'created_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            Log::warning('enrichment_ingestion_log_write_failed', [
                'tenant' => $tenant,
                'source_type' => $sourceType,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
