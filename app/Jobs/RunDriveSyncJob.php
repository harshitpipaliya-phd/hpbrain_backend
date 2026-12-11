<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\GoogleDrive\DriveService;
use App\Repositories\DriveConnectionRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Runs one Google Drive sync off the request thread. The tenant is captured at dispatch from the verified token. */
final class RunDriveSyncJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 1800;

    public function __construct(public readonly string $tenantId, public readonly string $actor)
    {
    }

    public function handle(DriveService $drive): void
    {
        $result = $drive->run($this->tenantId, $this->actor);

        if ($result['retryable'] && $this->attempts() < $this->tries) {
            $this->release(60 * $this->attempts());
        }
    }

    public function failed(\Throwable $e): void
    {
        $repo = app(DriveConnectionRepository::class);
        $row = $repo->forTenant($this->tenantId);

        if ($row) {
            $repo->update($this->tenantId, (string) $row['id'], [
                'last_sync_status' => 'failed', 'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
            ]);
        }
    }
}
