<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Findings;

/**
 * EB's own copy of the classification rules — identical in substance to
 * K-12's and G2G's. Confidence never participates.
 */
final class FindingClassifier
{
    /** @return array{classification: string, basis: array{rule: string, explanation: string}, asserts_causation: bool} */
    public function classify(array $draft): array
    {
        $claimKind = $draft['claim_kind'] ?? FindingVocabulary::OBSERVATION;

        return match ($claimKind) {
            FindingVocabulary::FORECAST => [
                'classification' => FindingVocabulary::PREDICTION,
                'basis' => ['rule' => 'forecast_never_fact', 'explanation' => 'This claim is about a future period, so it is reported as a prediction, never a validated fact.'],
                'asserts_causation' => false,
            ],
            FindingVocabulary::EXPLANATORY_INFERENCE => [
                'classification' => FindingVocabulary::HYPOTHESIS,
                'basis' => ['rule' => 'explanation_never_fact', 'explanation' => 'This claim explains WHY something happened, so it stays a hypothesis regardless of confidence or review state.'],
                'asserts_causation' => false,
            ],
            FindingVocabulary::STRUCTURAL_INFERENCE => $this->classifyStructuralInference($draft),
            default => $this->classifyObservation($draft),
        };
    }

    private function classifyStructuralInference(array $draft): array
    {
        $review = $draft['review'] ?? [];
        $confirmed = ($review['status'] ?? null) === FindingVocabulary::REVIEW_CONFIRMED;
        $attributable = (bool) ($review['human_attributable'] ?? true);

        if ($confirmed && $attributable) {
            return [
                'classification' => FindingVocabulary::VALIDATED_FACT,
                'basis' => ['rule' => 'curator_approved', 'explanation' => 'A human reviewer confirmed this, so it is reported as a validated fact.'],
                'asserts_causation' => false,
            ];
        }

        $reason = match (true) {
            ($review['status'] ?? null) === FindingVocabulary::REVIEW_REJECTED => 'rejected_by_curator',
            $confirmed && ! $attributable => 'reviewer_not_attributable',
            default => 'awaiting_curation',
        };

        return [
            'classification' => FindingVocabulary::HYPOTHESIS,
            'basis' => ['rule' => $reason, 'explanation' => 'This structural claim has not been confirmed by an attributable human reviewer.'],
            'asserts_causation' => false,
        ];
    }

    private function classifyObservation(array $draft): array
    {
        $evidence = $draft['evidence'] ?? [];
        $graphPaths = $draft['graph_paths'] ?? [];

        $hasGeneratedEvidence = false;
        $hasUnverifiedDeterministicEvidence = false;

        foreach ($evidence as $item) {
            if (! empty($item['is_generated'])) {
                $hasGeneratedEvidence = true;
            } elseif (empty($item['verified'])) {
                $hasUnverifiedDeterministicEvidence = true;
            }
        }

        $uncuratedHop = null;
        foreach ($graphPaths as $path) {
            foreach ((array) ($path['hops'] ?? []) as $hop) {
                $curation = $hop['curation'] ?? 'unknown';
                if (! in_array($curation, ['approved', 'sql'], true)) {
                    $uncuratedHop = $curation;
                    break 2;
                }
            }
        }

        if ($hasGeneratedEvidence) {
            return $this->demoted('observation_on_generated_evidence', 'Relies on at least one AI-generated evidence item.');
        }

        if ($hasUnverifiedDeterministicEvidence) {
            return $this->demoted('observation_on_unverified_evidence', 'Relies on evidence that has not yet been verified.');
        }

        if ($uncuratedHop !== null) {
            return $this->demoted('observation_over_uncurated_edges', "Walks a graph edge whose provenance is \"{$uncuratedHop}\".");
        }

        return [
            'classification' => FindingVocabulary::VALIDATED_FACT,
            'basis' => ['rule' => 'deterministic_observation', 'explanation' => 'A direct, deterministic measurement over verified evidence.'],
            'asserts_causation' => false,
        ];
    }

    private function demoted(string $rule, string $explanation): array
    {
        return [
            'classification' => FindingVocabulary::HYPOTHESIS,
            'basis' => ['rule' => $rule, 'explanation' => $explanation],
            'asserts_causation' => false,
        ];
    }
}
