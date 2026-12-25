<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Intelligence\Evaluation;

use App\Domain\Intelligence\Evaluation\IntelligenceEvaluationDataset;
use Tests\TestCase;

/**
 * Structural integrity of the contract/isolation dataset itself — no DB, no
 * HTTP. Catches the class of bug a typo in `cases()` would cause (a
 * duplicate id silently shadowing another case in `runContract()`'s results
 * array, or a case missing a field `IntelligenceEvaluationService::runCase()`
 * requires) before it ever reaches a live run.
 */
final class IntelligenceEvaluationDatasetTest extends TestCase
{
    public function test_every_case_id_is_unique(): void
    {
        $ids = array_map(static fn (array $c): string => (string) $c['id'], IntelligenceEvaluationDataset::cases());

        $this->assertSame($ids, array_unique($ids), 'Duplicate case id found in IntelligenceEvaluationDataset::cases().');
    }

    public function test_every_case_declares_the_fields_the_service_dispatch_loop_requires(): void
    {
        foreach (IntelligenceEvaluationDataset::cases() as $case) {
            foreach (['id', 'method', 'path', 'body', 'callerRole', 'scopeTenant', 'expected'] as $field) {
                $this->assertArrayHasKey($field, $case, "Case {$case['id']} is missing required field '{$field}'.");
            }

            $this->assertContains($case['scopeTenant'], ['own', 'other'], "Case {$case['id']} has an unknown scopeTenant.");
            $this->assertContains($case['callerRole'], ['viewer', 'analyst', 'manager', 'admin', 'tenant_admin', 'service'], "Case {$case['id']} has an unknown callerRole.");
            $this->assertStringContainsString('%s', $case['path'], "Case {$case['id']}'s path has no tenant placeholder.");
        }
    }

    public function test_the_dataset_is_not_empty_and_covers_more_than_one_expected_outcome(): void
    {
        $cases = IntelligenceEvaluationDataset::cases();

        $this->assertNotEmpty($cases);

        $expectedOutcomes = array_unique(array_map(static fn (array $c): string => (string) $c['expected'], $cases));
        $this->assertGreaterThan(1, count($expectedOutcomes), 'Every case expects the same outcome — the matrix is not exercising anything.');
    }

    public function test_the_fixture_tenant_ids_are_distinct_and_not_reserved(): void
    {
        $this->assertNotSame(IntelligenceEvaluationDataset::PRIMARY_TENANT, IntelligenceEvaluationDataset::SECONDARY_TENANT);

        $reserved = ['platform', '*', 'global', 'system', 'all', 'default'];
        $this->assertNotContains(strtolower(IntelligenceEvaluationDataset::PRIMARY_TENANT), $reserved);
        $this->assertNotContains(strtolower(IntelligenceEvaluationDataset::SECONDARY_TENANT), $reserved);
    }
}
