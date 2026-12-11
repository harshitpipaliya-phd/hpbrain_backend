<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\DatabaseConnector\ConnectorSyncService;
use App\Repositories\DbSyncRunRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Runs one queued SQL-connector sync off the request thread.
 *
 * Tenant, connection and run ids are captured at dispatch from the VERIFIED
 * token; nothing here reads a tenant from client input. The service records
 * expected failures (blocked / failed) on the run itself; only transient
 * network failures are retried, with backoff, up to $tries attempts.
 */
final class RunDatabaseSyncJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 1800;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $connectionId,
        public readonly string $runId,
    ) {
    }

    public function handle(ConnectorSyncService $sync, DbSyncRunRepository $runs): void
    {
        $result = $sync->run($this->tenantId, $this->connectionId, $this->runId);

        if ($result['retryable'] && $this->attempts() < $this->tries) {
            $runs->update($this->tenantId, $this->runId, ['status' => 'queued']);
            $this->release(60 * $this->attempts());
        }
    }

    public function failed(\Throwable $e): void
    {
        app(DbSyncRunRepository::class)->update($this->tenantId, $this->runId, [
            'status' => 'failed',
            'error_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
            'finished_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }
}
