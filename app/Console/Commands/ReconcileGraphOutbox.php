<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Graph\Sync\GraphOutbox;
use App\Domain\Graph\Sync\IntelligenceFamilyRows;
use App\Domain\Graph\Sync\Neo4jWriter;
use App\Domain\Universal\EntityResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Operational health check for the SQL-to-Neo4j outbox, and (once Neo4j is
 * actually active) the safety net for gaps in the live producer wiring —
 * per the Phase 1 plan, this command exists precisely so day-one coverage
 * does not have to be perfect at every call site to be safe.
 *
 * ALWAYS SAFE TO RUN, EVEN WITH NEO4J INACTIVE. The backlog report below
 * needs nothing but hpbrain_kg_graph_outbox; only the --fix diff against Neo4j
 * needs graph.driver=neo4j.
 */
final class ReconcileGraphOutbox extends Command
{
    protected $signature = 'graph:reconcile {--fix} {--tenant=}';

    protected $description = 'Report (and, with --fix, repair) drift between MySQL and the graph outbox/Neo4j.';

    public function handle(EntityResolver $resolver): int
    {
        $this->reportBacklog();

        if ((string) config('graph.driver', 'mysql') !== 'neo4j') {
            $this->info('graph.driver is not neo4j — skipping the MySQL/Neo4j diff.');

            return self::SUCCESS;
        }

        $only = $this->option('tenant');
        $tenantIds = $only !== null ? [$only] : array_keys($resolver->everyTenantWith('Person'));
        $fix = (bool) $this->option('fix');
        $writer = new Neo4jWriter();
        $outbox = $fix ? app(GraphOutbox::class) : null;

        foreach ($tenantIds as $tenantId) {
            $tenantId = (string) $tenantId;

            foreach (IntelligenceFamilyRows::labels() as $label) {
                $this->diffLabel($tenantId, $label, $writer, $outbox);
            }
        }

        return self::SUCCESS;
    }

    private function reportBacklog(): void
    {
        $rows = DB::table('hpbrain_kg_graph_outbox')
            ->selectRaw('tenant_id, status, count(*) as n, min(created_date) as oldest')
            ->groupBy('tenant_id', 'status')
            ->orderBy('tenant_id')
            ->get();

        if ($rows->isEmpty()) {
            $this->info('hpbrain_kg_graph_outbox is empty.');

            return;
        }

        $this->table(['Tenant', 'Status', 'Count', 'Oldest'], $rows->map(fn ($r) => [
            $r->tenant_id, $r->status, $r->n, $r->oldest,
        ])->all());
    }

    private function diffLabel(string $tenantId, string $label, Neo4jWriter $writer, ?GraphOutbox $outbox): void
    {
        $table = IntelligenceFamilyRows::table($label);
        $rows = DB::table($table)->where('tenant_id', $tenantId)->get();

        if ($rows->isEmpty()) {
            return;
        }

        $ids = $rows->pluck('id')->map('strval')->all();
        $existing = array_flip($writer->existingIds($tenantId, $label, $ids));
        $missing = $rows->filter(fn ($row) => ! isset($existing[(string) $row->id]));

        if ($missing->isEmpty()) {
            return;
        }

        $this->warn(sprintf('Tenant %s / %s: %d of %d missing from Neo4j.', $tenantId, $label, $missing->count(), count($ids)));

        if ($outbox === null) {
            return;
        }

        foreach ($missing as $row) {
            $outbox->node($tenantId, $label, (string) $row->id, IntelligenceFamilyRows::properties($label, $row));

            foreach (IntelligenceFamilyRows::relationships($tenantId, $label, $row) as $rel) {
                $outbox->relationship($tenantId, $rel['type'], $rel['fromLabel'], $rel['fromId'], $rel['toLabel'], $rel['toId']);
            }
        }

        $this->line("  re-enqueued {$missing->count()}.");
    }
}
