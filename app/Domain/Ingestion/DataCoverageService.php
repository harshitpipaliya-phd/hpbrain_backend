<?php

declare(strict_types=1);

namespace App\Domain\Ingestion;

use App\Domain\Graph\GraphQueryPort;
use App\Domain\Graph\GraphVocabulary;
use App\Domain\Operations\OperationalIntelligence;
use App\Domain\Universal\EntityResolver;
use App\Repositories\DataSourceRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * FIVE SEPARATE ANSWERS TO "HOW MUCH OF THIS TENANT'S DATA DOES THE BRAIN
 * ACTUALLY SEE", NEVER COLLAPSED INTO ONE PERCENTAGE.
 *
 * ═════════════════════════════════════════════════════════════════════════════
 * REUSED, NOT RECOMPUTED
 *
 * Every number below already exists somewhere in the codebase before this
 * class runs. Field presence per dataset is OperationalIntelligence's own
 * probe set (`fields.timeline`, `fields.status`, …) — the same numbers
 * OrganizationScorecard::dataCoverage() already folds into one weighted
 * score. Entity mapping is EntityResolver's own registry. Import row counts
 * are hpbrain_import_jobs, written by the ingestion pipeline itself. This
 * class queries none of the underlying tables OperationalIntelligence already
 * reads — it takes that engine's own payload and re-groups it under five
 * headings, plus reads the two tables (hpbrain_import_jobs,
 * hpbrain_data_sources) nothing upstream already exposes as a dashboard.
 *
 * ═════════════════════════════════════════════════════════════════════════════
 * WHY FIVE, AND WHY THEY DO NOT COLLAPSE INTO ONE
 *
 *   SOURCE DISCOVERY asks: does the Brain know where to look at all? A
 *   universal entity can be fully mapped with zero rows ever imported.
 *
 *   RECORD PROCESSING asks: of what was actually submitted to an import job,
 *   how much did the pipeline get through? A stalled or partially-failed
 *   job is a processing gap even when the source is perfectly mapped.
 *
 *   FIELD COMPLETENESS asks: of the rows that landed, how many of this
 *   engine's recognised fields are populated? A fully-processed dataset can
 *   still carry no status column.
 *
 *   DATA QUALITY asks a different question again: of the rows an import job
 *   actually processed, how many were clean versus errored or flagged as a
 *   duplicate? A dataset can be 100% field-complete and still be half
 *   duplicate rows from a re-run that was never deduplicated.
 *
 *   FRESHNESS asks how recently each of the first four answers was last true.
 *   A well-mapped, fully-processed, field-complete, clean dataset that has
 *   not received a row in eight months is not the same finding as one
 *   updated an hour ago, even though the first four numbers agree.
 *
 * Conflating any two of these is exactly how a dashboard ends up claiming
 * 100% coverage for a tenant whose only connected source has not synced
 * since onboarding — which this class is built not to do.
 */
final class DataCoverageService
{
    /** A configured source with no sync in this many days is reported stale. */
    private const STALE_AFTER_DAYS = 7;

    /**
     * GraphVocabulary label => the GraphQueryPort::summary() key that counts
     * it, where one exists. A label absent from this map (Organization,
     * Standard, Subject, Hypothesis) is not something summary() counts at
     * all — graphSparsity() reports that honestly as `unmeasured` rather
     * than guessing a count from elsewhere.
     */
    private const LABEL_SUMMARY_KEY = [
        'Department'     => 'departments',
        'Person'         => 'people',
        'Student'        => 'students',
        'Dataset'        => 'datasets',
        'Signal'         => 'signals',
        'Evidence'       => 'evidence',
        'Case'           => 'cases',
        'Recommendation' => 'recommendations',
        'Decision'       => 'decisions',
        'Capability'     => 'capabilities',
    ];

    /**
     * The branches overview() will actually draw when asked for all of them.
     * Matches the `include` list every other GraphRAG caller in this app
     * already passes (AiWorkspaceController, AnalyticsController,
     * OperationalIntelligenceController, OrganizationIntelligenceController),
     * plus 'evidence' — omitted by those callers for their own reasons, but
     * this report is specifically about which labels overview() can reach,
     * so it asks for every loop branch overview() knows how to draw.
     */
    private const OVERVIEW_INCLUDE = ['signals', 'evidence', 'cases', 'recommendations', 'decisions', 'capabilities'];

    /**
     * Entities a source system may legitimately not have (EntityMappingSeeder
     * marks Student `optional`: students arrive by import, not ERP mapping).
     * Unmapped optional entities are listed but never counted as a gap.
     */
    private const OPTIONAL_ENTITIES = ['Student'];

    /** Consumer progress older than this is not evidence that events are being consumed. */
    private const CONSUMER_RECENT_HOURS = 24;

    private const OUTBOX_STATUSES = ['PENDING', 'SENT', 'FAILED'];

    /** Import statuses that mean a job is not finished. */
    private const IN_FLIGHT_STATUSES = ['queued', 'processing'];


    public function __construct(
        private readonly EntityResolver $resolver,
        private readonly OperationalIntelligence $operations,
        private readonly DataSourceRepository $sources,
        private readonly GraphQueryPort $graph,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function forTenant(string $tenantId, bool $fresh = false): array
    {
        $ops = $this->operations->forTenant($tenantId, $fresh);
        $configuredSources = $this->sources->list($tenantId, false);
        $recordProcessing = $this->recordProcessing($tenantId);
        $computedAt = gmdate('c');

        return [
            'tenantId' => $tenantId,
            'computedAt' => $computedAt,
            'sourceDiscovery' => $this->sourceDiscovery($tenantId, $configuredSources),
            'recordProcessing' => $recordProcessing,
            'fieldCompleteness' => $this->fieldCompleteness($ops),
            'dataQuality' => $this->dataQuality($recordProcessing),
            'freshness' => $this->freshness($ops, $configuredSources),
            // A SIXTH axis, deliberately not blended into the five above: those
            // are all SQL-side measures of what was imported. This one is the
            // graph's own view — which GraphVocabulary labels this tenant's
            // graph can actually reach — and it answers a different question
            // ("is this subgraph worth grounding a GraphRAG narrative on?"),
            // not a restatement of fieldCompleteness in graph form.
            'graphSparsity' => $this->graphSparsity($tenantId),
            // The end-to-end route a row travels, one honest status per stage.
            // Purely additive: every key above is untouched.
            'pipeline' => $this->pipeline($tenantId, $configuredSources, $recordProcessing, $computedAt),
            'definitions' => [
                'sourceDiscovery' => 'Universal entities this tenant has mapped, and sources configured in the source registry. Connection status only — a mapped entity may still carry zero imported rows.',
                'recordProcessing' => 'Of the rows submitted across every import job this tenant has run, the share the pipeline actually processed, and how that processed set split into successes, failures and duplicates.',
                'fieldCompleteness' => 'For each connected operational dataset, the share of this engine\'s recognised fields (timeline, status, owner, category, …) that carry a value on at least one row.',
                'dataQuality' => 'Of the rows an import job actually processed (not of what was merely submitted), the share that were clean versus errored or treated as a duplicate.',
                'freshness' => 'How long ago each dataset last received a row, and how long ago each configured source last completed a sync.',
                'graphSparsity' => 'For each label GraphQueryPort/GraphVocabulary can draw, whether this tenant\'s graph actually has populated, reachable nodes for it (vs. zero rows, or rows that exist but are not reachable from the graph overview) — the data-quality check worth running before trusting a GraphRAG narrative built on that label.',
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $configuredSources
     * @return array<string, mixed>
     */
    private function sourceDiscovery(string $tenantId, array $configuredSources): array
    {
        $mapped = $this->resolver->mappedEntities($tenantId);
        $unmapped = array_values(array_diff(EntityResolver::ENTITIES, $mapped));
        $total = count(EntityResolver::ENTITIES);

        $active = array_values(array_filter($configuredSources, fn (array $s): bool => (bool) ($s['is_active'] ?? false)));

        return [
            'universalEntities' => [
                'total' => $total,
                'mapped' => count($mapped),
                'mappedEntities' => $mapped,
                'unmappedEntities' => $unmapped,
                'coveragePct' => $total > 0 ? round(count($mapped) / $total * 100, 1) : null,
            ],
            'configuredSources' => array_map(fn (array $s): array => [
                'sourceKey' => $s['source_key'] ?? null,
                'displayName' => $s['display_name'] ?? null,
                'sourceType' => $s['source_type'] ?? null,
                'universalEntity' => $s['universal_entity'] ?? null,
                'isActive' => (bool) ($s['is_active'] ?? false),
                'lastSyncedAt' => $s['last_synced_at'] ?? null,
            ], $configuredSources),
            'configuredSourceCount' => count($configuredSources),
            'activeSourceCount' => count($active),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function recordProcessing(string $tenantId): array
    {
        if (! Schema::hasTable('hpbrain_import_jobs')) {
            return ['supported' => false, 'reason' => 'No import job table exists on this installation.'];
        }

        $rows = DB::table('hpbrain_import_jobs')->where('tenant_id', $tenantId)->get();

        if ($rows->isEmpty()) {
            return ['supported' => false, 'reason' => 'No import job has been run for this tenant yet.', 'byStatus' => []];
        }

        $totalRows = (int) $rows->sum('total_rows');
        $processedRows = (int) $rows->sum('processed_rows');
        $successCount = (int) $rows->sum('success_count');
        $errorCount = (int) $rows->sum('error_count');
        $duplicateCount = (int) $rows->sum('duplicate_count');

        $lastSuccessful = $rows
            ->filter(fn ($r) => in_array((string) $r->status, ['completed', 'completed_with_errors'], true) && $r->completed_date !== null)
            ->sortByDesc('completed_date')
            ->first();

        $exclusionSamples = [];
        foreach ($rows as $row) {
            $report = json_decode((string) ($row->error_report ?? '[]'), true);
            if (! is_array($report)) {
                continue;
            }

            foreach (array_slice($report, 0, 3) as $entry) {
                $exclusionSamples[] = is_array($entry) ? (string) ($entry['message'] ?? json_encode($entry)) : (string) $entry;
            }
        }

        return [
            'supported' => true,
            'totalJobs' => $rows->count(),
            'byStatus' => $rows->groupBy('status')->map->count()->all(),
            'totalRowsSubmitted' => $totalRows,
            'rowsProcessed' => $processedRows,
            'rowsSucceeded' => $successCount,
            'rowsFailed' => $errorCount,
            'rowsDuplicate' => $duplicateCount,
            'processingCoveragePct' => $totalRows > 0 ? round($processedRows / $totalRows * 100, 1) : null,
            'lastSuccessfulImportAt' => $lastSuccessful->completed_date ?? null,
            'exclusionSamples' => array_slice(array_values(array_unique($exclusionSamples)), 0, 10),
        ];
    }

    /**
     * @param  array<string, mixed>  $ops
     * @return array<string, mixed>
     */
    private function fieldCompleteness(array $ops): array
    {
        if (($ops['support']['records'] ?? false) !== true) {
            return ['supported' => false, 'reason' => 'No operational records exist to measure field completeness over.', 'datasets' => []];
        }

        $datasets = [];

        foreach ((array) ($ops['datasets'] ?? []) as $d) {
            $fields = (array) ($d['fields'] ?? []);
            $present = count(array_filter($fields, fn ($v): bool => $v === true));
            $total = count($fields);

            $datasets[] = [
                'dataset' => $d['dataset'] ?? null,
                'label' => $d['label'] ?? null,
                'records' => $d['records'] ?? 0,
                'fieldsPresent' => $present,
                'fieldsTotal' => $total,
                'completenessPct' => $total > 0 ? round($present / $total * 100, 1) : null,
                'missingFields' => array_keys(array_filter($fields, fn ($v): bool => $v === false)),
            ];
        }

        $withScore = array_values(array_filter($datasets, fn (array $d): bool => $d['completenessPct'] !== null));

        return [
            'supported' => true,
            'overallPct' => $withScore === []
                ? null
                : round(array_sum(array_column($withScore, 'completenessPct')) / count($withScore), 1),
            'datasets' => $datasets,
        ];
    }

    /**
     * @param  array<string, mixed>  $recordProcessing
     * @return array<string, mixed>
     */
    private function dataQuality(array $recordProcessing): array
    {
        if (($recordProcessing['supported'] ?? false) !== true) {
            return ['supported' => false, 'reason' => $recordProcessing['reason'] ?? 'No processed rows exist to assess quality from.'];
        }

        $processed = (int) $recordProcessing['rowsProcessed'];

        return [
            'supported' => $processed > 0,
            'reason' => $processed > 0 ? null : 'Import jobs exist for this tenant but none has processed a row yet.',
            'cleanRatePct' => $processed > 0 ? round($recordProcessing['rowsSucceeded'] / $processed * 100, 1) : null,
            'errorRatePct' => $processed > 0 ? round($recordProcessing['rowsFailed'] / $processed * 100, 1) : null,
            'duplicateRatePct' => $processed > 0 ? round($recordProcessing['rowsDuplicate'] / $processed * 100, 1) : null,
            'exclusionSamples' => $recordProcessing['exclusionSamples'] ?? [],
        ];
    }

    /**
     * @param  array<string, mixed>  $ops
     * @param  array<int, array<string, mixed>>  $configuredSources
     * @return array<string, mixed>
     */
    private function freshness(array $ops, array $configuredSources): array
    {
        $datasets = [];

        foreach ((array) ($ops['datasets'] ?? []) as $d) {
            $lastIngested = $d['lastIngestedAt'] ?? null;

            $datasets[] = [
                'dataset' => $d['dataset'] ?? null,
                'label' => $d['label'] ?? null,
                'earliest' => $d['earliest'] ?? null,
                'latest' => $d['latest'] ?? null,
                'lastIngestedAt' => $lastIngested,
                'spanDays' => $d['spanDays'] ?? null,
                'daysSinceLastIngest' => $this->daysSince($lastIngested),
            ];
        }

        $sources = array_map(fn (array $s): array => [
            'sourceKey' => $s['source_key'] ?? null,
            'lastSyncedAt' => $s['last_synced_at'] ?? null,
            'daysSinceLastSync' => $this->daysSince($s['last_synced_at'] ?? null),
            'isStale' => $this->isStale($s['last_synced_at'] ?? null),
        ], $configuredSources);

        return ['datasets' => $datasets, 'configuredSources' => $sources, 'staleAfterDays' => self::STALE_AFTER_DAYS];
    }

    private function daysSince(?string $timestamp): ?int
    {
        if ($timestamp === null || $timestamp === '') {
            return null;
        }

        $parsed = strtotime($timestamp);

        return $parsed === false ? null : (int) floor((time() - $parsed) / 86400);
    }

    private function isStale(?string $lastSyncedAt): ?bool
    {
        $days = $this->daysSince($lastSyncedAt);

        return $days === null ? null : $days > self::STALE_AFTER_DAYS;
    }

    /**
     * The graph half of coverage: of every label GraphVocabulary declares,
     * which ones this tenant's graph actually has populated, reachable nodes
     * for — read through GraphQueryPort::summary() (the authoritative,
     * unbudgeted count per loop/foundation table) and ::overview() (whether
     * the graph's own top-level walk actually draws that label as a branch,
     * which is a different question from "does a row exist" — Hypothesis
     * has no top-level branch at all today; it is only ever reached by
     * expanding an existing Case).
     *
     * NEVER FAILS THE WHOLE REPORT. A graph backend hiccup (Neo4j down, a
     * slow tenant query) degrades this one axis to `supported: false` with
     * the reason named, exactly like recordProcessing()/dataQuality() above
     * degrade when their own tables are empty — the other five axes are
     * still worth reading.
     *
     * @return array<string, mixed>
     */
    private function graphSparsity(string $tenantId): array
    {
        try {
            $summary = $this->graph->summary($tenantId);
            $overview = $this->graph->overview($tenantId, 1, self::OVERVIEW_INCLUDE);
        } catch (Throwable $e) {
            return [
                'supported' => false,
                'reason' => 'The graph backend could not be read: '.$e->getMessage(),
                'labels' => [],
            ];
        }

        $reachable = [];

        foreach ((array) ($overview['nodes'] ?? []) as $node) {
            $label = (string) ($node['groupOf'] ?? $node['label'] ?? '');

            if ($label !== '') {
                $reachable[$label] = true;
            }
        }

        $truncatedByKind = [];

        foreach ((array) ($overview['truncated'] ?? []) as $t) {
            $truncatedByKind[(string) ($t['kind'] ?? '')] = $t;
        }

        $labels = [];

        foreach (array_keys(GraphVocabulary::LABEL_FAMILY) as $label) {
            // The root itself — every other node hangs off it or does not
            // appear at all, so scoring it as a branch would be scoring the
            // trunk by whether it has itself as a leaf.
            if ($label === 'Organization') {
                $labels[] = [
                    'label' => $label,
                    'family' => GraphVocabulary::family($label),
                    'nodeCount' => 1,
                    'reachableFromOverview' => true,
                    'status' => 'root',
                    'note' => 'The tenant itself — the root every other node connects through, not a branch scored for sparsity.',
                ];

                continue;
            }

            $summaryKey = self::LABEL_SUMMARY_KEY[$label] ?? null;
            $count = $summaryKey !== null ? (int) ($summary[$summaryKey] ?? 0) : null;
            $isReachable = isset($reachable[$label]);

            $status = match (true) {
                $count === null => 'unmeasured',
                $count === 0 => 'no_data',
                $isReachable => 'populated_and_connected',
                default => 'populated_but_disconnected',
            };

            $labels[] = [
                'label' => $label,
                'family' => GraphVocabulary::family($label),
                'nodeCount' => $count,
                'reachableFromOverview' => $isReachable,
                'status' => $status,
                'truncated' => $truncatedByKind[$label] ?? null,
                'note' => match ($status) {
                    'unmeasured' => 'GraphQueryPort::summary() exposes no count for this label, and it has no top-level overview() branch — only reachable by expanding an existing node that leads to it.',
                    'no_data' => 'Zero rows for this tenant. The label is declared but the graph has nothing to draw.',
                    'populated_but_disconnected' => 'Rows exist, but overview()\'s top-level walk never reaches this label — a narrative grounded on it from the top level would find nothing even though the data is real.',
                    default => null,
                },
            ];
        }

        $scored = array_values(array_filter($labels, fn (array $l): bool => $l['status'] !== 'root'));
        $populated = array_values(array_filter($scored, fn (array $l): bool => $l['status'] === 'populated_and_connected'));
        $isolated = array_values(array_filter($scored, fn (array $l): bool => in_array($l['status'], ['no_data', 'unmeasured', 'populated_but_disconnected'], true)));

        return [
            'supported' => true,
            'totalLabels' => count($scored),
            'populatedLabels' => count($populated),
            'isolatedLabels' => count($isolated),
            'isolatedLabelNames' => array_column($isolated, 'label'),
            'coveragePct' => count($scored) > 0 ? round(count($populated) / count($scored) * 100, 1) : null,
            'labels' => $labels,
        ];
    }

    // ═════════════════════════════════════════════════════════════════════════
    // PIPELINE — one status per stage a row travels through
    // ═════════════════════════════════════════════════════════════════════════

    /**
     * Eight stages, source → api, each with a status and its evidence. Health
     * COUNTS stages; it is never a percentage, because "5 of 8 stages ok"
     * is a fact and "62%" would invite reading it as a score.
     *
     * EACH STAGE IS GUARDED ON ITS OWN. One failing probe degrades only that
     * stage to `unverified`, carrying the exception CLASS and nothing else —
     * a message can carry a DSN, a host or a credential.
     *
     * @param  array<int, array<string, mixed>>  $configuredSources
     * @param  array<string, mixed>  $recordProcessing
     * @return array{stages: array<int, array<string, mixed>>, health: array<string, mixed>}
     */
    private function pipeline(string $tenantId, array $configuredSources, array $recordProcessing, string $computedAt): array
    {
        $stages = [
            $this->guarded('source', 'Source', fn (): array => $this->stageSource($tenantId)),
            $this->guarded('connection', 'Connection', fn (): array => $this->stageConnection($configuredSources)),
            $this->guarded('mapping', 'Mapping', fn (): array => $this->stageMapping($tenantId, $configuredSources)),
            $this->guarded('import', 'Import', fn (): array => $this->stageImport($recordProcessing)),
            $this->guarded('storage', 'Storage', fn (): array => $this->stageStorage($tenantId, $recordProcessing)),
            $this->guarded('intelligence', 'Intelligence', fn (): array => $this->stageIntelligence($tenantId)),
            $this->guarded('graph', 'Graph', fn (): array => $this->stageGraph($tenantId)),
            $this->guarded('api', 'API', fn (): array => $this->result(
                'ok',
                'This response was computed by the API for this organization just now.',
                [$this->ev('computedAt', $computedAt)],
            )),
        ];

        $count = fn (string $status): int => count(array_filter($stages, fn (array $s): bool => $s['status'] === $status));
        $notApplicable = $count('not_applicable');
        $unverified = $count('unverified');
        $notConfigured = $count('not_configured');

        return [
            'stages' => $stages,
            'health' => [
                'healthy' => $count('ok'),
                'attention' => $count('attention'),
                'broken' => $count('broken'),
                'pending' => $count('pending'),
                'unverified' => $unverified,
                'notApplicable' => $notApplicable,
                'countedStages' => count($stages) - $notApplicable - $unverified - $notConfigured,
                'totalStages' => count($stages),
                'basis' => 'Counts stages, not rows or percentages. Stages that are not applicable, unverified or not configured are excluded from countedStages.',
            ],
        ];
    }

    /**
     * @param  callable(): array{status: string, summary: string, evidence: array<int, array<string, mixed>>}  $probe
     * @return array<string, mixed>
     */
    private function guarded(string $key, string $label, callable $probe): array
    {
        try {
            $r = $probe();
        } catch (Throwable $e) {
            $r = $this->result(
                'unverified',
                'This stage could not be verified; the probe failed.',
                [$this->ev('error', $e::class, 'Exception class only; the message is withheld.')],
            );
        }

        return ['key' => $key, 'label' => $label] + $r;
    }

    /**
     * @param  array<int, array<string, mixed>>  $evidence
     * @return array{status: string, summary: string, evidence: array<int, array<string, mixed>>}
     */
    private function result(string $status, string $summary, array $evidence): array
    {
        return ['status' => $status, 'summary' => $summary, 'evidence' => $evidence];
    }

    /** @return array<string, mixed> */
    private function ev(string $label, string|int|float|null $value, ?string $note = null): array
    {
        return $note === null ? ['label' => $label, 'value' => $value] : ['label' => $label, 'value' => $value, 'note' => $note];
    }

    /** @return array<string, mixed> */
    private function stageSource(string $tenantId): array
    {
        $mapped = $this->resolver->mappedEntities($tenantId);
        $required = array_values(array_diff(EntityResolver::ENTITIES, self::OPTIONAL_ENTITIES));
        $missingRequired = array_values(array_diff($required, $mapped));
        $unmappedOptional = array_values(array_intersect(array_diff(EntityResolver::ENTITIES, $mapped), self::OPTIONAL_ENTITIES));

        $evidence = [
            $this->ev('mappedEntities', count($mapped), 'of '.count(EntityResolver::ENTITIES).' universal entities'),
            $this->ev('requiredEntities', count($required)),
            $this->ev('unmappedRequired', $missingRequired === [] ? 'none' : implode(', ', $missingRequired)),
        ];
        foreach ($unmappedOptional as $name) {
            $evidence[] = $this->ev('unmappedOptional', $name, 'Optional: not counted as a gap.');
        }

        if ($mapped === []) {
            return $this->result('not_configured', 'No source mapping exists for this organization.', $evidence);
        }

        return $missingRequired === []
            ? $this->result('ok', 'Every required entity is mapped to a source.', $evidence)
            : $this->result('attention', count($missingRequired).' required entity mappings are missing.', $evidence);
    }

    /**
     * @param  array<int, array<string, mixed>>  $configuredSources
     * @return array<string, mixed>
     */
    private function stageConnection(array $configuredSources): array
    {
        $active = array_values(array_filter($configuredSources, fn (array $s): bool => (bool) ($s['is_active'] ?? false)));
        $stale = 0;
        $neverSynced = 0;
        $latest = null;

        foreach ($active as $s) {
            $last = $s['last_synced_at'] ?? null;
            if ($last === null || $last === '') {
                $neverSynced++;

                continue;
            }
            if ($this->isStale((string) $last) === true) {
                $stale++;
            }
            if ($latest === null || strtotime((string) $last) > strtotime($latest)) {
                $latest = (string) $last;
            }
        }

        $evidence = [
            $this->ev('configuredSources', count($configuredSources)),
            $this->ev('activeSources', count($active)),
            $this->ev('lastSyncedAt', $latest),
            $this->ev('staleSources', $stale, 'No sync in over '.self::STALE_AFTER_DAYS.' days.'),
            $this->ev('neverSyncedSources', $neverSynced),
            $this->ev('check', 'registry state only', 'No live connection test is performed.'),
        ];

        if ($configuredSources === []) {
            return $this->result('not_configured', 'No data source is configured (registry state only).', $evidence);
        }

        return ($stale + $neverSynced) > 0
            ? $this->result('attention', 'Some active sources are stale or have never synced (registry state only).', $evidence)
            : $this->result('ok', 'Configured sources have synced recently (registry state only, not a live test).', $evidence);
    }

    /**
     * @param  array<int, array<string, mixed>>  $configuredSources
     * @return array<string, mixed>
     */
    private function stageMapping(string $tenantId, array $configuredSources): array
    {
        $mapped = $this->resolver->mappedEntities($tenantId);
        $unmapped = array_values(array_diff(EntityResolver::ENTITIES, $mapped));
        $requiredUnmapped = array_values(array_diff($unmapped, self::OPTIONAL_ENTITIES));

        $evidence = [
            $this->ev('mappedCount', count($mapped)),
            $this->ev('mappedEntities', $mapped === [] ? 'none' : implode(', ', $mapped)),
            $this->ev('unmappedEntities', $unmapped === [] ? 'none' : implode(', ', $unmapped), 'Unmapped does not mean the source has no data for it.'),
            $this->ev('sourcesBoundToEntity', count(array_filter($configuredSources, fn (array $s): bool => ($s['universal_entity'] ?? null) !== null))),
        ];

        if ($mapped === []) {
            return $this->result('not_configured', 'No entity is mapped to a source table.', $evidence);
        }

        return $requiredUnmapped === []
            ? $this->result('ok', count($mapped).' entities are mapped; none of the required ones is missing.', $evidence)
            : $this->result('attention', count($mapped).' entities are mapped; '.count($requiredUnmapped).' required ones are not.', $evidence);
    }

    /**
     * @param  array<string, mixed>  $rp
     * @return array<string, mixed>
     */
    private function stageImport(array $rp): array
    {
        if (($rp['supported'] ?? false) !== true) {
            return $this->result('not_configured', 'No import job has been run.', [$this->ev('jobs', 0, (string) ($rp['reason'] ?? ''))]);
        }

        $by = array_map('intval', (array) ($rp['byStatus'] ?? []));
        $failedJobs = (int) ($by['failed'] ?? 0);
        $previewed = (int) ($by['previewed'] ?? 0);
        $inFlight = array_sum(array_intersect_key($by, array_flip(self::IN_FLIGHT_STATUSES)));
        $rowsFailed = (int) ($rp['rowsFailed'] ?? 0);

        $evidence = [$this->ev('jobs', (int) $rp['totalJobs'])];
        foreach ($by as $status => $n) {
            $evidence[] = $this->ev('jobs.'.$status, $n);
        }
        array_push(
            $evidence,
            $this->ev('rowsSubmitted', (int) $rp['totalRowsSubmitted']),
            $this->ev('rowsProcessed', (int) $rp['rowsProcessed']),
            $this->ev('rowsFailed', $rowsFailed),
            $this->ev('stuckJobs', $inFlight + $previewed, 'queued, processing or previewed'),
        );

        return match (true) {
            $failedJobs > 0 => $this->result('broken', $failedJobs.' import job(s) failed.', $evidence),
            $previewed > 0 || $rowsFailed > 0 => $this->result('attention', 'Import jobs are awaiting confirmation or reported failed rows.', $evidence),
            $inFlight > 0 => $this->result('pending', $inFlight.' import job(s) are queued or still processing.', $evidence),
            default => $this->result('ok', 'Import jobs completed without failed rows.', $evidence),
        };
    }

    /**
     * Compares what import jobs SAY they processed against what Brain storage
     * actually holds. Only `COUNT(*) WHERE tenant_id` — the table is huge and
     * payload-heavy, so no GROUP BY.
     *
     * @param  array<string, mixed>  $rp
     * @return array<string, mixed>
     */
    private function stageStorage(string $tenantId, array $rp): array
    {
        $processed = ($rp['supported'] ?? false) === true ? (int) $rp['rowsProcessed'] : 0;
        $hasJobs = ($rp['supported'] ?? false) === true;

        // WHERE AN IMPORT LANDS DEPENDS ON ITS entity_type. A `signal` import is
        // written as Signals + Evidence and never touches operational records, so
        // comparing its rows to hpbrain_operational_records flagged healthy
        // tenants as broken. Only the other entity types (datasets, operational
        // record imports) are expected to produce operational records.
        $signalRows = 0;
        if ($hasJobs) {
            $signalRows = (int) DB::table('hpbrain_import_jobs')
                ->where('tenant_id', $tenantId)->where('entity_type', 'signal')->sum('processed_rows');
        }
        $recordRows = max(0, $processed - $signalRows);

        $records = Schema::hasTable('hpbrain_operational_records')
            ? (int) DB::table('hpbrain_operational_records')->where('tenant_id', $tenantId)->count()
            : null;
        $signals = Schema::hasTable('hpbrain_signals')
            ? (int) DB::table('hpbrain_signals')->where('tenant_id', $tenantId)->count()
            : null;

        $evidence = [
            $this->ev('rowsProcessedByImportJobs', $processed),
            $this->ev('rowsFromRecordImports', $recordRows, 'Dataset and operational-record imports: expected to be stored as operational records.'),
            $this->ev('rowsFromSignalImports', $signalRows, 'Signal imports: stored as signals and evidence, not operational records.'),
            $this->ev('operationalRecords', $records, $records === null ? 'Table not present.' : null),
            $this->ev('signalsStored', $signals, $signals === null ? 'Table not present.' : null),
        ];
        foreach (['hpbrain_students' => 'students', 'hpbrain_people' => 'people', 'hpbrain_organization_units' => 'departments'] as $table => $label) {
            if (Schema::hasTable($table)) {
                $n = (int) DB::table($table)->where('tenant_id', $tenantId)->count();
                if ($n > 0) {
                    $evidence[] = $this->ev($label, $n, $label === 'students' ? 'Students arrive by import, not ERP mapping.' : null);
                }
            }
        }

        if ($records === null) {
            return $this->result('unverified', 'Operational record storage could not be checked on this installation.', $evidence);
        }
        if ($recordRows > 0 && $records === 0) {
            return $this->result('broken', "Import jobs report {$recordRows} rows processed from dataset or record imports, but no operational records are stored for this organization.", $evidence);
        }
        if ($signalRows > 0 && $signals === 0) {
            return $this->result('broken', "Signal imports report {$signalRows} rows processed but no signals are stored for this organization.", $evidence);
        }
        if ($records > 0) {
            return $this->result('ok', "{$records} operational records are stored for this organization.", $evidence);
        }
        if ($signalRows > 0 && $signals > 0) {
            return $this->result('ok', 'Imported rows were stored as signals and evidence; no dataset or record import has run.', $evidence);
        }

        return $hasJobs
            ? $this->result('pending', 'Import jobs exist but none has processed a row yet, and no records are stored.', $evidence)
            : $this->result('not_configured', 'No import has run and no operational records are stored.', $evidence);
    }

    /** @return array<string, mixed> */
    private function stageIntelligence(string $tenantId): array
    {
        $summary = $this->graph->summary($tenantId);

        $counts = [
            'signals' => (int) ($summary['signals'] ?? 0),
            'evidence' => (int) ($summary['evidence'] ?? 0),
            'cases' => (int) ($summary['cases'] ?? 0),
            'recommendations' => (int) ($summary['recommendations'] ?? 0),
            'decisions' => (int) ($summary['decisions'] ?? 0),
        ];
        foreach (['outcomes' => 'hpbrain_outcomes', 'learnings' => 'hpbrain_learnings'] as $label => $table) {
            $counts[$label] = Schema::hasTable($table) ? (int) DB::table($table)->where('tenant_id', $tenantId)->count() : 0;
        }

        $evidence = [];
        foreach ($counts as $label => $n) {
            $evidence[] = $this->ev($label, $n);
        }
        $evidence[] = $this->ev('capabilities', (int) ($summary['capabilities'] ?? 0));

        $lastWithRows = null;
        $stopped = null;
        foreach ($counts as $label => $n) {
            if ($n > 0) {
                $lastWithRows = $label;
            } elseif ($stopped === null) {
                $stopped = $lastWithRows ?? 'the start';
            }
        }
        $empty = array_keys(array_filter($counts, fn (int $n): bool => $n === 0));
        $evidence[] = $this->ev('loopStagesWithZeroRows', $empty === [] ? 'none' : implode(', ', $empty));

        if (Schema::hasTable('hpbrain_event_store')) {
            $evidence[] = $this->ev('eventsRecorded', (int) DB::table('hpbrain_event_store')->where('tenant_id', $tenantId)->count(), 'Event status is not reliably updated by the consumer, so it says nothing about consumption.');
        }
        $consumerNote = 'Consumer state is not tenant-scoped.';
        $lastProcessed = Schema::hasTable('hpbrain_consumer_state') ? DB::table('hpbrain_consumer_state')->max('last_processed_at') : null;
        $evidence[] = $this->ev('consumerLastProcessedAt', $lastProcessed === null ? null : (string) $lastProcessed, $consumerNote);
        $recent = $lastProcessed !== null && ($ts = strtotime((string) $lastProcessed)) !== false && $ts > time() - self::CONSUMER_RECENT_HOURS * 3600;
        $evidence[] = $this->ev('eventConsumption', $recent ? 'recent' : 'unverified', 'Unverified unless the consumer processed within '.self::CONSUMER_RECENT_HOURS.' hours.');

        if (array_sum($counts) === 0) {
            return $this->result('not_configured', 'No intelligence has been produced for this organization yet.', $evidence);
        }

        $core = array_slice($counts, 0, 5, true);
        if ($counts['signals'] > 0 && min($core) > 0) {
            return $this->result('ok', 'Signals flow through to decisions.', $evidence);
        }

        return $this->result('attention', 'The decision loop stops after: '.($stopped === 'the start' ? 'nothing (no signals)' : $stopped).'.', $evidence);
    }

    /** @return array<string, mixed> */
    private function stageGraph(string $tenantId): array
    {
        if (! Schema::hasTable('hpbrain_kg_graph_outbox')) {
            return $this->result('not_applicable', 'The graph outbox does not exist on this installation.', []);
        }

        $by = [];
        foreach (self::OUTBOX_STATUSES as $status) {
            $by[$status] = (int) DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', $tenantId)->where('status', $status)->count();
        }

        $flag = fn (mixed $v): string => $v ? 'enabled' : 'disabled';
        $writes = (bool) config('graph.sync.writes_enabled') && config('graph.driver') === 'neo4j';

        $evidence = [];
        foreach ($by as $status => $n) {
            $evidence[] = $this->ev('outbox.'.strtolower($status), $n);
        }
        array_push(
            $evidence,
            $this->ev('outboxWrites', $flag(config('graph.sync.outbox_enabled'))),
            $this->ev('neo4jWrites', $flag($writes), 'Needs both the neo4j driver and writes_enabled.'),
            $this->ev('reconcile', $flag(config('graph.sync.reconcile_enabled'))),
        );

        if ($by['FAILED'] > 0) {
            return $this->result('attention', $by['FAILED'].' graph outbox entries failed to sync.', $evidence);
        }
        if ($by['PENDING'] === 0) {
            return $this->result('ok', 'No graph outbox entries are waiting.', $evidence);
        }

        return $writes
            ? $this->result('pending', $by['PENDING'].' graph outbox entries are waiting to be drained.', $evidence)
            : $this->result('attention', $by['PENDING'].' graph outbox entries are waiting and graph writes are disabled.', $evidence);
    }
}
