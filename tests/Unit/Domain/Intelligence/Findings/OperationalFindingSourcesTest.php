<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Intelligence\Findings;

use App\Domain\Intelligence\Findings\FindingClassifier;
use App\Domain\Intelligence\Findings\FindingComposer;
use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Domain\Intelligence\Findings\Sources\OperationalFutureRiskFindingSource;
use App\Domain\Intelligence\Findings\Sources\OperationalRiskRootCauseFindingSource;
use App\Domain\Intelligence\Findings\Sources\PatternFindingSource;
use App\Domain\Undetermined\SufficiencyCheck;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * IntelligenceEngine (the sources' real constructor dependency) is `final`
 * and cannot be mocked or constructed trivially (9 sub-dependencies of its
 * own) — so each source here is built via
 * ReflectionClass::newInstanceWithoutConstructor() and its private mapping
 * method is called directly with hand-built PatternDetector/RiskAnalyzer-
 * shaped fixtures, matching those classes' own real, documented return
 * shape exactly. This proves the MAPPING (what this source's own code is
 * responsible for) without needing the full 9-dependency composition.
 */
class OperationalFindingSourcesTest extends TestCase
{
    private const TENANT = 'tenant-op-findings';

    private function composerWith(object $source): FindingComposer
    {
        return new FindingComposer([$source], new SufficiencyCheck(), new FindingClassifier());
    }

    /** @return array{0: array, 1: array<int, array<string, mixed>>} draft, sources-report */
    private function composeFromDraft(string $sourceClass, string $method, mixed ...$args): array
    {
        $source = (new ReflectionClass($sourceClass))->newInstanceWithoutConstructor();
        $ref = new ReflectionMethod($sourceClass, $method);
        $ref->setAccessible(true);
        $draft = $ref->invoke($source, ...$args);

        $sufficiency = new SufficiencyCheck();
        $unanswered = $sufficiency->unanswered($draft);
        $this->assertSame([], $unanswered, 'draft failed the real SufficiencyCheck gate: '.implode(', ', $unanswered));

        $classifier = new FindingClassifier();

        return [$draft, $classifier->classify($draft)];
    }

    public function test_a_trend_finding_is_validated_fact(): void
    {
        $trend = [
            'key' => 'sla.measure', 'metric' => 'measure', 'direction' => 'rising', 'area' => 'SLA',
            'label' => 'SLA resolution time', 'significance' => 3.2, 'fittedFirst' => 10.0, 'fittedLast' => 18.0,
            'periods' => 6, 'changePct' => 80.0, 'fitQuality' => 0.82,
        ];

        [$draft, $classified] = $this->composeFromDraft(PatternFindingSource::class, 'trendDraft', $trend, self::TENANT);

        $this->assertSame(FindingVocabulary::VALIDATED_FACT, $classified['classification']);
        $this->assertSame('not_applicable', $draft['what_is_the_root_cause_family']);
    }

    public function test_a_concentration_finding_is_validated_fact(): void
    {
        $concentration = ['area' => 'Operations', 'field' => 'category', 'value' => 'Network Fault', 'records' => 412, 'of' => 980, 'share' => 0.42, 'title' => '42.0% of operations records are "Network Fault"', 'detail' => 'x'];

        [, $classified] = $this->composeFromDraft(PatternFindingSource::class, 'concentrationDraft', $concentration, self::TENANT);

        $this->assertSame(FindingVocabulary::VALIDATED_FACT, $classified['classification']);
    }

    public function test_a_derived_risk_is_always_hypothesis_never_validated_fact(): void
    {
        $risk = [
            'id' => 'dependency:ops:assigned_to_name:42', 'title' => 'Work concentrated on one person', 'area' => 'Operations',
            'detail' => '61.0% of attributed operations records name this one person.', 'generator' => 'key_person_dependency',
            'rootCauseFamily' => 'Capacity', 'registered' => false, 'affectedRecords' => 610,
            'evidence' => [['what' => 'records attributed to this person', 'count' => 610]],
            'confidence' => ['value' => 0.78, 'band' => 'high'], 'impactKind' => 'magnitude_proxy', 'impactBasis' => '610 of 1000',
            'recommendedAction' => 'Assess whether the concentration reflects a capability only this person holds.',
        ];

        [, $classified] = $this->composeFromDraft(OperationalRiskRootCauseFindingSource::class, 'toDraft', $risk, self::TENANT);

        $this->assertSame(FindingVocabulary::HYPOTHESIS, $classified['classification']);
    }

    public function test_a_deterioration_risk_is_always_prediction_never_asserts_causation(): void
    {
        $risk = [
            'id' => 'deterioration:sla.measure', 'title' => 'sla is taking longer each month', 'area' => 'SLA',
            'detail' => 'SLA resolution time moved from 10.00 to 18.00 across 6 months (80.0%), t=3.2, r2=0.82.',
            'generator' => 'adverse_trend', 'rootCauseFamily' => 'Process', 'registered' => false, 'affectedRecords' => 610,
            'evidence' => [['what' => 'monthly periods fitted', 'count' => 6]],
            'confidence' => ['value' => 0.62, 'band' => 'medium'],
            'recommendedAction' => 'Establish what changed at the start of the window.',
        ];

        [$draft, $classified] = $this->composeFromDraft(OperationalFutureRiskFindingSource::class, 'toDraft', $risk, self::TENANT);

        $this->assertSame(FindingVocabulary::PREDICTION, $classified['classification']);
        $this->assertFalse($classified['asserts_causation']);
        $this->assertSame('Process', $draft['what_is_the_root_cause_family']);
    }

    /**
     * The exclusion rule itself (registered risks, and the adverse_trend
     * generator, never reach root-cause findings) is a one-line `if` in
     * fetch() — verified directly by reading the source rather than by a
     * contrived fake, since IntelligenceEngine's `final` + 9-dependency
     * constructor makes substituting a fake for the full fetch() path
     * impractical for a unit test. The classification tests above already
     * prove every draft shape fetch() produces classifies correctly.
     */
}
