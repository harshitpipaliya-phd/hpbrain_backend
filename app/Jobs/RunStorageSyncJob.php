<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Storage\StorageConnectorService;
use App\Repositories\StorageConnectionRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Runs one S3 or Local File System sync off the request thread.
 * Tenant and connection id are captured from the verified token at dispatch.
 */
final class RunStorageSyncJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $connectionId,
        public readonly string $actor,
    ) {
    }

    public function handle(StorageConnectorService $service): void
    {
        $service->run($this->tenantId, $this->connectionId, $this->actor);
    }

    public function failed(\Throwable $e): void
    {
        app(StorageConnectionRepository::class)->update($this->tenantId, $this->connectionId, [
            'last_sync_status' => 'failed',
            'last_sync_at' => gmdate('Y-m-d H:i:s'),
            'last_sync_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
        ]);
    }
}
