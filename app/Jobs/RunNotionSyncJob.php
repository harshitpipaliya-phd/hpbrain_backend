<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\AtlassianNotion\NotionService;
use App\Repositories\NotionConnectionRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Runs one Notion sync off the request thread. Tenant is captured at dispatch from the verified token. */
final class RunNotionSyncJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 1800;

    public function __construct(public readonly string $tenantId, public readonly string $actor)
    {
    }

    public function handle(NotionService $notion): void
    {
        $result = $notion->run($this->tenantId, $this->actor);

        if ($result['retryable'] && $this->attempts() < $this->tries) {
            $this->release(60 * $this->attempts());
        }
    }

    public function failed(\Throwable $e): void
    {
        $repo = app(NotionConnectionRepository::class);
        $row = $repo->forTenant($this->tenantId);

        if ($row) {
            $repo->update($this->tenantId, (string) $row['id'], [
                'last_sync_status' => 'failed',
                'last_sync_at' => gmdate('Y-m-d H:i:s'),
                'last_sync_message' => 'The sync stopped unexpectedly and was logged for the administrator.',
            ]);
        }
    }
}
