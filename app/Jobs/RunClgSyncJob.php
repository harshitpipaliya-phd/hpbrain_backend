<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\CatalogLineageGithub\CatalogLineageGithubService;
use App\Repositories\ClgConnectionRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Runs one Catalog, Lineage, or GitHub metadata sync off the request thread.
 * Tenant and connection ids are captured at dispatch from the verified token.
 */
final class RunClgSyncJob implements ShouldQueue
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

    public function handle(CatalogLineageGithubService $service): void
    {
        $service->runSync($this->tenantId, $this->connectionId, $this->actor);
    }

    public function failed(\Throwable $e): void
    {
        $msg = 'The sync stopped unexpectedly and was logged for the administrator.';
        app(ClgConnectionRepository::class)->update($this->tenantId, $this->connectionId, [
            'last_sync_status' => 'failed',
            'last_sync_at' => gmdate('Y-m-d H:i:s'),
            'last_sync_message' => $msg,
        ]);
    }
}
