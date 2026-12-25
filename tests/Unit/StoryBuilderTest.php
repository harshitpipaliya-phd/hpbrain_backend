<?php

namespace Tests\Unit;

use App\Domain\Intelligence\StoryBuilder;
use PHPUnit\Framework\TestCase;

class StoryBuilderTest extends TestCase
{
    public function test_it_words_a_condition_from_its_own_numbers(): void
    {
        $card = StoryBuilder::fromSignal('complaint_sla_breach', [
            'breachedCount' => 1266, 'totalCount' => 4479, 'breachShare' => 0.2827, 'thresholdHours' => 24,
        ]);

        $this->assertStringContainsString('1,266 of 4,479', $card['story']);
        $this->assertSame('28%', $card['facts'][0]['value']);
        $this->assertFalse($card['reasonRecorded']);
    }

    public function test_it_says_nothing_when_the_numbers_are_missing(): void
    {
        $this->assertNull(StoryBuilder::fromSignal('complaint_sla_breach', []));
        $this->assertNull(StoryBuilder::fromSignal('unknown_rule', []));
    }
}
