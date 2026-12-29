<?php

namespace App\Console\Commands;

use App\Services\Graph\GraphSyncAlertNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Depth/staleness/FAILED-count watchdog for `hpbrain_kg_graph_outbox`,
 * mirroring next_lms_erp's `neo4j-outbox-depth` Kernel.php check and
 * hp_erp's `g2g:graph-outbox-health-alert` — added 2026-12-28 after
 * `LaravelScheduler_hpbrain_backend` sat Disabled for ~67 hours with
 * nothing noticing.
 */
class GraphOutboxHealthAlertCommand extends Command
{
    protected $signature = 'graph:outbox-health-alert
        {--depth-threshold=500 : alert when PENDING+SENDING rows exceed this}
        {--stale-minutes=15 : alert when the oldest PENDING row has waited longer than this}';

    protected $description = 'Check hpbrain_kg_graph_outbox depth/staleness/FAILED count and email an alert on breach (and on recovery)';

    public function handle(GraphSyncAlertNotifier $notifier): int
    {
        $pending = DB::table('hpbrain_kg_graph_outbox')->whereIn('status', ['PENDING', 'SENDING'])->count();
        $failed = DB::table('hpbrain_kg_graph_outbox')->where('status', 'FAILED')->count();
        $oldestPending = DB::table('hpbrain_kg_graph_outbox')->where('status', 'PENDING')->min('created_date');
        // abs(): Carbon 3 returns a SIGNED diff by default — negative when
        // $oldestPending is in the past relative to now() — confirmed live
        // while building the same check for hp_erp; see that command's
        // docblock for the full explanation.
        $stalledMinutes = $oldestPending === null ? 0 : abs(now()->diffInMinutes($oldestPending));

        $depthThreshold = (int) $this->option('depth-threshold');
        $staleThreshold = (int) $this->option('stale-minutes');

        $unhealthy = $pending > $depthThreshold || $stalledMinutes > $staleThreshold || $failed > 0;

        $context = [
            'pending'         => $pending,
            'failed'          => $failed,
            'oldest_pending'  => $oldestPending,
            'stalled_minutes' => $stalledMinutes,
        ];

        if ($unhealthy) {
            $this->warn('hpbrain_kg_graph_outbox is unhealthy: ' . json_encode($context));
            $notifier->unhealthy('EB', "pending={$pending}, failed={$failed}, oldest pending row stalled {$stalledMinutes}m", $context);

            return self::FAILURE;
        }

        $this->info('hpbrain_kg_graph_outbox is healthy.');
        $notifier->resolved('EB', 'backlog drained, no stalled pending rows, no failed rows');

        return self::SUCCESS;
    }
}
