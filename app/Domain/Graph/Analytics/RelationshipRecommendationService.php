<?php

declare(strict_types=1);

namespace App\Domain\Graph\Analytics;

/**
 * Relationship recommendations with confidence scoring, contradiction detection,
 * evidence validation, and approval workflow mechanisms.
 */
final class RelationshipRecommendationService
{
    public const STATUS_DISCOVERED = 'DISCOVERED';
    public const STATUS_EVALUATED = 'EVALUATED';
    public const STATUS_QUARANTINED = 'QUARANTINED';
    public const STATUS_PENDING_APPROVAL = 'PENDING_APPROVAL';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_REJECTED = 'REJECTED';

    /** @var array<string, array<int, string>> */
    private const CONTRADICTORY_PAIRS = [
        'SUPPORTS' => ['CONTRADICTS', 'REFUTES'],
        'CONTRADICTS' => ['SUPPORTS', 'CONFIRMS'],
        'MASTERED' => ['LEARNING_GAP', 'FAILED'],
        'LEARNING_GAP' => ['MASTERED'],
        'DEPENDS_ON' => ['INDEPENDENT_OF'],
    ];

    /**
     * Score and validate a candidate relationship recommendation.
     *
     * @param  array{source_id: string, target_id: string, type: string, structural_score?: float, semantic_score?: float, evidence_ids?: array<int, string>}  $candidate
     * @param  array<int, array{source_id: string, target_id: string, type: string}>  $existingEdges
     * @return array<string, mixed>
     */
    public function evaluateCandidate(array $candidate, array $existingEdges = []): array
    {
        $structural = (float) ($candidate['structural_score'] ?? 0.0);
        $semantic = (float) ($candidate['semantic_score'] ?? 0.0);
        $evidenceIds = $candidate['evidence_ids'] ?? [];
        $evidenceCount = count($evidenceIds);

        $confidence = self::scoreConfidence($structural, $semantic, $evidenceCount);
        $evidenceValid = $evidenceCount > 0;
        $contradictions = $this->detectContradictions($candidate, $existingEdges);

        $status = 'pending';
        if (! $evidenceValid || count($contradictions) > 0) {
            $status = 'quarantined';
        }

        return [
            'source_id' => $candidate['source_id'],
            'target_id' => $candidate['target_id'],
            'type' => $candidate['type'],
            'confidence' => $confidence,
            'evidence_valid' => $evidenceValid,
            'evidence_count' => $evidenceCount,
            'contradictions' => $contradictions,
            'status' => $status,
        ];
    }

    /**
     * Compute weighted confidence score in [0.0, 1.0].
     */
    public static function scoreConfidence(float $structuralScore, float $semanticScore, int $evidenceCount): float
    {
        $s = min(1.0, max(0.0, $structuralScore));
        $m = min(1.0, max(0.0, $semanticScore));
        $e = min(1.0, max(0, $evidenceCount) / 3.0);

        return round(($s * 0.40) + ($m * 0.40) + ($e * 0.20), 4);
    }

    /**
     * Detect contradictions against existing edges for the same entity pair.
     *
     * @param  array{source_id: string, target_id: string, type: string}  $candidate
     * @param  array<int, array{source_id: string, target_id: string, type: string}>  $existingEdges
     * @return array<int, array<string, string>>
     */
    public function detectContradictions(array $candidate, array $existingEdges): array
    {
        $opposites = self::CONTRADICTORY_PAIRS[$candidate['type']] ?? [];
        if ($opposites === []) {
            return [];
        }

        $conflicts = [];
        foreach ($existingEdges as $edge) {
            if (
                $edge['source_id'] === $candidate['source_id']
                && $edge['target_id'] === $candidate['target_id']
                && in_array($edge['type'], $opposites, true)
            ) {
                $conflicts[] = [
                    'existing_type' => $edge['type'],
                    'candidate_type' => $candidate['type'],
                    'reason' => "Candidate {$candidate['type']} contradicts existing {$edge['type']}.",
                ];
            }
        }

        return $conflicts;
    }

    /**
     * Deduplicate candidate recommendations by (source_id, target_id, type).
     *
     * @param  array<int, array{source_id: string, target_id: string, type: string}>  $candidates
     * @return array<int, array<string, mixed>>
     */
    public function deduplicateCandidates(array $candidates): array
    {
        $seen = [];
        $unique = [];

        foreach ($candidates as $candidate) {
            $key = $candidate['source_id'] . '|' . $candidate['target_id'] . '|' . $candidate['type'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $candidate;
        }

        return $unique;
    }

    /**
     * Apply an approval or rejection decision to an evaluated recommendation.
     *
     * @param  array<string, mixed>  $recommendation
     * @return array<string, mixed>
     */
    public function decide(array $recommendation, string $decision, string $reviewerId, string $reason = ''): array
    {
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw new \InvalidArgumentException("Invalid decision: {$decision}");
        }

        if ($decision === 'approved' && ! ($recommendation['evidence_valid'] ?? false)) {
            throw new \DomainException('Cannot approve a relationship recommendation without valid evidence.');
        }

        return [
            ...$recommendation,
            'status' => $decision,
            'reviewed_by' => $reviewerId,
            'review_reason' => $reason,
            'reviewed_at' => gmdate('c'),
        ];
    }
}
