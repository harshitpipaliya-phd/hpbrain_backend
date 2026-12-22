<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reads the real persisted entity population a tenant+label already has in
 * `hpbrain_kg_graph_outbox` — the actual fix for "resolve entities to
 * existing graph IDs" (GraphEnrichmentEngine previously only checked an
 * ephemeral, per-request in-memory array, seeded from nothing).
 *
 * DELIBERATELY NOT `GraphQueryPort`/`GraphProjection`. That interface is the
 * ADR-008 seam for the Graph Explorer's own reads — it composes
 * OrganizationStructureService/FoundationCounts/loop tables and has no idea
 * `hpbrain_kg_graph_outbox` exists. Extending it would silently return
 * nothing for every entity the Enrichment Engine itself ever wrote. This
 * class reads the one table that actually holds them, and nothing else —
 * no Neo4j involved at all, since the outbox is the pre-drain MySQL staging
 * table regardless of `config('graph.driver')`.
 *
 * One bulk query per tenant+label, never per entity — the caller
 * (GraphEnrichmentEngine) is responsible for calling this once per
 * tenant+label per request, not per extracted entity.
 */
final class EnrichmentGraphLookup
{
    /**
     * @return array<string, array<string, mixed>> keyed by "{label}:{entity_id}",
     *         each shaped {label, name, attributes, embedding} — exactly
     *         what EntityResolver::resolve()'s $existingEntities expects,
     *         plus the cached embedding SemanticEntityMatcher needs.
     */
    public function existingEntities(string $tenantId, string $label): array
    {
        try {
            $rows = DB::table('hpbrain_kg_graph_outbox')
                ->where('tenant_id', $tenantId)
                ->where('kind', 'node')
                ->where('label', $label)
                ->get(['entity_id', 'properties']);
        } catch (QueryException|Throwable) {
            // Missing table on a fresh install, or a test building only the
            // tables its own scenario needs — same tolerant pattern
            // GraphOutbox::enqueue() already applies to this exact table.
            return [];
        }

        $existing = [];
        foreach ($rows as $row) {
            if ($row->entity_id === null || $row->entity_id === '') {
                continue;
            }

            $properties = json_decode((string) $row->properties, true) ?? [];
            $existing["{$label}:{$row->entity_id}"] = [
                'label' => $label,
                'name' => $properties['name'] ?? null,
                'attributes' => is_array($properties['attributes'] ?? null) ? $properties['attributes'] : [],
                'embedding' => is_array($properties['embedding'] ?? null) ? $properties['embedding'] : null,
            ];
        }

        return $existing;
    }
}
