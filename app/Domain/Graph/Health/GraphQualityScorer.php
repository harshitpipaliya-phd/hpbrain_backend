<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

use DateTimeImmutable;

/**
 * Automated Graph Quality Scoring Service.
 *
 * Computes normalized (0-100) quality scores across five dimensions:
 * completeness, accuracy, connectivity, freshness, and evidence availability.
 */
final class GraphQualityScorer
{
    /** @var array<string, float> */
    private const DEFAULT_WEIGHTS = [
        'completeness' => 0.25,
        'accuracy' => 0.20,
        'connectivity' => 0.20,
        'freshness' => 0.15,
        'evidence_availability' => 0.20,
    ];

    /**
     * Score a graph snapshot and return overall score, grade, and dimension breakdown.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $edges
     * @param  array<string, mixed>  $options
     * @return array{
     *     overall_score: float,
     *     grade: string,
     *     dimensions: array{
     *         completeness: float,
     *         accuracy: float,
     *         connectivity: float,
     *         freshness: float,
     *         evidence_availability: float
     *     },
     *     weights: array<string, float>
     * }
     */
    public function score(array $nodes, array $edges, array $options = []): array
    {
        $scanStatus = (string) ($options['scan_status'] ?? ($nodes === [] ? 'empty' : 'complete'));
        $dataSource = (string) ($options['data_source'] ?? 'in_memory');
        $weights = $this->normalizeWeights($options['weights'] ?? self::DEFAULT_WEIGHTS);

        if ($scanStatus === 'unavailable' || $nodes === []) {
            return [
                'overall_score' => null,
                'grade' => 'N/A',
                'data_source' => $dataSource,
                'scan_status' => $scanStatus,
                'scan_completeness' => 0.0,
                'total_scanned_nodes' => 0,
                'total_scanned_relationships' => 0,
                'skipped_records' => (int) ($options['skipped_records'] ?? 0),
                'scoring_methodology' => 'weighted_5_dimension_v1',
                'evidence_coverage' => 0.0,
                'dimensions' => [
                    'completeness' => 0.0,
                    'accuracy' => 0.0,
                    'connectivity' => 0.0,
                    'freshness' => 0.0,
                    'evidence_availability' => 0.0,
                ],
                'weights' => $weights,
            ];
        }

        $requiredFields = is_array($options['required_fields'] ?? null)
            ? $options['required_fields']
            : ['id', 'label', 'name'];
        $staleDays = (int) ($options['stale_days'] ?? 90);
        $asOf = isset($options['as_of']) && $options['as_of'] instanceof DateTimeImmutable
            ? $options['as_of']
            : new DateTimeImmutable();

        $dimensions = [
            'completeness' => $this->scoreCompleteness($nodes, $requiredFields),
            'accuracy' => $this->scoreAccuracy($nodes, $edges),
            'connectivity' => $this->scoreConnectivity($nodes, $edges),
            'freshness' => $this->scoreFreshness($nodes, $staleDays, $asOf),
            'evidence_availability' => $this->scoreEvidenceAvailability($nodes, $edges),
        ];

        $overall = 0.0;
        foreach ($dimensions as $key => $value) {
            $overall += $value * ($weights[$key] ?? 0.0);
        }
        $overall = round($overall, 2);

        return [
            'overall_score' => $overall,
            'grade' => $this->toGrade($overall),
            'data_source' => $dataSource,
            'scan_status' => $scanStatus,
            'scan_completeness' => $scanStatus === 'partial' ? 0.5 : 1.0,
            'total_scanned_nodes' => count($nodes),
            'total_scanned_relationships' => count($edges),
            'skipped_records' => (int) ($options['skipped_records'] ?? 0),
            'scoring_methodology' => 'weighted_5_dimension_v1',
            'evidence_coverage' => $dimensions['evidence_availability'],
            'dimensions' => $dimensions,
            'weights' => $weights,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, string>  $requiredFields
     */
    private function scoreCompleteness(array $nodes, array $requiredFields): float
    {
        if ($nodes === [] || $requiredFields === []) {
            return $nodes === [] ? 0.0 : 100.0;
        }

        $totalChecks = count($nodes) * count($requiredFields);
        $present = 0;

        foreach ($nodes as $node) {
            foreach ($requiredFields as $field) {
                $val = $node[$field] ?? null;
                if ($val !== null && $val !== '') {
                    $present++;
                }
            }
        }

        return round(($present / $totalChecks) * 100, 2);
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $edges
     */
    private function scoreAccuracy(array $nodes, array $edges): float
    {
        $items = array_merge($nodes, $edges);
        if ($items === []) {
            return 0.0;
        }

        $sum = 0.0;
        foreach ($items as $item) {
            $confidence = $item['confidence'] ?? null;
            if (is_numeric($confidence)) {
                $val = (float) $confidence;
                $sum += max(0.0, min(1.0, $val));
            } else {
                // Default baseline confidence when not explicitly flagged as conflicted
                $sum += ! empty($item['has_conflict']) ? 0.3 : 0.85;
            }
        }

        return round(($sum / count($items)) * 100, 2);
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $edges
     */
    private function scoreConnectivity(array $nodes, array $edges): float
    {
        if ($nodes === []) {
            return 0.0;
        }

        $connected = [];
        foreach ($edges as $edge) {
            $source = (string) ($edge['source_id'] ?? $edge['from'] ?? '');
            $target = (string) ($edge['target_id'] ?? $edge['to'] ?? '');
            if ($source !== '') {
                $connected[$source] = true;
            }
            if ($target !== '') {
                $connected[$target] = true;
            }
        }

        $connectedCount = 0;
        foreach ($nodes as $node) {
            $id = (string) ($node['id'] ?? '');
            if ($id !== '' && isset($connected[$id])) {
                $connectedCount++;
            }
        }

        return round(($connectedCount / count($nodes)) * 100, 2);
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     */
    private function scoreFreshness(array $nodes, int $staleDays, DateTimeImmutable $asOf): float
    {
        if ($nodes === []) {
            return 0.0;
        }

        $cutoff = $asOf->modify(sprintf('-%d days', max(1, $staleDays)));
        $fresh = 0;

        foreach ($nodes as $node) {
            $timestamp = $node['verified_at'] ?? $node['updated_at'] ?? null;
            if (! is_string($timestamp) || $timestamp === '') {
                continue;
            }

            try {
                $dt = new DateTimeImmutable($timestamp);
                if ($dt >= $cutoff) {
                    $fresh++;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return round(($fresh / count($nodes)) * 100, 2);
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $edges
     */
    private function scoreEvidenceAvailability(array $nodes, array $edges): float
    {
        $items = array_merge($nodes, $edges);
        if ($items === []) {
            return 0.0;
        }

        $withEvidence = 0;
        foreach ($items as $item) {
            $hasEvidence = ! empty($item['evidence'])
                || ! empty($item['provenance'])
                || ! empty($item['source_document_id'])
                || ! empty($item['evidence_count']);

            if ($hasEvidence) {
                $withEvidence++;
            }
        }

        return round(($withEvidence / count($items)) * 100, 2);
    }

    /**
     * @param  array<string, mixed>  $weights
     * @return array<string, float>
     */
    private function normalizeWeights(array $weights): array
    {
        $clean = [];
        $total = 0.0;
        foreach (self::DEFAULT_WEIGHTS as $key => $default) {
            $val = isset($weights[$key]) && is_numeric($weights[$key]) ? max(0.0, (float) $weights[$key]) : $default;
            $clean[$key] = $val;
            $total += $val;
        }

        if ($total <= 0.0) {
            return self::DEFAULT_WEIGHTS;
        }

        foreach ($clean as $key => $val) {
            $clean[$key] = round($val / $total, 4);
        }

        return $clean;
    }

    private function toGrade(float $score): string
    {
        return match (true) {
            $score >= 90.0 => 'A',
            $score >= 80.0 => 'B',
            $score >= 70.0 => 'C',
            $score >= 60.0 => 'D',
            default => 'F',
        };
    }
}
