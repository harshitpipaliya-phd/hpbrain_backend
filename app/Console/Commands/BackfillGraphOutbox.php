<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Graph\Sync\GraphOutbox;
use App\Domain\Graph\Sync\IntelligenceFamilyRows;
use App\Domain\Universal\EntityResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * One-off: enqueue every EXISTING intelligence-family row, for tenants and
 * rows that predate the GraphOutbox producer wiring (or any that were
 * missed). Run once after that wiring ships, then graph:drain and
 * graph:reconcile take over keeping the outbox current.
 *
 * SAME MAPPING AS graph:reconcile --fix, DELIBERATELY: both commands walk
 * IntelligenceFamilyRows for "what graph fact does this row represent" so
 * there is one answer to that question, not two that can disagree.
 */
final class BackfillGraphOutbox extends Command
{
    protected $signature = 'graph:backfill-outbox {--tenant=} {--label=} {--dry-run}';

    protected $description = 'Enqueue every existing intelligence-family row into hpbrain_kg_graph_outbox.';

    public function handle(EntityResolver $resolver, GraphOutbox $outbox): int
    {
        $onlyLabel = $this->option('label');

        if ($onlyLabel !== null && ! in_array($onlyLabel, IntelligenceFamilyRows::labels(), true)) {
            $this->error('Unknown --label='.$onlyLabel.'. Known: '.implode(', ', IntelligenceFamilyRows::labels()));

            return self::FAILURE;
        }

        $labels = $onlyLabel !== null ? [$onlyLabel] : IntelligenceFamilyRows::labels();
        $dryRun = (bool) $this->option('dry-run');

        $only = $this->option('tenant');
        $tenantIds = $only !== null ? [$only] : array_keys($resolver->everyTenantWith('Person'));

        $nodes = 0;
        $edges = 0;

        foreach ($tenantIds as $tenantId) {
            $tenantId = (string) $tenantId;

            foreach ($labels as $label) {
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
