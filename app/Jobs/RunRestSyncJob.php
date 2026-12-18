<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\RestConnector\RestConnectorService;
use App\Repositories\RestConnectionRepository;
use App\Repositories\RestSyncRunRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Runs one REST sync off the request thread. Tenant, connection and run ids are captured at
 * dispatch from the VERIFIED token. One attempt: expected failures are recorded on the run;
 * a re-run is a user decision (the sync is a read-only, idempotent upsert).
 */
final class RunRestSyncJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $connectionId,
        public readonly string $runId,
        public readonly string $actor,
    ) {
    }

    public function handle(RestConnectorService $service): void
    {
        $service->run($this->tenantId, $this->connectionId, $this->runId, $this->actor);
    }

    public function failed(\Throwable $e): void
    {
        $msg = 'The sync stopped unexpectedly and was logged for the administrator.';
        app(RestSyncRunRepository::class)->update($this->tenantId, $this->runId, ['status' => 'failed', 'error_message' => $msg, 'finished_at' => gmdate('Y-m-d H:i:s')]);
        app(RestConnectionRepository::class)->update($this->tenantId, $this->connectionId, ['last_sync_status' => 'failed', 'last_sync_at' => gmdate('Y-m-d H:i:s'), 'last_sync_message' => $msg]);
    }
}
