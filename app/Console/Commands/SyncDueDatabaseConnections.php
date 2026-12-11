<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\ConnectorSyncService;
use App\Jobs\RunDatabaseSyncJob;
use App\Repositories\DbConnectionRepository;
use Illuminate\Console\Command;

/** Queue a sync for every approved, schedule-enabled SQL connection that is due. */
final class SyncDueDatabaseConnections extends Command
{
    protected $signature = 'dbconnector:sync-due';

    protected $description = 'Queue scheduled syncs for approved SQL database connections.';

    public function handle(DbConnectionRepository $connections, ConnectorSyncService $sync): int
    {
        $interval = (int) config('brain.db_connector.sync_interval_minutes', 60);
        $queued = 0;

        foreach ($connections->dueForSync() as $row) {
            $last = $row['last_sync_at'] ?? null;

            if ($last !== null && strtotime($last.' UTC') > time() - $interval * 60) {
                continue;
            }

            try {
                $run = $sync->queue((string) $row['tenant_id'], (string) $row['id'], 'scheduled', 'scheduler');
                RunDatabaseSyncJob::dispatch((string) $row['tenant_id'], (string) $row['id'], $run['id']);
                $queued++;
            } catch (ConnectorException) {
                // already running / no longer approved — skip silently
            }
        }

        $this->info("Queued {$queued} connector sync(s).");

        return self::SUCCESS;
    }
}
