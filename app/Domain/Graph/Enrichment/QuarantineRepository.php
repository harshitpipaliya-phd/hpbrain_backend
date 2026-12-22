<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Persistent, tenant-scoped repository for ambiguous entity matches
 * awaiting manual steward review.
 */
final class QuarantineRepository
{
    private const TABLE = 'hpbrain_kg_enrichment_quarantine';

    /**
     * @param  array<string, mixed>  $record
     * @param  float  $confidence  The entity's ConfidenceScorer score — now
     *         computed before either review-gate branch in
     *         GraphEnrichmentEngine, so this is always a real score, never
     *         the "not yet scored" absence a quarantined entity carried
     *         before this field existed.
     * @param  string  $reason  'ambiguous_match' (multiple candidates) or
     *         'low_confidence' (one candidate/new_entity, but the
     *         extraction itself scored below the auto-accept threshold).
     */
    public function recordAmbiguous(array $record, float $confidence = 0.0, string $reason = 'ambiguous_match'): string
    {
        $tenantId = (string) $record['tenant_id'];
        $entity = $record['entity'];
        $candidates = $record['candidates'] ?? [];

        $candidateKeys = array_map(static fn (array $c): string => (string) ($c['key'] ?? ''), $candidates);
        sort($candidateKeys);

        $dedupHash = hash('sha256', implode('|', [
            $tenantId,
            (string) $entity['label'],
            (string) $entity['external_id'],
            implode(',', $candidateKeys),
        ]));

        $id = Uuid::uuid4()->toString();

        DB::transaction(function () use ($id, $tenantId, $record, $entity, $candidates, $dedupHash, $confidence, $reason): void {
            DB::table(self::TABLE)->insertOrIgnore([
                'id' => $id,
                'tenant_id' => $tenantId,
                'domain_context' => (string) ($record['domain_context'] ?? 'K-12'),
                'dedup_hash' => $dedupHash,
                'entity_label' => (string) $entity['label'],
                'external_id' => (string) $entity['external_id'],
                'entity_name' => (string) $entity['name'],
                'entity_attributes' => json_encode($entity['attributes'] ?? [], JSON_THROW_ON_ERROR),
                'confidence' => $confidence,
                'candidates' => json_encode($candidates, JSON_THROW_ON_ERROR),
                'provenance' => json_encode($record['provenance'] ?? [], JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'quarantine_reason' => $reason,
                'created_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
        });

        return $id;
    }

    /**
     * The universal candidate-knowledge ledger's other half: a clean
     * resolution (new_entity/merged_duplicate/matched_existing — anything
     * that cleared both the ambiguity and low-confidence gates in
     * `GraphEnrichmentEngine`) is logged here too, immediately as
     * `status='auto_accepted'`, instead of leaving no stored validation
     * status at all for the majority of candidate knowledge. Same table,
     * same dedup-hash/insertOrIgnore discipline as `recordAmbiguous()` —
     * deliberately not a second table, since the research behind this
     * confirmed every real consumer (`listPending()`, the review API)
     * already filters by `status='pending'` and would never surface these.
     *
     * `quarantine_reason` is reused here to carry WHICH resolution path
     * produced the auto-accept (`new_entity`/`merged_duplicate`/
     * `matched_existing`) — a diagnostic category, not a literal "reason
     * this is in quarantine" (it isn't), since the `status` column already
     * says `auto_accepted` unambiguously.
     *
     * @param  array<string, mixed>  $record  same shape as recordAmbiguous()'s
     *         $record, plus a required 'resolution_status' key; 'candidates'
     *         is intentionally omitted (always empty) — there is no
     *         ambiguity for this call to describe.
     */
    public function recordAutoAccepted(array $record, float $confidence): string
    {
        $tenantId = (string) $record['tenant_id'];
        $entity = $record['entity'];

        $dedupHash = hash('sha256', implode('|', [
            $tenantId,
            (string) $entity['label'],
            (string) $entity['external_id'],
            '',
        ]));

        $id = Uuid::uuid4()->toString();

        DB::transaction(function () use ($id, $tenantId, $record, $entity, $dedupHash, $confidence): void {
            DB::table(self::TABLE)->insertOrIgnore([
                'id' => $id,
                'tenant_id' => $tenantId,
                'domain_context' => (string) ($record['domain_context'] ?? 'K-12'),
                'dedup_hash' => $dedupHash,
                'entity_label' => (string) $entity['label'],
                'external_id' => (string) $entity['external_id'],
                'entity_name' => (string) $entity['name'],
                'entity_attributes' => json_encode($entity['attributes'] ?? [], JSON_THROW_ON_ERROR),
                'confidence' => $confidence,
                'candidates' => json_encode([], JSON_THROW_ON_ERROR),
                'provenance' => json_encode($record['provenance'] ?? [], JSON_THROW_ON_ERROR),
                'status' => 'auto_accepted',
                'quarantine_reason' => (string) ($record['resolution_status'] ?? 'new_entity'),
                'reviewed_at' => gmdate('Y-m-d H:i:s'),
                'created_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
        });

        return $id;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listPending(string $tenantId): array
    {
        return DB::table(self::TABLE)
            ->where('tenant_id', $tenantId)
            ->where('status', 'pending')
            ->orderBy('created_at')
            ->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findForTenant(string $tenantId, string $id): ?array
    {
        $row = DB::table(self::TABLE)
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        return $row !== null ? (array) $row : null;
    }
}
