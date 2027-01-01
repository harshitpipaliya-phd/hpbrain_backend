<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use App\Domain\Graph\GraphQueryPort;
use Throwable;

/**
 * Ingests the offline & online AI model catalog into the knowledge graph
 * and recommends models by cost tier (free/low/high), deployment (online/offline),
 * speed, reasoning, intelligence, and task suitability.
 */
final class ModelGraphService
{
    private const GRAPH_STORAGE_RELATIVE = 'app/ai_model_graph.json';

    public function __construct(
        private readonly ?GraphQueryPort $graph = null,
    ) {
    }

    /**
     * Ingest all models from config/ai_models_catalog.php into the graph.
     *
     * @return array{ingested: int, neo4j_synced: bool, local_graph_path: string}
     */
    public function ingest(): array
    {
        $models = $this->loadCatalog();
        $neo4jSynced = false;

        if ($this->graph !== null) {
            try {
                $this->syncToNeo4j($models);
                $neo4jSynced = true;
            } catch (Throwable) {
                $neo4jSynced = false;
            }
        }

        $localPath = $this->writeLocalGraph($models);

        return [
            'ingested' => count($models),
            'neo4j_synced' => $neo4jSynced,
            'local_graph_path' => $localPath,
        ];
    }

    /**
     * Recommend models from the ingested graph based on cost tier and capabilities.
     *
     * @param array{
     *   cost_tier?: string,
     *   deployment?: string,
     *   task?: string,
     *   min_speed?: int,
     *   min_reasoning?: int,
     *   min_intelligence?: int,
     *   prefer?: string,
     *   limit?: int
     * } $criteria
     * @return array<int, array<string, mixed>>
     */
    public function recommend(array $criteria = []): array
    {
        $models = $this->loadGraphNodes();
        $costTier = isset($criteria['cost_tier']) ? strtolower((string) $criteria['cost_tier']) : null;
        $deployment = isset($criteria['deployment']) ? strtolower((string) $criteria['deployment']) : null;
        $task = isset($criteria['task']) ? strtolower((string) $criteria['task']) : null;
        $minSpeed = (int) ($criteria['min_speed'] ?? 0);
        $minReasoning = (int) ($criteria['min_reasoning'] ?? 0);
        $minIntelligence = (int) ($criteria['min_intelligence'] ?? 0);
        $prefer = isset($criteria['prefer']) ? strtolower((string) $criteria['prefer']) : null;
        $limit = max(1, (int) ($criteria['limit'] ?? 3));

        $filtered = array_filter($models, static function (array $m) use (
            $costTier,
            $deployment,
            $minSpeed,
            $minReasoning,
            $minIntelligence
        ): bool {
            if ($costTier !== null && $costTier !== '' && ($m['cost_tier'] ?? '') !== $costTier) {
                return false;
            }
            if ($deployment !== null && $deployment !== '' && ($m['deployment'] ?? '') !== $deployment) {
                return false;
            }
            if (($m['speed_score'] ?? 0) < $minSpeed) {
                return false;
            }
            if (($m['reasoning_score'] ?? 0) < $minReasoning) {
                return false;
            }
            if (($m['intelligence_score'] ?? 0) < $minIntelligence) {
                return false;
            }
            return true;
        });

        $scored = [];
        foreach ($filtered as $model) {
            $score = $this->scoreModel($model, $task, $prefer);
            $model['match_score'] = $score;
            $scored[] = $model;
        }

        usort($scored, static fn (array $a, array $b): int => $b['match_score'] <=> $a['match_score']);

        return array_slice($scored, 0, $limit);
    }

    /**
     * Format recommended models as concise context that can be injected into a model prompt.
     */
    public function toPromptContext(array $criteria = []): string
    {
        $recommendations = $this->recommend($criteria);
        if ($recommendations === []) {
            return 'No matching models found in the model graph for the given criteria.';
        }

        $lines = ['Recommended models from Knowledge Graph:'];
        foreach ($recommendations as $m) {
            $bestAt = implode(', ', $m['best_at'] ?? []);
            $lines[] = sprintf(
                '- %s (%s | %s | cost: %s | speed: %s/10, reasoning: %s/10, intelligence: %s/10) — Best at: %s. %s',
                $m['id'],
                $m['provider'],
                $m['deployment'],
                $m['cost_tier'],
                $m['speed_score'],
                $m['reasoning_score'],
                $m['intelligence_score'],
                $bestAt,
                $m['description']
            );
        }

        return implode("\n", $lines);
    }

    /** @return array<int, array<string, mixed>> */
    private function loadCatalog(): array
    {
        if (function_exists('config')) {
            $cfg = config('ai_models_catalog');
            if (is_array($cfg) && $cfg !== []) {
                return $cfg;
            }
        }

        $path = dirname(__DIR__, 3) . '/config/ai_models_catalog.php';
        /** @var array<int, array<string, mixed>> $data */
        $data = require $path;

        return $data;
    }

    /** @return array<int, array<string, mixed>> */
    private function loadGraphNodes(): array
    {
        $path = $this->localGraphPath();
        if (is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
            if (is_array($decoded) && isset($decoded['nodes']['models']) && is_array($decoded['nodes']['models'])) {
                return $decoded['nodes']['models'];
            }
        }

        return $this->loadCatalog();
    }

    private function scoreModel(array $model, ?string $task, ?string $prefer): float
    {
        $speed = (float) ($model['speed_score'] ?? 5);
        $reasoning = (float) ($model['reasoning_score'] ?? 5);
        $intelligence = (float) ($model['intelligence_score'] ?? 5);

        $score = match ($prefer) {
            'speed' => ($speed * 2.0) + $reasoning + $intelligence,
            'reasoning' => $speed + ($reasoning * 2.0) + $intelligence,
            'intelligence' => $speed + $reasoning + ($intelligence * 2.0),
            default => $speed + $reasoning + $intelligence,
        };

        if ($task !== null && $task !== '') {
            $bestAt = array_map('strtolower', $model['best_at'] ?? []);
            if (in_array($task, $bestAt, true)) {
                $score += 10.0;
            } elseif (str_contains(strtolower((string) ($model['description'] ?? '')), $task)) {
                $score += 4.0;
            }
        }

        return $score;
    }

    /** @param array<int, array<string, mixed>> $models */
    private function syncToNeo4j(array $models): void
    {
        $cypher = <<<'CYPHER'
MERGE (m:AiModel {id: $id})
SET m.name = $name,
    m.provider = $provider,
    m.deployment = $deployment,
    m.cost_tier = $cost_tier,
    m.speed = $speed,
    m.speed_score = $speed_score,
    m.reasoning = $reasoning,
    m.reasoning_score = $reasoning_score,
    m.intelligence = $intelligence,
    m.intelligence_score = $intelligence_score,
    m.context_window = $context_window,
    m.description = $description
MERGE (c:CostTier {name: $cost_tier})
MERGE (m)-[:HAS_COST_TIER]->(c)
MERGE (d:DeploymentMode {name: $deployment})
MERGE (m)-[:RUNS_AS]->(d)
WITH m
UNWIND $best_at AS capName
MERGE (cap:Capability {name: capName})
MERGE (m)-[:BEST_AT]->(cap)
CYPHER;

        foreach ($models as $model) {
            $this->graph->run($cypher, [
                'id' => $model['id'],
                'name' => $model['name'],
                'provider' => $model['provider'],
                'deployment' => $model['deployment'],
                'cost_tier' => $model['cost_tier'],
                'speed' => $model['speed'],
                'speed_score' => $model['speed_score'],
                'reasoning' => $model['reasoning'],
                'reasoning_score' => $model['reasoning_score'],
                'intelligence' => $model['intelligence'],
                'intelligence_score' => $model['intelligence_score'],
                'context_window' => $model['context_window'],
                'description' => $model['description'],
                'best_at' => $model['best_at'] ?? [],
            ]);
        }
    }

    /** @param array<int, array<string, mixed>> $models */
    private function writeLocalGraph(array $models): string
    {
        $path = $this->localGraphPath();
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $edges = [];
        foreach ($models as $m) {
            $edges[] = ['from' => $m['id'], 'type' => 'HAS_COST_TIER', 'to' => $m['cost_tier']];
            $edges[] = ['from' => $m['id'], 'type' => 'RUNS_AS', 'to' => $m['deployment']];
            foreach ($m['best_at'] ?? [] as $cap) {
                $edges[] = ['from' => $m['id'], 'type' => 'BEST_AT', 'to' => $cap];
            }
        }

        $payload = [
            'generated_at' => gmdate('c'),
            'nodes' => ['models' => $models],
            'edges' => $edges,
        ];

        file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    private function localGraphPath(): string
    {
        if (function_exists('storage_path')) {
            return storage_path(self::GRAPH_STORAGE_RELATIVE);
        }

        return dirname(__DIR__, 3) . '/storage/' . self::GRAPH_STORAGE_RELATIVE;
    }
}
