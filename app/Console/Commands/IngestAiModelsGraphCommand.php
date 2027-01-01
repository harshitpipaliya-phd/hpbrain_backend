<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Ai\ModelGraphService;
use Illuminate\Console\Command;

final class IngestAiModelsGraphCommand extends Command
{
    protected $signature = 'ai:ingest-models-graph
        {--cost= : Optional filter to preview recommendations (free|low|high)}
        {--deployment= : Optional deployment filter (online|offline)}
        {--task= : Optional task/capability (e.g. coding, deep_reasoning, fast_chat)}
        {--prefer= : Optional priority (speed|reasoning|intelligence)}';

    protected $description = 'Ingest all offline and online AI models into the knowledge graph and optionally preview recommendations.';

    public function handle(ModelGraphService $service): int
    {
        $result = $service->ingest();

        $this->info(sprintf(
            'Ingested %d AI models into graph (Neo4j synced: %s, local graph: %s).',
            $result['ingested'],
            $result['neo4j_synced'] ? 'yes' : 'no',
            $result['local_graph_path']
        ));

        if ($this->option('cost') || $this->option('deployment') || $this->option('task') || $this->option('prefer')) {
            $context = $service->toPromptContext([
                'cost_tier' => $this->option('cost'),
                'deployment' => $this->option('deployment'),
                'task' => $this->option('task'),
                'prefer' => $this->option('prefer'),
            ]);
            $this->line('');
            $this->line($context);
        }

        return self::SUCCESS;
    }
}
