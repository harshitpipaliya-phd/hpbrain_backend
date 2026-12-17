<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\AnalyticsConnectors\AnalyticsService;
use App\Repositories\AnalyticsConnectionRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Runs one Analytics Connector sync off the request thread.
 *
 * Tenant, service, and connection id are captured from the verified JWT at dispatch.
 * Expected failures are recorded on the connection row by AnalyticsService::runSync().
 */
final class RunAnalyticsSyncJob implements ShouldQueue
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
        public readonly string $actor,
    ) {
    }

    public function handle(AnalyticsService $service): void
    {
        $service->runSync($this->tenantId, $this->service, $this->connectionId, $this->actor);
    }

    public function failed(\Throwable $e): void
    {
        $msg = 'The analytics sync stopped unexpectedly and was logged for the administrator.';
        app(AnalyticsConnectionRepository::class)->update($this->tenantId, $this->connectionId, [
            'status' => 'error',
            'status_message' => $msg,
            'last_sync_status' => 'failed',
            'last_sync_at' => gmdate('Y-m-d H:i:s'),
            'last_sync_message' => $msg,
        ]);
    }
}
