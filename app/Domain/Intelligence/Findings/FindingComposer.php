<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Findings;

use App\Domain\Intelligence\Findings\Sources\FindingSource;
use App\Domain\Undetermined\SufficiencyCheck;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * EB's own FindingComposer — the one place this product's orchestration
 * differs structurally from K-12's/G2G's: the sufficiency gate is NOT a
 * re-derived copy, it is EB's own pre-existing
 * App\Domain\Undetermined\SufficiencyCheck::unanswered(), called directly.
 * A draft here IS a `$caseFrame` in that class's own vocabulary — this
 * composer does not reshape it into something else first.
 */
final class FindingComposer
{
    /** @param  array<int, FindingSource>  $sources */
    public function __construct(
        private readonly array $sources,
        private readonly SufficiencyCheck $sufficiency,
        private readonly FindingClassifier $classifier,
    ) {
    }

    /** @return array<int, string> */
    public function sourceKeys(): array
    {
        return array_map(static fn (FindingSource $s) => $s->key(), $this->sources);
    }

    /**
     * @param  array<int, string>  $sourceKeys
     * @param  array<string, mixed>  $filters
     */
    public function compose(array $sourceKeys, array $filters, string $tenantId): array
    {
        if ($tenantId === '') {
            return [
                'findings' => [],
                'undetermined' => [],
                'sources' => [['source' => '*', 'state' => 'access_restricted', 'count' => null, 'explanation' => 'No tenant was resolved for this request.']],
            ];
        }

        $known = $this->sourceKeys();
        $requested = $sourceKeys === [] ? $known : array_values(array_intersect($sourceKeys, $known));
        $unknown = array_diff($sourceKeys, $known);

        $findings = [];
        $undetermined = [];
        $sourceReports = [];
        $seenIds = [];

        foreach ($unknown as $badKey) {
            $sourceReports[] = ['source' => (string) $badKey, 'state' => 'not_applicable', 'count' => null, 'explanation' => 'This is not a registered finding source and was omitted.'];
        }

        foreach ($this->sources as $source) {
            if (! in_array($source->key(), $requested, true)) {
                continue;
            }

            [$report, $drafts] = $this->fetchSafely($source, $filters, $tenantId);
            $sourceReports[] = $report;

            foreach ($drafts as $draft) {
                if ((string) ($draft['tenant_scope']['tenant_id'] ?? '') !== $tenantId) {
                    continue;
                }

                $unanswered = $this->sufficiency->unanswered($draft);

                if ($unanswered !== []) {
                    $undetermined[] = [
                        'source' => $source->key(),
                        'finding_type' => $draft['finding_type'] ?? null,
                        'claim_kind' => $draft['claim_kind'] ?? null,
                        'statement' => $draft['what_changed'] ?? null,
                        'unanswered' => $unanswered,
                        'explanation' => 'There is not yet enough recorded information to answer: '.implode(', ', $unanswered).'.',
                    ];

                    continue;
                }

                $finding = $this->buildFinding($source->key(), $draft);

                if (isset($seenIds[$finding->id])) {
                    continue;
                }

                $seenIds[$finding->id] = true;
                $findings[] = $finding;
            }
        }

        return ['findings' => $findings, 'undetermined' => $undetermined, 'sources' => $sourceReports];
    }

    /** @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>} */
    private function fetchSafely(FindingSource $source, array $filters, string $tenantId): array
    {
        try {
            $result = $source->fetch($filters, $tenantId);
        } catch (Throwable $e) {
            Log::warning('FindingComposer: source threw', ['source' => $source->key(), 'message' => $e->getMessage()]);

            return [['source' => $source->key(), 'state' => 'error', 'count' => null, 'explanation' => 'This source could not be read right now.'], []];
        }

        if (! ($result['available'] ?? false)) {
            return [['source' => $source->key(), 'state' => 'data_unavailable', 'count' => 0, 'explanation' => $result['reason'] ?? 'This source is currently unavailable.'], []];
        }

        $drafts = $result['drafts'] ?? [];

        return [[
            'source' => $source->key(),
            'state' => $drafts === [] ? 'insufficient_data' : 'ok',
            'count' => count($drafts),
            'explanation' => $drafts === [] ? 'No qualifying records were found for this request.' : null,
        ], $drafts];
    }

    private function buildFinding(string $sourceKey, array $draft): Finding
    {
        $classified = $this->classifier->classify($draft);

        $limitations = $draft['limitations'] ?? [];
        if (($draft['confidence'] ?? null) !== null) {
            $limitations[] = FindingVocabulary::confidenceIsNotCausationNotice();
        }
        if ($limitations === []) {
            $limitations[] = 'No specific limitations were recorded for this finding.';
        }

        return new Finding(
            id: $this->idFor($sourceKey, $draft),
            persisted: ($draft['source_ref']['id'] ?? null) !== null,
            tenantScope: $draft['tenant_scope'],
            findingType: $draft['finding_type'],
            claimKind: $draft['claim_kind'],
            classification: $classified['classification'],
            classificationBasis: $classified['basis'],
            statement: (string) $draft['what_changed'],
            confidence: $draft['confidence'],
            confidenceBasis: $draft['confidence_basis'],
            evidence: $draft['evidence'],
            graphPaths: $draft['graph_paths'] ?? [],
            sourceRef: $draft['source_ref'],
            detectedAt: (string) $draft['when_did_it_start'],
            review: $draft['review'],
            limitations: array_values(array_unique($limitations)),
            assertsCausation: $classified['asserts_causation'],
            explanation: $classified['basis']['explanation'],
            // 'not_applicable' is a source-side sentinel satisfying
            // SufficiencyCheck::unanswered()'s non-null requirement for a
            // question that genuinely does not apply (e.g. an observation
            // asserts no cause) — converted back to a clean null here so the
            // public Finding shape never leaks the sentinel string.
            rootCauseFamily: ($draft['what_is_the_root_cause_family'] ?? null) === 'not_applicable' ? null : ($draft['what_is_the_root_cause_family'] ?? null),
        );
    }

    private function idFor(string $sourceKey, array $draft): string
    {
        $sourceId = $draft['source_ref']['id'] ?? null;

        if ($sourceId !== null) {
            return sprintf('fnd:eb:%s:%s', $sourceKey, $sourceId);
        }

        $dedupeKey = $draft['_dedupe_key'] ?? $draft['what_changed'];

        return sprintf('fnd:eb:%s:%s', $sourceKey, sha1((string) $dedupeKey));
    }
}
