<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Graph\Sync\GraphDrain;
use Illuminate\Console\Command;

/**
 * Drains hpbrain_kg_graph_outbox into Neo4j. The Neo4j analogue of
 * brain:process-events — see GraphDrain for why this is safe to schedule
 * before real Neo4j credentials exist (it is a documented no-op until
 * graph.driver=neo4j and graph.sync.writes_enabled are both set).
 */
final class DrainGraphOutbox extends Command
{
    protected $signature = 'graph:drain {--once} {--limit=750}';

    protected $description = 'Drain the SQL-to-Neo4j graph outbox. No-op unless graph.driver=neo4j and graph.sync.writes_enabled are both set.';

    public function handle(GraphDrain $drain): int
    {
        $limit = max(1, (int) $this->option('limit'));

        do {
            $result = $drain->drain($limit);

            if (isset($result['skipped'])) {
                $this->info("graph:drain skipped ({$result['skipped']}).");

                return self::SUCCESS;
            }

            $this->info(sprintf(
                'graph:drain: %d sent, %d failed, %d requeued.',
                $result['sent'],
                $result['failed'],
                $result['requeued'],
            ));

            $drained = $result['sent'] + $result['failed'] + $result['requeued'];
        } while (! $this->option('once') && $drained > 0);

        return self::SUCCESS;
    }
}
