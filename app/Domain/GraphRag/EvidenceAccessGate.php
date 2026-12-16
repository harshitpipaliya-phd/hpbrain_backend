<?php

declare(strict_types=1);

namespace App\Domain\GraphRag;

/**
 * Lightweight role-category gate over already-retrieved evidence — NOT a
 * row-level ACL. hpbrain_knowledge_assets and the memory tables carry no
 * sensitivity/visibility column today (confirmed against
 * tests/Support/BuildsBrainSchema.php's actual CREATE TABLE definitions), so
 * this gate can only act on an item's `sourceType`/originating label, never
 * on a per-row attribute that does not exist.
 *
 * config('graph_rag.access.min_role_category') maps a sourceType OR a graph
 * vocabulary label to the minimum roleCategory allowed to see it. Checking
 * both is load-bearing, not redundant: GraphVocabulary::LABEL_FAMILY puts
 * EsoDefinition (and Learning/KnowledgeAsset) in FAMILY_INTELLIGENCE, so a
 * sensitive row can legitimately be retrieved via TWO different paths with
 * TWO different evidenceTypes — the memory-table row (sourceType
 * 'hpbrain_eso_definitions') AND the same row's graph node (sourceType
 * 'GraphQueryPort::reasoningTrail', provenanceMetadata['originalType'] ===
 * 'EsoDefinition') — the exact same overlap EvidenceOrchestrator's own
 * mapDocument() docblock already documents for other reasons. A floor keyed
 * only on sourceType would silently leave the graph-sourced copy
 * unrestricted; config/graph_rag.php lists both keys for the one rule it
 * ships so neither path leaks what the other blocks.
 *
 * A key with no declared floor is never denied, regardless of roleCategory —
 * this is a scaffold for the one concrete rule shipped in config/graph_rag.php
 * today, not a general-purpose classifier inventing sensitivity that isn't
 * actually in the data model.
 *
 * FAIL CLOSED: a missing roleCategory is ranked as 'viewer' — the lowest
 * rank — matching this initiative's own "fail closed, never broadened"
 * convention (App\Domain\SharedContext\ContextAssembler,
 * KnowledgeAskController), rather than treating an absent caller identity as
 * trusted.
 */
final class EvidenceAccessGate
{
    private const RANK = [
        'viewer' => 0,
        'staff' => 1,
        'admin' => 2,
    ];

    /**
     * @param  array<int, RagEvidenceItem>  $items
     * @return array{items: array<int, RagEvidenceItem>, deniedEvidenceIds: array<int, string>}
     */
    public function apply(array $items, ?string $roleCategory): array
    {
        $floors = (array) config('graph_rag.access.min_role_category', []);

        if ($floors === []) {
            return ['items' => $items, 'deniedEvidenceIds' => []];
        }

        $callerRank = self::RANK[$roleCategory] ?? self::RANK['viewer'];

        $kept = [];
        $deniedEvidenceIds = [];

        foreach ($items as $item) {
            $requiredRank = $this->requiredRank($item, $floors);

            if ($requiredRank !== null && $callerRank < $requiredRank) {
                $deniedEvidenceIds[] = $item->evidenceId;

                continue;
            }

            $kept[] = $item;
        }

        return ['items' => $kept, 'deniedEvidenceIds' => $deniedEvidenceIds];
    }

    /**
     * The stricter of the two floors that can apply to one item: its
     * sourceType, and (when present) its originating graph vocabulary label
     * — the two keys a config rule must list together to cover a row that
     * FAMILY_INTELLIGENCE lets be retrieved both ways. Either, both, or
     * neither may be configured; an unconfigured key never contributes a
     * floor.
     *
     * @param  array<string, string>  $floors
     */
    private function requiredRank(RagEvidenceItem $item, array $floors): ?int
    {
        $originalType = $item->provenanceMetadata['originalType'] ?? null;

        $candidates = array_filter([
            is_string($floors[$item->sourceType] ?? null) ? self::RANK[$floors[$item->sourceType]] ?? null : null,
            is_string($originalType) && is_string($floors[$originalType] ?? null) ? self::RANK[$floors[$originalType]] ?? null : null,
        ], static fn (?int $rank): bool => $rank !== null);

        return $candidates === [] ? null : max($candidates);
    }
}
