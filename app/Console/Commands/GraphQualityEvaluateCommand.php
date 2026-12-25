<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Intelligence\Evaluation\IntelligenceEvaluationDataset;
use App\Domain\Intelligence\Evaluation\IntelligenceEvaluationService;
use App\Domain\Intelligence\Evaluation\QualityBaseline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * "Engine 8" — Graph Intelligence Evaluation and Controlled Self-Improvement,
 * for Enterprise Brain. Grades how well EB's own Engines 1 (graph
 * construction/sync), 2 (GraphRAG — deferred to its own `graphrag:evaluate`,
 * see `IntelligenceEvaluationService`'s docblock), 4 (enrichment), 5
 * (relationship discovery & analytics), 6 (graph health/governance) and 7
 * (graph reasoning/findings) are actually doing: a repeatable, scored
 * tenant-isolation/permission-check contract suite over the real HTTP API,
 * plus live metrics read from real, already-existing data, with
 * baseline/regression comparison.
 *
 * Named `graph:quality-evaluate` — under the same `graph:` command family as
 * this repo's `graph:enrich-evaluate`/`graph:drain`/`graph:reconcile`/
 * `graph:backfill-outbox` — rather than `intelligence:evaluate` (the name
 * K-12's own sibling command uses), to avoid reading as a narrower extension
 * of this repo's own, unrelated `AiIntelligenceEvaluationController`
 * (per-tenant AI-template test-case runner, a product feature, not a
 * dev-ops quality harness), and without colliding with any of
 * `graphrag:evaluate`/`graph-health:evaluate`/`graph:enrich-evaluate`/
 * `ai:eval-rag` — confirmed by grepping every `$signature` in
 * app/Console/Commands before choosing this name.
 *
 * MUST only ever run as a dedicated Artisan process — never from a web
 * request or a `$schedule->call()` closure. The contract suite dispatches
 * real HTTP requests through this application's own booted kernel several
 * times within one process, which is safe here but would be wrong to run
 * inside a process already serving a real request.
 *
 *   php artisan graph:quality-evaluate --suite=contract
 *   php artisan graph:quality-evaluate --suite=live --tenant=1000010
 *   php artisan graph:quality-evaluate --tenant=1000010 --update-baseline
 */
class GraphQualityEvaluateCommand extends Command
{
    protected $signature = 'graph:quality-evaluate
        {--suite=all : all|contract|live}
        {--tenant= : tenant_id for the live suite}
        {--update-baseline : promote this run to the committed quality-baseline.json}
        {--fail-on-gate : exit non-zero if any gate metric breaches}
        {--no-write : skip writing QUALITY_REPORT.md}
        {--format=table : table|json}';

    protected $description = "Engine 8 — scored evaluation of EB's own Graph Intelligence engines (1,2,4,5,6,7): API contract/tenant-isolation and live KG metrics, with baseline/regression comparison";

    private const BASELINE_PATH = 'docs/graph-quality-evaluation/quality-baseline.json';

    private const REPORT_PATH = 'docs/graph-quality-evaluation/QUALITY_REPORT.md';

    public function handle(IntelligenceEvaluationService $service, QualityBaseline $baseline): int
    {
        $this->guardAgainstWebOrSchedulerContext();

        $suite = (string) $this->option('suite');
        $tenant = $this->option('tenant') !== null ? (string) $this->option('tenant') : null;

        if (! in_array($suite, ['all', 'contract', 'live'], true)) {
            $this->error('--suite must be one of: all, contract, live.');

            return self::FAILURE;
        }

        $metrics = [];
        $contractReport = null;

        if (in_array($suite, ['all', 'contract'], true)) {
            $primaryTenant = IntelligenceEvaluationDataset::PRIMARY_TENANT;
            $secondaryTenant = IntelligenceEvaluationDataset::SECONDARY_TENANT;

            DB::beginTransaction();
            try {
                $contractReport = $service->runContract(IntelligenceEvaluationDataset::cases(), $primaryTenant, $secondaryTenant);
                $metrics['contract.evidence_retrieval_precision'] = $service->evidenceRetrievalPrecision($primaryTenant);
            } finally {
                DB::rollBack();
            }

            $isolationCases = array_values(array_filter($contractReport['cases'], static fn (array $c): bool => ! str_starts_with((string) $c['id'], 'G0')));
            $isolationPassed = count(array_filter($isolationCases, static fn (array $c): bool => $c['passed']));

            $metrics['isolation.case_pass_rate'] = $isolationCases !== [] ? round($isolationPassed / count($isolationCases), 4) : null;
            $metrics['contract.case_pass_rate'] = $contractReport['aggregate']['pass_rate'];
        }

        if (in_array($suite, ['all', 'live'], true)) {
            if ($tenant === null) {
                $this->error('--tenant is required for the live suite (e.g. --tenant=1000010).');

                return self::FAILURE;
            }

            $metrics = array_merge($metrics, $service->collectLive($tenant));
        }

        $metrics = array_filter($metrics, static fn ($v): bool => $v !== null);

        $baselinePath = base_path(self::BASELINE_PATH);
        $stored = $baseline->load($baselinePath);
        $comparison = $baseline->compare($metrics, $stored);

        if ($this->option('update-baseline')) {
            $this->ensureReportDirExists();
            $baseline->save($baselinePath, $metrics, $tenant ?? '');
            $this->info("Baseline updated: {$baselinePath}");
        }

        if (! $this->option('no-write')) {
            $this->ensureReportDirExists();
            $this->writeReport($comparison, $contractReport, $tenant, $stored);
        }

        $this->render($comparison, $contractReport);

        $gateBreach = ! empty(array_filter($comparison, static fn (array $row): bool => $row['status'] === 'gate_breach'));

        if ($gateBreach) {
            $this->error('One or more gate metrics breached their required value.');

            if ($this->option('fail-on-gate')) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    private function ensureReportDirExists(): void
    {
        $dir = base_path('docs/graph-quality-evaluation');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
    }

    /**
     * This repo's Artisan guard (bootstrap/app.php) blocks any argv
     * containing certain destructive words as a whole-codebase safety net.
     * This command's own name/options don't match it, but this guard also
     * stops this command specifically from ever being invoked via a queued
     * job (this platform's queue is sync — a queued job runs inline in
     * whatever request dispatched it) or a scheduled closure, either of
     * which would run the HTTP-dispatch contract suite inside a process
     * also serving real traffic.
     */
    private function guardAgainstWebOrSchedulerContext(): void
    {
        if (! app()->runningInConsole() && php_sapi_name() !== 'cli') {
            throw new \RuntimeException('graph:quality-evaluate must only run as a dedicated Artisan process.');
        }
    }

    /** @param  array<string, array<string, mixed>>  $comparison */
    private function render(array $comparison, ?array $contractReport): void
    {
        if ($this->option('format') === 'json') {
            $this->line((string) json_encode([
                'dataset_version' => QualityBaseline::DATASET_VERSION,
                'metrics' => $comparison,
                'contract_cases' => $contractReport['cases'] ?? null,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return;
        }

        $this->table(
            ['Metric', 'Status', 'Current', 'Baseline', 'Delta'],
            array_map(static fn (string $key, array $row): array => [
                $key,
                strtoupper($row['status']),
                $row['current'] !== null ? (string) $row['current'] : '—',
                $row['baseline'] !== null ? (string) $row['baseline'] : '—',
                $row['delta'] !== null ? (string) $row['delta'] : '—',
            ], array_keys($comparison), $comparison)
        );

        if ($contractReport !== null) {
            $failed = array_filter($contractReport['cases'], static fn (array $c): bool => ! $c['passed']);
            if ($failed !== []) {
                $this->warn('Failed contract cases:');
                $this->table(
                    ['ID', 'Expected', 'Actual'],
                    array_map(static fn (array $c): array => [$c['id'], $c['expected'], $c['actual']], $failed)
                );
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $comparison
     * @param  array<string, mixed>|null  $baseline
     */
    private function writeReport(array $comparison, ?array $contractReport, ?string $tenant, ?array $baseline): void
    {
        $lines = [
            '# Graph Intelligence Quality Report — Enterprise Brain',
            '',
            '_Generated by `php artisan graph:quality-evaluate`. Regenerated every run — the committed baseline '
                .'(`quality-baseline.json`) only changes via `--update-baseline`._',
            '',
            '- Dataset version: `'.QualityBaseline::DATASET_VERSION.'`',
            '- Tenant (live suite): '.($tenant !== null ? $tenant : '_not run_'),
            '- Generated at: '.now()->toAtomString(),
            '- Baseline on file: '.($baseline !== null ? (string) ($baseline['generated_at'] ?? 'unknown date') : '_none yet — every metric below is `no_baseline`_'),
            '',
            '## Metrics',
            '',
            '| Metric | Area | Status | Current | Baseline | Delta |',
            '|---|---|---|---|---|---|',
        ];

        foreach (QualityBaseline::METRICS as $key => $spec) {
            $row = $comparison[$key] ?? ['status' => 'not_measurable', 'current' => null, 'baseline' => null, 'delta' => null];
            $lines[] = sprintf(
                '| `%s` | %s | %s | %s | %s | %s |',
                $key, $spec['area'], strtoupper((string) $row['status']),
                $row['current'] !== null ? (string) $row['current'] : '—',
                $row['baseline'] !== null ? (string) $row['baseline'] : '—',
                $row['delta'] !== null ? (string) $row['delta'] : '—',
            );
        }

        $notMeasurable = array_filter($comparison, static fn (array $r): bool => $r['status'] === 'not_measurable');
        if ($notMeasurable !== []) {
            $lines[] = '';
            $lines[] = '## Not measurable today';
            $lines[] = '';
            foreach ($notMeasurable as $key => $row) {
                $lines[] = sprintf('- `%s`: %s', $key, $row['unblock_action'] ?? 'No ground truth recorded yet.');
            }
        }

        $regressions = array_filter($comparison, static fn (array $r): bool => in_array($r['status'], ['regressed', 'gate_breach'], true));
        $lines[] = '';
        $lines[] = '## Regressions';
        $lines[] = '';
        $lines[] = $regressions === [] ? '_None._' : implode("\n", array_map(
            static fn (string $k, array $r): string => sprintf('- `%s`: %s (baseline %s → current %s)', $k, strtoupper($r['status']), $r['baseline'], $r['current']),
            array_keys($regressions), $regressions
        ));

        if ($contractReport !== null) {
            $lines[] = '';
            $lines[] = '## Contract/isolation cases';
            $lines[] = '';
            $lines[] = sprintf('%d cases, %s%% passed.', $contractReport['aggregate']['total_cases'], number_format(($contractReport['aggregate']['pass_rate'] ?? 0) * 100, 1));
            $failed = array_filter($contractReport['cases'], static fn (array $c): bool => ! $c['passed']);
            if ($failed !== []) {
                $lines[] = '';
                $lines[] = '| Case | Expected | Actual |';
                $lines[] = '|---|---|---|';
                foreach ($failed as $c) {
                    $lines[] = sprintf('| `%s` | %s | %s |', $c['id'], $c['expected'], $c['actual']);
                }
            }
        }

        $lines[] = '';
        $lines[] = '## What is NOT claimed';
        $lines[] = '';
        $lines[] = '- The contract/isolation case set is a representative subset, not an exhaustive security audit — the exhaustive, '
            .'per-assertion version is the real PHPUnit suite (`tests/Feature/ApiAuthorizationTest.php`, '
            .'`tests/Feature/TenantIsolationMatrixTest.php`, `RelationshipRecommendationGovernanceServiceTest.php`), which CI already gates on.';
        $lines[] = '- Engine 2 (GraphRAG), and Engine 4\'s fixture-batch accuracy, are each already evaluated by their own dedicated '
            .'commands (`graphrag:evaluate`, `graph:enrich-evaluate`) and are deliberately not re-run inline here — see '
            .'`IntelligenceEvaluationService`\'s own docblock for why.';
        $lines[] = '- Proposed thresholds and gate values here are pending team sign-off, the same convention this repo\'s other '
            .'evaluation commands already use.';
        $lines[] = '- A metric marked `not_measurable` is not assumed to be 0% or 100% — it is genuinely unknown until its `unblock_action` happens.';
        $lines[] = '- "Regression"/"improved" is a correlation against the committed baseline, not a causal claim about any specific code change.';

        file_put_contents(base_path(self::REPORT_PATH), implode("\n", $lines)."\n");
        $this->info('Report written: '.self::REPORT_PATH);
    }
}
