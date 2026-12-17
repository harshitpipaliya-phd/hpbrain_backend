<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\ExternalIntelligence\ExternalIntelService;
use App\Repositories\ExternalIntelConnectionRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Runs one manual External Intelligence sync off the request thread.
 * Tenant id is captured at dispatch from the verified JWT. No background cron.
 */
final class RunExternalIntelSyncJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $service,
        public readonly string $actor,
    ) {
    }

    public function handle(ExternalIntelService $intel): void
    {
        $intel->runSync($this->tenantId, $this->service, $this->actor);
    }

    public function failed(\Throwable $e): void
    {
        $repo = app(ExternalIntelConnectionRepository::class);
        $row = $repo->forTenantService($this->tenantId, $this->service);

        if ($row !== null) {
            $msg = 'The sync stopped unexpectedly and was logged for the administrator.';
            $repo->update($this->tenantId, (string) $row['id'], [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => $msg,
                'status' => 'error',
                'status_message' => $msg,
            ]);
        }
    }
}
