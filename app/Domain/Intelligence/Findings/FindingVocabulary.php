<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Findings;

/**
 * EB's own copy of the Finding contract vocabulary — same classification
 * values as K-12's and G2G's (next_lms_erp, hp_erp), proved independently
 * here. Unlike those two products, EB already has a 7-question sufficiency
 * gate (App\Domain\Undetermined\SufficiencyCheck) and an 8-category
 * root-cause taxonomy (hpbrain_hypotheses.root_cause_family,
 * config('brain.root_cause_families')) — FindingComposer reuses both
 * directly rather than re-deriving them.
 */
final class FindingVocabulary
{
    public const VALIDATED_FACT = 'VALIDATED_FACT';

    public const HYPOTHESIS = 'HYPOTHESIS';

    public const PREDICTION = 'PREDICTION';

    public const CLASSIFICATIONS = [self::VALIDATED_FACT, self::HYPOTHESIS, self::PREDICTION];

    public const OBSERVATION = 'observation';

    public const STRUCTURAL_INFERENCE = 'structural_inference';

    public const EXPLANATORY_INFERENCE = 'explanatory_inference';

    public const FORECAST = 'forecast';

    public const CLAIM_KINDS = [
        self::OBSERVATION,
        self::STRUCTURAL_INFERENCE,
        self::EXPLANATORY_INFERENCE,
        self::FORECAST,
    ];

    public const TYPE_EXPLANATORY_HYPOTHESIS = 'explanatory_hypothesis';

    public const TYPE_RISK_SIGNAL = 'risk_signal';

    public const TYPE_OPERATIONAL_PATTERN = 'operational_pattern';

    /** A named, closeable absence (GapDetector) or a decision-quality deficiency (DecisionAnalyzer) -- the same conceptual bucket, reused for both. */
    public const TYPE_OPERATIONAL_GAP = 'operational_gap';

    public const FINDING_TYPES = [self::TYPE_EXPLANATORY_HYPOTHESIS, self::TYPE_RISK_SIGNAL, self::TYPE_OPERATIONAL_PATTERN, self::TYPE_OPERATIONAL_GAP];

    public const CONFIDENCE_MEASURED = 'measured';

    public const CONFIDENCE_RULE_BASED = 'rule_based';

    public const CONFIDENCE_AI_ESTIMATE = 'ai_estimate';

    public const CONFIDENCE_UNRECORDED = 'unrecorded';

    public const CONFIDENCE_NONE = 'none';

    public const CONFIDENCE_KINDS = [
        self::CONFIDENCE_MEASURED,
        self::CONFIDENCE_RULE_BASED,
        self::CONFIDENCE_AI_ESTIMATE,
        self::CONFIDENCE_UNRECORDED,
        self::CONFIDENCE_NONE,
    ];

    public const REVIEW_UNREVIEWED = 'unreviewed';

    public const REVIEW_PENDING = 'pending';

    public const REVIEW_CONFIRMED = 'confirmed';

    public const REVIEW_REJECTED = 'rejected';

    public const REVIEW_SUPERSEDED = 'superseded';

    public const REVIEW_NOT_REVIEWABLE = 'not_reviewable';

    public const REVIEW_STATUSES = [
        self::REVIEW_UNREVIEWED,
        self::REVIEW_PENDING,
        self::REVIEW_CONFIRMED,
        self::REVIEW_REJECTED,
        self::REVIEW_SUPERSEDED,
        self::REVIEW_NOT_REVIEWABLE,
    ];

    public const EVIDENCE_NONE = 'none';

    public const EVIDENCE_SUPPORTED = 'supported';

    public const EVIDENCE_MIXED = 'mixed';

    public const EVIDENCE_REFUTED = 'refuted';

    public static function confidenceIsNotCausationNotice(): string
    {
        return 'Confidence describes the strength of evidence for this claim under the stated '
            .'method; it is not evidence that one thing causes another.';
    }
}
