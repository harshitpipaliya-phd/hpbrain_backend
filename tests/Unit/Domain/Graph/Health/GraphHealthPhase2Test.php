<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Graph\Health;

use App\Domain\Graph\Health\GraphChangeGovernanceService;
use App\Domain\Graph\Health\LlmGraphRecommendationAdvisor;
use App\Domain\Graph\Health\Neo4jGraphCorrectionWriter;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Types\CypherMap;
use Tests\TestCase;

final class GraphHealthPhase2Test extends TestCase
{
    public function test_correction_writer_respects_writes_enabled_gate_and_applies_and_rolls_back(): void
    {
        config()->set('graph.sync.writes_enabled', false);
        $writerDry = new Neo4jGraphCorrectionWriter(null);
        $dryResult = $writerDry->apply([
            'action' => 'merge_duplicate_entities',
            'proposed_patch' => ['primary_id' => 'n1', 'merge_ids' => ['n2']],
        ]);
        self::assertFalse($dryResult['applied']);
        self::assertSame('dry_run', $dryResult['mode']);

        config()->set('graph.sync.writes_enabled', true);
        $summary = null;
        // One matched row (nodeId=n2, no prior merge/archive state) — an
        // EMPTY result here would mean "nothing matched", which the fixed
        // writer now correctly reports as noop_no_match rather than a false
        // "applied: true" (the exact bug this pass fixed).
        $matchedResult = new SummarizedResult($summary, [
            new CypherMap(['nodeId' => 'n2', 'priorMergedInto' => null, 'priorArchived' => null]),
        ]);

        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::exactly(2))
            ->method('run')
            ->willReturn($matchedResult);

        $governance = new GraphChangeGovernanceService(null, new Neo4jGraphCorrectionWriter($client));
        $governance->propose([
            'id' => 'prop-1',
            'tenant_id' => 't1',
            'product' => 'EB',
            'action' => 'merge_duplicate_entities',
            'target_ids' => ['n1', 'n2'],
            'proposed_patch' => ['primary_id' => 'n1', 'merge_ids' => ['n2']],
        ], 'system', 't1');

        $governance->approve('prop-1', 't1', 'alice');
        $applied = $governance->applyApproved('prop-1', 't1', 'alice');
        self::assertTrue($applied['write_result']['applied']);

        $rolledBack = $governance->rollback('prop-1', 't1', 'alice', 'Revert');
        self::assertSame('rolled_back', $rolledBack['proposal']['status']);
        self::assertTrue($rolledBack['rollback_result']['rolled_back']);
    }

    public function test_llm_advisor_supports_callback_and_fallback(): void
    {
        $fallback = new LlmGraphRecommendationAdvisor(null);
        $res1 = $fallback->advise([['id' => 'r1', 'rationale' => 'Test']]);
        self::assertFalse($res1[0]['ai_enhanced']);

        $llm = new LlmGraphRecommendationAdvisor(
            static fn (string $prompt): string => json_encode([
                'recommendations' => [['id' => 'r1', 'rationale' => 'AI enhanced']],
            ], JSON_THROW_ON_ERROR),
        );
        $res2 = $llm->advise([['id' => 'r1', 'rationale' => 'Test']]);
        self::assertTrue($res2[0]['ai_enhanced']);
    }
}
