<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\GraphRag\EvidenceBudget;
use App\Domain\GraphRag\EvidenceBudgetEnforcer;
use App\Domain\GraphRag\RagEvidenceItem;
use Tests\TestCase;

/**
 * Pure, fixture-only coverage of EvidenceBudgetEnforcer — no DB, no graph,
 * no HTTP. "Trim and still answer": selection always returns a SUBSET of the
 * original array in its ORIGINAL relative order, never a re-ranked one.
 */
final class EvidenceBudgetEnforcerTest extends TestCase
{
    private function enforcer(): EvidenceBudgetEnforcer
    {
        return new EvidenceBudgetEnforcer();
    }

    private function budget(int $maxItems = 20, int $maxTokens = 4000, int $degradedItems = 8): EvidenceBudget
    {
        return new EvidenceBudget(
            maxItems: $maxItems,
            maxTokens: $maxTokens,
            maxRetrievalWallClockMs: 4000,
            maxRoundTripWallClockMs: 15000,
            degradedItems: $degradedItems,
        );
    }

    private function item(string $id, string $type, float $score, string $content = 'x'): RagEvidenceItem
    {
        return new RagEvidenceItem(
            evidenceId: $id,
            evidenceType: $type,
            productId: 'enterprise_brain',
            tenantId: 'tenant-synthetic',
            sourceType: 'test-fixture',
            evidenceContent: $content,
            relevanceScore: $score,
        );
    }

    public function test_under_budget_is_a_no_op(): void
    {
        $items = [
            $this->item('a', 'document_chunk', 0.9),
            $this->item('b', 'graph_fact', 1.0),
        ];

        $outcome = $this->enforcer()->apply($items, $this->budget(), 20);

        self::assertFalse($outcome->truncated);
        self::assertSame([], $outcome->truncationReasons);
        self::assertSame([], $outcome->droppedEvidenceIds);
        self::assertSame($items, $outcome->items);
    }

    public function test_item_count_trim_preserves_original_relative_order(): void
    {
        $a = $this->item('a', 'document_chunk', 0.5);
        $b = $this->item('b', 'graph_fact', 1.0);
        $c = $this->item('c', 'document_chunk', 0.9);
        $d = $this->item('d', 'graph_fact', 1.0);

        // 2 buckets of 2 each, cap=3: base share floor(3/2)=1 each, then the
        // one leftover slot goes to document_chunk (first in iteration
        // order) letting it keep both of its items; graph_fact keeps only
        // its highest-scoring item. Within graph_fact's tie, a stable sort
        // keeps b (earlier in the original array) over d.
        $outcome = $this->enforcer()->apply([$a, $b, $c, $d], $this->budget(), 3);

        self::assertTrue($outcome->truncated);
        self::assertSame(['max_items_exceeded'], $outcome->truncationReasons);
        self::assertSame(['d'], $outcome->droppedEvidenceIds);

        // Original relative order (a, b, c, d) preserved among survivors —
        // never re-sorted by score.
        self::assertSame(['a', 'b', 'c'], array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $outcome->items));
    }

    public function test_fair_share_protects_a_small_bucket_from_being_starved_by_a_large_one(): void
    {
        $small = $this->item('solo', 'context_graph_layer', 1.0);

        $large = [];

        for ($i = 0; $i < 10; $i++) {
            $large[] = $this->item('g'.$i, 'graph_fact', (float) (10 - $i)); // descending scores
        }

        $outcome = $this->enforcer()->apply([$small, ...$large], $this->budget(), 5);

        $ids = array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $outcome->items);

        self::assertContains('solo', $ids, 'the single-item bucket must not be starved by the 10-item bucket');
        self::assertCount(5, $ids);

        // The large bucket's top-4 by score (g0..g3) survive, not the
        // bottom-4 — fair share still orders WITHIN a bucket by relevance.
        self::assertSame(['solo', 'g0', 'g1', 'g2', 'g3'], $ids);
    }

    public function test_token_budget_stops_before_exceeding_the_cap(): void
    {
        $content40Chars = str_repeat('x', 40); // estimateTokens => ceil(40/4) = 10

        $x = $this->item('x', 'document_chunk', 0.9, $content40Chars);
        $y = $this->item('y', 'document_chunk', 0.8, $content40Chars);
        $z = $this->item('z', 'document_chunk', 0.7, $content40Chars);

        // 10 + 10 = 20 fits in 25; adding the third (30) would not.
        $outcome = $this->enforcer()->apply([$x, $y, $z], $this->budget(maxTokens: 25), 20);

        self::assertTrue($outcome->truncated);
        self::assertSame(['token_budget_exceeded'], $outcome->truncationReasons);
        self::assertSame(['z'], $outcome->droppedEvidenceIds);
        self::assertSame(['x', 'y'], array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $outcome->items));
        self::assertSame(20, $outcome->estimatedTokens);
    }

    public function test_both_budgets_combine_their_reasons_and_dropped_ids(): void
    {
        $content40Chars = str_repeat('x', 40);

        $a = $this->item('a', 'document_chunk', 0.9, $content40Chars);
        $b = $this->item('b', 'document_chunk', 0.8, $content40Chars);
        $c = $this->item('c', 'document_chunk', 0.7, $content40Chars);

        // Item cap trims to 2 first (drops c), then the token budget (15)
        // still can't fit both survivors (10 + 10 = 20 > 15), so it drops b too.
        $outcome = $this->enforcer()->apply([$a, $b, $c], $this->budget(maxTokens: 15), 2);

        self::assertTrue($outcome->truncated);
        self::assertSame(['max_items_exceeded', 'token_budget_exceeded'], $outcome->truncationReasons);
        self::assertEqualsCanonicalizing(['b', 'c'], $outcome->droppedEvidenceIds);
        self::assertSame(['a'], array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $outcome->items));
    }

    public function test_initial_reasons_from_the_caller_are_always_disclosed(): void
    {
        $items = [$this->item('a', 'document_chunk', 0.9)];

        $outcome = $this->enforcer()->apply($items, $this->budget(), 20, ['retrieval_wall_clock_exceeded']);

        self::assertTrue($outcome->truncated, 'a caller-supplied reason discloses an overrun even when nothing was actually dropped');
        self::assertSame(['retrieval_wall_clock_exceeded'], $outcome->truncationReasons);
        self::assertSame([], $outcome->droppedEvidenceIds);
        self::assertSame($items, $outcome->items);
    }

    public function test_estimate_tokens_uses_the_four_chars_per_token_heuristic(): void
    {
        self::assertSame(1, EvidenceBudgetEnforcer::estimateTokens('abcd'));
        self::assertSame(2, EvidenceBudgetEnforcer::estimateTokens('abcdefgh'));
        self::assertSame(3, EvidenceBudgetEnforcer::estimateTokens('abcdefghij'));
        self::assertSame(0, EvidenceBudgetEnforcer::estimateTokens(''));
    }
}
