<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Intelligence\Evaluation;

use App\Domain\Intelligence\Evaluation\QualityBaseline;
use Tests\TestCase;

/**
 * Pure-logic coverage of `QualityBaseline::compare()` — no DB, no HTTP, no
 * fixtures. Mirrors the discipline the K-12 sibling class's own compare()
 * already proves itself against: a metric absent from the current run is
 * ALWAYS `not_measurable`, never silently treated as 0; a gate metric off
 * its required value is ALWAYS `gate_breach` regardless of direction/
 * tolerance; comparisons against a baseline from a different dataset
 * version are `incomparable`, not silently diffed.
 */
final class QualityBaselineTest extends TestCase
{
    public function test_a_metric_missing_from_the_current_run_is_not_measurable_even_with_a_baseline_on_file(): void
    {
        $baseline = new QualityBaseline;

        $report = $baseline->compare([], ['dataset_version' => QualityBaseline::DATASET_VERSION, 'metrics' => ['isolation.case_pass_rate' => 1.0]]);

        $this->assertSame('not_measurable', $report['isolation.case_pass_rate']['status']);
        $this->assertNull($report['isolation.case_pass_rate']['current']);
        // The baseline value is still surfaced for context, never discarded.
        $this->assertSame(1.0, $report['isolation.case_pass_rate']['baseline']);
    }

    public function test_a_metric_with_no_unblock_action_reports_null_not_a_missing_key(): void
    {
        $baseline = new QualityBaseline;

        $report = $baseline->compare([], null);

        // sync.outbox_failed_rate is measurable_today => true with no
        // unblock_action in the registry — the key must still exist, as null.
        $this->assertArrayHasKey('unblock_action', $report['sync.outbox_failed_rate']);
        $this->assertNull($report['sync.outbox_failed_rate']['unblock_action']);
    }

    public function test_a_gated_metric_off_its_required_value_is_a_gate_breach_regardless_of_baseline(): void
    {
        $baseline = new QualityBaseline;

        $report = $baseline->compare(['isolation.case_pass_rate' => 0.9643], null);

        $this->assertSame('gate_breach', $report['isolation.case_pass_rate']['status']);
    }

    public function test_a_gated_metric_exactly_at_its_required_value_is_never_a_gate_breach(): void
    {
        $baseline = new QualityBaseline;

        $report = $baseline->compare(['contract.case_pass_rate' => 1.0], null);

        $this->assertNotSame('gate_breach', $report['contract.case_pass_rate']['status']);
    }

    public function test_the_first_run_with_no_baseline_on_file_is_reported_as_no_baseline_not_unchanged(): void
    {
        $baseline = new QualityBaseline;

        $report = $baseline->compare(['sync.outbox_failed_rate' => 0.0], null);

        $this->assertSame('no_baseline', $report['sync.outbox_failed_rate']['status']);
    }

    public function test_a_down_is_better_metric_regresses_when_it_rises_past_tolerance(): void
    {
        $baseline = new QualityBaseline;
        $stored = ['dataset_version' => QualityBaseline::DATASET_VERSION, 'metrics' => ['sync.outbox_failed_rate' => 0.0]];

        $report = $baseline->compare(['sync.outbox_failed_rate' => 0.5], $stored);

        $this->assertSame('regressed', $report['sync.outbox_failed_rate']['status']);
    }

    public function test_a_down_is_better_metric_improves_when_it_falls_past_tolerance(): void
    {
        $baseline = new QualityBaseline;
        // reasoning.undetermined_rate: direction down, tolerance 0.1.
        $stored = ['dataset_version' => QualityBaseline::DATASET_VERSION, 'metrics' => ['reasoning.undetermined_rate' => 0.5]];

        $report = $baseline->compare(['reasoning.undetermined_rate' => 0.1], $stored);

        $this->assertSame('improved', $report['reasoning.undetermined_rate']['status']);
    }

    public function test_a_delta_within_tolerance_is_unchanged_not_regressed_or_improved(): void
    {
        $baseline = new QualityBaseline;
        // reasoning.source_health_ratio: direction up, tolerance 0.1.
        $stored = ['dataset_version' => QualityBaseline::DATASET_VERSION, 'metrics' => ['reasoning.source_health_ratio' => 0.5]];

        $report = $baseline->compare(['reasoning.source_health_ratio' => 0.55], $stored);

        $this->assertSame('unchanged', $report['reasoning.source_health_ratio']['status']);
    }

    public function test_a_baseline_from_a_different_dataset_version_is_incomparable_not_silently_diffed(): void
    {
        $baseline = new QualityBaseline;
        $stored = ['dataset_version' => '0.0.1', 'metrics' => ['sync.outbox_failed_rate' => 0.9]];

        $report = $baseline->compare(['sync.outbox_failed_rate' => 0.0], $stored);

        $this->assertSame('incomparable', $report['sync.outbox_failed_rate']['status']);
    }

    public function test_every_registered_metric_key_appears_in_every_comparison_report(): void
    {
        $baseline = new QualityBaseline;

        $report = $baseline->compare([], null);

        foreach (array_keys(QualityBaseline::METRICS) as $key) {
            $this->assertArrayHasKey($key, $report, "Metric {$key} missing from compare() output.");
        }
    }

    public function test_every_metric_not_measurable_today_declares_a_real_unblock_action(): void
    {
        foreach (QualityBaseline::METRICS as $key => $spec) {
            if ($spec['measurable_today'] === false) {
                $this->assertArrayHasKey('unblock_action', $spec, "{$key} is measurable_today=false but has no unblock_action.");
                $this->assertNotSame('', trim((string) $spec['unblock_action']), "{$key}'s unblock_action is empty.");
            }
        }
    }

    public function test_every_gated_metric_declares_a_gate_value(): void
    {
        foreach (QualityBaseline::METRICS as $key => $spec) {
            if ($spec['gate'] === true) {
                $this->assertArrayHasKey('gate_value', $spec, "{$key} is gate=true but has no gate_value.");
            }
        }
    }
}
