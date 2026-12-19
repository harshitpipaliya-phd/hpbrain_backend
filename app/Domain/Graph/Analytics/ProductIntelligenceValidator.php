<?php

declare(strict_types=1);

namespace App\Domain\Graph\Analytics;

/**
 * Validates product-specific graph intelligence across:
 * - K-12: Learning gaps (missing prerequisite/mastery links)
 * - G2G: Business opportunities (agency-to-vendor/program matches)
 * - EB: Organisational dependencies and risks (high-centrality bottlenecks & risk paths)
 */
final class ProductIntelligenceValidator
{
    public function __construct(
        private readonly RelationshipRecommendationService $recommendations,
    ) {}

    /**
     * K-12: Identify learning gaps where a student has low mastery strength or missing
     * prerequisite/outcome links.
     *
     * @param  array<int, array{student_id: string, outcome_id: string, mastery_score: float, attempts: int, days_since_practice: int}>  $records
     * @return array<string, mixed>
     */
    public function validateK12LearningGaps(array $records, float $gapThreshold = 0.5): array
    {
        $gaps = [];

        foreach ($records as $record) {
            $strength = GraphAnalyticsService::calculateRelationshipStrength(
                $record['mastery_score'],
                $record['attempts'],
                $record['days_since_practice'],
            );

            if ($strength < $gapThreshold) {
                $gaps[] = [
                    'student_id' => $record['student_id'],
                    'outcome_id' => $record['outcome_id'],
                    'strength' => $strength,
                    'severity' => $strength < 0.25 ? 'critical' : 'moderate',
                ];
            }
        }

        return [
            'product' => 'K-12',
            'intelligence_type' => 'learning_gaps',
            'evaluated_count' => count($records),
            'gap_count' => count($gaps),
            'gaps' => $gaps,
        ];
    }

    /**
     * G2G: Validate business opportunities from semantic & structural candidate matches.
     *
     * @param  array<int, array{source_id: string, target_id: string, type: string, structural_score: float, semantic_score: float, evidence_ids: array<int, string>}>  $candidates
     * @return array<string, mixed>
     */
    public function validateG2GBusinessOpportunities(array $candidates, float $minConfidence = 0.65): array
    {
        $qualified = [];

        foreach ($candidates as $candidate) {
            $evaluated = $this->recommendations->evaluateCandidate($candidate);
            if ($evaluated['evidence_valid'] && $evaluated['confidence'] >= $minConfidence) {
                $qualified[] = $evaluated;
            }
        }

        return [
            'product' => 'G2G',
            'intelligence_type' => 'business_opportunities',
            'evaluated_count' => count($candidates),
            'qualified_count' => count($qualified),
            'opportunities' => $qualified,
        ];
    }

    /**
     * EB: Validate organisational dependencies and single-point-of-failure risks
     * using centrality scores and dependency edges.
     *
     * @param  array<int, array{id: string, label: string, normalized_degree: float}>  $centralityNodes
     * @return array<string, mixed>
     */
    public function validateEBOrganisationalRisks(array $centralityNodes, float $bottleneckThreshold = 0.75): array
    {
        $bottlenecks = array_values(array_filter(
            $centralityNodes,
            static fn (array $node): bool => $node['normalized_degree'] >= $bottleneckThreshold
        ));

        return [
            'product' => 'EB',
            'intelligence_type' => 'organisational_dependencies_and_risks',
            'evaluated_count' => count($centralityNodes),
            'bottleneck_count' => count($bottlenecks),
            'bottlenecks' => $bottlenecks,
        ];
    }
}
