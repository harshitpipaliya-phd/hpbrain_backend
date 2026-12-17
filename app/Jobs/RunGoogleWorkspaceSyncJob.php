<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\GoogleWorkspace\GoogleWorkspaceService;
use App\Repositories\GoogleWorkspaceConnectionRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Runs one Gmail or Calendar sync off the request thread. Tenant and service are captured at dispatch from the verified token. */
final class RunGoogleWorkspaceSyncJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 1800;

    public function __construct(public readonly string $tenantId, public readonly string $service, public readonly string $actor)
    {
    }

    public function handle(GoogleWorkspaceService $google): void
    {
        $result = $google->run($this->tenantId, $this->service, $this->actor);

        if ($result['retryable'] && $this->attempts() < $this->tries) {
            $this->release(60 * $this->attempts());
        }
    }

    public function failed(\Throwable $e): void
    {
        $repo = app(GoogleWorkspaceConnectionRepository::class);
        $row = $repo->forService($this->tenantId, $this->service);

        if ($row) {
            $repo->update($this->tenantId, (string) $row['id'], [
                'last_sync_status' => 'failed', 'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
            ]);
        }
    }
}
