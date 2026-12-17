<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\EnterpriseSystems\EnterpriseSystemService;
use App\Repositories\EnterpriseSystemConnectionRepository;
use App\Repositories\EnterpriseSystemSyncRunRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Runs one SAP / Odoo / ServiceNow sync off the request thread.
 * Tenant, service, connection, and run ids come from the verified JWT at dispatch time.
 */
final class RunEnterpriseSystemSyncJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $service,
        public readonly string $connectionId,
        public readonly string $runId,
        public readonly string $actor,
    ) {
    }

    public function handle(EnterpriseSystemService $service): void
    {
        $service->run($this->tenantId, $this->service, $this->connectionId, $this->runId, $this->actor);
    }

    public function failed(\Throwable $e): void
    {
        $msg = 'The sync stopped unexpectedly and was logged for the administrator.';
        $now = gmdate('Y-m-d H:i:s');
        app(EnterpriseSystemSyncRunRepository::class)->update($this->tenantId, $this->runId, [
            'status' => 'failed',
            'error_message' => $msg,
            'finished_at' => $now,
        ]);
        app(EnterpriseSystemConnectionRepository::class)->update($this->tenantId, $this->connectionId, [
            'last_sync_status' => 'failed',
            'last_sync_at' => $now,
            'last_sync_message' => $msg,
        ]);
    }
}
