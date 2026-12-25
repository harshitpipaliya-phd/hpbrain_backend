<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Graph\Sync\GraphOutbox;
use App\Domain\Graph\Sync\IntelligenceFamilyRows;
use App\Domain\Graph\Sync\OrgChartRows;
use App\Domain\Universal\EntityResolver;
use App\Domain\Universal\SourceSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off: enqueue every EXISTING intelligence-family AND org-chart row, for
 * tenants and rows that predate the GraphOutbox producer wiring (or any that
 * were missed). Run once after that wiring ships, then graph:drain and
 * graph:reconcile take over keeping the outbox current.
 *
 * TWO FAMILIES, ONE LOOP. IntelligenceFamilyRows answers "what graph fact
 * does this Brain-owned row represent" for its seven static hpbrain_*
 * tables; OrgChartRows answers the same question for Organization/
 * Department/Person, whose table varies per tenant (EntityResolver). Both
 * are walked here so backfilling is one command, not two to remember to run.
 *
 * SAME MAPPING AS graph:reconcile --fix, DELIBERATELY: both commands use the
 * same two row-sources, so there is one answer to "what does this row's
 * graph fact look like", not two that can disagree.
 */
final class BackfillGraphOutbox extends Command
{
    protected $signature = 'graph:backfill-outbox {--tenant=} {--label=} {--dry-run}';

    protected $description = 'Enqueue every existing intelligence-family and org-chart row into hpbrain_kg_graph_outbox.';

    public function handle(EntityResolver $resolver, SourceSchema $schema, GraphOutbox $outbox, OrgChartRows $orgChart): int
    {
        $allLabels = [...IntelligenceFamilyRows::labels(), ...OrgChartRows::labels()];
        $onlyLabel = $this->option('label');

        if ($onlyLabel !== null && ! in_array($onlyLabel, $allLabels, true)) {
            $this->error('Unknown --label='.$onlyLabel.'. Known: '.implode(', ', $allLabels));

            return self::FAILURE;
        }

        $labels = $onlyLabel !== null ? [$onlyLabel] : $allLabels;
        $dryRun = (bool) $this->option('dry-run');

        $only = $this->option('tenant');
        $tenantIds = $only !== null ? [$only] : array_keys($resolver->everyTenantWith('Person'));

        $nodes = 0;
        $edges = 0;

        foreach ($tenantIds as $tenantId) {
            $tenantId = (string) $tenantId;

            foreach ($labels as $label) {
                if (OrgChartRows::isOrgChartLabel($label)) {
                    // A tenant may not have this entity mapped at all yet
                    // (onboarding in progress) — that is not an error here,
                    // it is simply nothing to enqueue for this tenant/label.
                    try {
                        $source = $orgChart->source($resolver, $tenantId, $label);
                    } catch (\Throwable $e) {
                        $this->line(sprintf('Tenant %s / %s: unmapped, skipped (%s)', $tenantId, $label, $e::class));

                        continue;
                    }

                    $rows = $orgChart->rows($source, $tenantId);

                    foreach ($rows as $row) {
                        if (! $dryRun) {
                            $outbox->node($tenantId, $label, $orgChart->idOf($source, $row), $orgChart->properties($schema, $source, $row, $label));
                        }

                        $nodes++;
                    }

                    $this->line(sprintf('Tenant %s / %s: %d row(s)%s', $tenantId, $label, $rows->count(), $dryRun ? ' (dry run)' : ''));

                    continue;
                }

                $table = IntelligenceFamilyRows::table($label);
                $rows = DB::table($table)->where('tenant_id', $tenantId)->get();

                foreach ($rows as $row) {
                    $properties = IntelligenceFamilyRows::properties($label, $row);
                    $relationships = IntelligenceFamilyRows::relationships($tenantId, $label, $row);

                    if (! $dryRun) {
                        $outbox->node($tenantId, $label, (string) $row->id, $properties);

                        foreach ($relationships as $rel) {
                            $outbox->relationship(
                                $tenantId, $rel['type'], $rel['fromLabel'], $rel['fromId'], $rel['toLabel'], $rel['toId'],
                            );
                        }
                    }

                    $nodes++;
                    $edges += count($relationships);
                }

                $this->line(sprintf('Tenant %s / %s: %d row(s)%s', $tenantId, $label, $rows->count(), $dryRun ? ' (dry run)' : ''));
            }
        }

        $this->newLine();
        $this->info(sprintf('%s %d node fact(s), %d relationship fact(s).', $dryRun ? 'Would enqueue' : 'Enqueued', $nodes, $edges));

        return self::SUCCESS;
    }
}
