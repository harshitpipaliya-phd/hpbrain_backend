<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Ai\AiProvider;
use App\Domain\Ai\AiRequest;
use App\Domain\Ai\AiResponse;
use App\Domain\GraphRag\Evaluation\GraphRagEvaluationDataset;
use App\Domain\GraphRag\EvidenceCitationBuilder;
use App\Domain\GraphRag\EvidenceOrchestrator;
use App\Domain\GraphRag\RagEvidenceItem;
use App\Services\RetrievalService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Evaluation & Integration layer, Enterprise Brain — a point-in-time,
 * informational performance snapshot of the Shared Evidence Contract
 * pipeline. See `docs/shared-graph-rag/BENCHMARK_RESULTS.md`'s own header:
 * this is NOT a CI gate and this dev environment's data volume is not
 * representative of production.
 */
final class GraphRagBenchmarkCommand extends Command
{
    protected $signature = 'graphrag:benchmark {tenantId} {--iterations=50}';

    protected $description = 'Point-in-time wall-clock/memory benchmark of EvidenceOrchestrator::build(), the full evidence+citation pipeline, and RetrievalService::searchDocuments() — informational only, not a CI gate';

    private const SYNTHETIC_CORPUS_SIZE = 150;

    public function handle(): int
    {
        $tenantId = (string) $this->argument('tenantId');
        $iterations = max(1, (int) $this->option('iterations'));

        $this->info('GraphRAG Benchmark — tenant '.$tenantId.' — '.$iterations.' iterations');

        config(['brain.ai.provider' => 'test-provider']);
        $this->laravel->instance(AiProvider::class, $this->fakeProvider());

        GraphRagEvaluationDataset::seedFixtures($tenantId);
        $this->seedSyntheticCorpus($tenantId);
        $this->info('Fixture + synthetic corpus seeded ('.self::SYNTHETIC_CORPUS_SIZE.' extra documents).');

        $query = 'graphrag-eval-leave-accrual-cap'; // a real, keyword-matchable fixture query.

        $orchestrator = $this->laravel->make(EvidenceOrchestrator::class);
        $citationBuilder = $this->laravel->make(EvidenceCitationBuilder::class);
        $ai = $this->laravel->make(\App\Domain\Ai\AiGateway::class);
        $retrieval = $this->laravel->make(RetrievalService::class);

        $peakBefore = memory_get_peak_usage(true);

        $orchestratorMs = $this->time($iterations, static function () use ($orchestrator, $tenantId, $query): void {
            $orchestrator->build($tenantId, $query);
        });

        $roundTripMs = $this->time($iterations, function () use ($orchestrator, $citationBuilder, $ai, $tenantId, $query): void {
            $this->runFullPipelineOnce($orchestrator, $citationBuilder, $ai, $tenantId, $query);
        });

        $retrievalMs = $this->time($iterations, static function () use ($retrieval, $tenantId, $query): void {
            $retrieval->searchDocuments($tenantId, $query);
        });

        $peakAfter = memory_get_peak_usage(true);

        $stats = [
            'orchestrator' => $this->stats($orchestratorMs),
            'roundTrip' => $this->stats($roundTripMs),
            'retrieval' => $this->stats($retrievalMs),
        ];

        $this->printResults($iterations, $stats, $peakAfter);

        $path = $this->writeResultsDoc($tenantId, $iterations, $stats, $peakBefore, $peakAfter);
        $this->info('Results written to '.$path);

        return self::SUCCESS;
    }

    private function runFullPipelineOnce(
        EvidenceOrchestrator $orchestrator,
        EvidenceCitationBuilder $citationBuilder,
        \App\Domain\Ai\AiGateway $ai,
        string $tenantId,
        string $query,
    ): void {
        $evidence = $orchestrator->build($tenantId, $query);

        $documents = array_map(static fn (RagEvidenceItem $item): array => [
            'id' => $item->evidenceId,
            'type' => (string) ($item->provenanceMetadata['originalType'] ?? $item->evidenceType),
            'content' => $item->evidenceContent,
            'score' => $item->relevanceScore,
        ], $evidence->items);

        $response = $ai->completeWithRag(
            $tenantId,
            'graphrag-benchmark-harness',
            'graphrag_benchmark',
            new AiRequest(
                systemPrompt: 'Answer using only the retrieved context. Return evidenceRefs.',
                userPrompt: $query,
                responseSchema: ['answer' => 'string', 'evidenceRefs' => ['string']],
                maxTokens: 700,
                temperature: 0.2,
            ),
            ['documents' => $documents],
        );

        if ($response->finishReason === 'no_context') {
            return;
        }

        $json = $response->json();

        if ($json === null || ! isset($json['answer'])) {
            return;
        }

        $claimedRefs = array_values(array_filter((array) ($json['evidenceRefs'] ?? []), 'is_string'));
        $citationBuilder->buildFromEvidenceResult($claimedRefs, $evidence);
    }

    /** @param  callable(): void  $work  @return array<int, float> wall-clock ms per iteration, sorted ascending */
    private function time(int $iterations, callable $work): array
    {
        $samples = [];

        for ($i = 0; $i < $iterations; $i++) {
            $start = hrtime(true);
            $work();
            $samples[] = (hrtime(true) - $start) / 1_000_000; // ns -> ms
        }

        sort($samples);

        return $samples;
    }

    /** @param  array<int, float>  $sortedMs @return array{p50: float, p95: float, p99: float, mean: float, min: float, max: float} */
    private function stats(array $sortedMs): array
    {
        if ($sortedMs === []) {
            return ['p50' => 0.0, 'p95' => 0.0, 'p99' => 0.0, 'mean' => 0.0, 'min' => 0.0, 'max' => 0.0];
        }

        return [
            'p50' => $this->percentile($sortedMs, 50),
            'p95' => $this->percentile($sortedMs, 95),
            'p99' => $this->percentile($sortedMs, 99),
            'mean' => round(array_sum($sortedMs) / count($sortedMs), 3),
            'min' => round($sortedMs[0], 3),
            'max' => round($sortedMs[count($sortedMs) - 1], 3),
        ];
    }

    /** @param  array<int, float>  $sortedMs */
    private function percentile(array $sortedMs, float $p): float
    {
        $index = (int) ceil($p / 100 * count($sortedMs)) - 1;
        $index = max(0, min($index, count($sortedMs) - 1));

        return round($sortedMs[$index], 3);
    }

    private function fakeProvider(): AiProvider
    {
        return new class implements AiProvider
        {
            public function complete(AiRequest $request): AiResponse
            {
                preg_match_all('/\[\S+ ([^\]]+)\]/', $request->userPrompt, $matches);
                $evidenceRefs = array_values(array_unique($matches[1] ?? []));

                return new AiResponse(
                    content: (string) json_encode(['answer' => 'benchmark answer', 'evidenceRefs' => $evidenceRefs]),
                    model: 'graphrag-benchmark-fake-model',
                );
            }
        };
    }

    /**
     * Extra, unembedded `hpbrain_knowledge_assets` rows with no relation to
     * any dataset case — a bigger corpus for `RetrievalService::
     * searchDocuments()`'s keyword `LIKE` fallback and `EvidenceOrchestrator`
     * to scan over, closer (though still nowhere near production scale) to a
     * real tenant's document count than the 8-row dataset fixture alone.
     */
    private function seedSyntheticCorpus(string $tenantId): void
    {
        $now = now();
        $rows = [];

        for ($i = 0; $i < self::SYNTHETIC_CORPUS_SIZE; $i++) {
            $rows[] = [
                'id' => 'gb'.md5('graphrag-benchmark-synthetic:'.$tenantId.':'.$i),
                'tenant_id' => $tenantId,
                'title' => 'Synthetic benchmark document #'.$i,
                'category' => 'synthetic',
                'content' => 'Synthetic benchmark filler content, document #'.$i.', with some unrelated words '
                    .'to pad the corpus for GraphRAG benchmarking purposes only.',
                'tags' => json_encode(['synthetic', 'benchmark']),
                'confidence' => 0.5,
                'related_person_ids' => json_encode([]),
                'related_capability_ids' => json_encode([]),
                'reuse_count' => 0,
                'status' => 'active',
                'created_by' => 'graphrag_benchmark_harness',
                'created_date' => $now,
                'updated_date' => $now,
            ];
        }

        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('hpbrain_knowledge_assets')->insertOrIgnore($chunk);
        }
    }

    /** @param  array<string, array{p50: float, p95: float, p99: float, mean: float, min: float, max: float}>  $stats */
    private function printResults(int $iterations, array $stats, int $peakMemory): void
    {
        $rows = [];

        foreach ($stats as $label => $s) {
            $rows[] = [$label, $s['p50'], $s['p95'], $s['p99'], $s['mean'], $s['min'], $s['max']];
        }

        $this->table(['Metric', 'p50 ms', 'p95 ms', 'p99 ms', 'mean ms', 'min ms', 'max ms'], $rows);
        $this->info('Peak memory (memory_get_peak_usage(true)): '.round($peakMemory / 1024 / 1024, 2).' MB');
        $this->comment('Iterations: '.$iterations.'. Informational / point-in-time — NOT a CI gate.');
    }

    /** @param  array<string, array{p50: float, p95: float, p99: float, mean: float, min: float, max: float}>  $stats */
    private function writeResultsDoc(string $tenantId, int $iterations, array $stats, int $peakBefore, int $peakAfter): string
    {
        $path = base_path('docs/shared-graph-rag/BENCHMARK_RESULTS.md');

        $lines = [];
        $lines[] = '# GraphRAG Benchmark Results';
        $lines[] = '';
        $lines[] = '## What this is, and is not';
        $lines[] = '';
        $lines[] = '**Informational and point-in-time only. This is NOT a CI gate and these numbers are NOT a';
        $lines[] = 'performance SLA.** Generated by `php artisan graphrag:benchmark '.$tenantId.' --iterations='.$iterations.'`';
        $lines[] = 'on a single developer machine, against a corpus of 8 dataset-fixture documents plus '
            .self::SYNTHETIC_CORPUS_SIZE.' synthetic filler';
        $lines[] = 'documents — nowhere near a real tenant\'s production document/signal/learning volume. No';
        $lines[] = 'conclusion about production latency should be drawn from these absolute numbers; at most they';
        $lines[] = 'are a baseline to compare a FUTURE run on the SAME machine against.';
        $lines[] = '';
        $lines[] = 'No live AI provider was called — the same deterministic echo-back fake `AiProvider`';
        $lines[] = '`GraphRagEvaluationService`/`EbOrganizationalQueryEndToEndTest` use. The "round trip" row therefore';
        $lines[] = 'excludes real model latency entirely; it only measures this codebase\'s own orchestration,';
        $lines[] = 'citation-validation and audit-logging overhead.';
        $lines[] = '';
        $lines[] = '**"Round trip" here means the in-process pipeline (`EvidenceOrchestrator::build()` -> citation';
        $lines[] = 'validation -> `AiGateway::completeWithRag()`), replicated directly — the same choice';
        $lines[] = '`GraphRagEvaluationService` makes and documents — NOT a literal HTTP request through Laravel\'s';
        $lines[] = 'router and `jwt`/`tenant`/`permission:create` middleware stack. Route-middleware overhead is';
        $lines[] = 'therefore excluded from this number.';
        $lines[] = '';
        $lines[] = '## Results ('.$iterations.' iterations)';
        $lines[] = '';
        $lines[] = '| Metric | p50 ms | p95 ms | p99 ms | mean ms | min ms | max ms |';
        $lines[] = '|---|---|---|---|---|---|---|';

        $labels = [
            'orchestrator' => 'EvidenceOrchestrator::build() alone',
            'roundTrip' => 'Full in-process pipeline (orchestrator + citation + completeWithRag, fake provider)',
            'retrieval' => 'RetrievalService::searchDocuments() alone',
        ];

        foreach ($stats as $key => $s) {
            $lines[] = sprintf(
                '| %s | %.3f | %.3f | %.3f | %.3f | %.3f | %.3f |',
                $labels[$key] ?? $key,
                $s['p50'], $s['p95'], $s['p99'], $s['mean'], $s['min'], $s['max'],
            );
        }

        $lines[] = '';
        $lines[] = '| Memory | Value |';
        $lines[] = '|---|---|';
        $lines[] = '| `memory_get_peak_usage(true)` before this benchmark\'s timed loops | '
            .round($peakBefore / 1024 / 1024, 2).' MB |';
        $lines[] = '| `memory_get_peak_usage(true)` after this benchmark\'s timed loops | '
            .round($peakAfter / 1024 / 1024, 2).' MB |';
        $lines[] = '';
        $lines[] = '## `RetrievalService::searchDocuments()`\'s O(n) hot path — what was, and was not, exercised';
        $lines[] = '';
        $lines[] = 'This repo\'s own `RetrievalService::searchDocumentsSemantic()` cosine-scans every CURRENT-model/';
        $lines[] = 'version embedded row for the tenant in PHP (confirmed by reading the implementation — not';
        $lines[] = 'behind a vector index), which is the documented O(n) hot path. Reaching it requires a live,';
        $lines[] = 'configured embedding provider (`GeminiProvider::fromConfig()->embed()` — a real network call)';
        $lines[] = 'to embed the QUERY itself; under this environment\'s default (`AI_PROVIDER=""`, same as';
        $lines[] = '`phpunit.xml`/CI), that call fails and `RetrievalService` falls back to its keyword `LIKE` path';
        $lines[] = 'for every row. The `retrieval` row above therefore measures the keyword-fallback path only, not';
        $lines[] = 'the semantic cosine-scan path — the same limitation `App\\Services\\EvaluationService`\'s own';
        $lines[] = 'pre-existing RAG harness has in this environment. This was not worked around with a fake';
        $lines[] = 'embedding provider because `RetrievalService` calls `GeminiProvider` directly rather than through';
        $lines[] = 'an injected interface — there is no seam to substitute one without touching retrieval code,';
        $lines[] = 'which this initiative does not do.';
        $lines[] = '';
        $lines[] = '## Performance tuning recommendations (proposed, not implemented unless noted)';
        $lines[] = '';
        $lines[] = '**(a) A file-cache for the evidence-retrieval step.** Proposed key shape, following the EXACT';
        $lines[] = 'idiom `AiController::summarizeEvidence()` already uses (`Cache::store(\'file\')`, a versioned key';
        $lines[] = 'prefix, a short TTL):';
        $lines[] = '';
        $lines[] = '```php';
        $lines[] = '$cacheKey = \'graph_rag:evidence:v1:\'.$tenantId.\':\'.sha1($query).\':\'';
        $lines[] = '    .($subjectType ?? \'\').\':\'.($subjectId ?? \'\');';
        $lines[] = '$cached = Cache::store(\'file\')->get($cacheKey);';
        $lines[] = '```';
        $lines[] = '';
        $lines[] = 'CRITICAL: a cache hit must NEVER short-circuit authorization. `role`/`roleCategory` must never be';
        $lines[] = 'part of the cached value, and `EvidenceAccessGate` must always be re-applied fresh against the';
        $lines[] = 'CURRENT caller\'s roleCategory even when the underlying evidence list came from cache — caching';
        $lines[] = 'the gate\'s OUTPUT would let a since-revoked or since-escalated role see a stale decision. Not';
        $lines[] = 'implemented here: it touches `EvidenceOrchestrator::build()`, which this initiative\'s own brief';
        $lines[] = 'explicitly excludes from any change ("Do NOT touch any existing retrieval/evidence/graph code").';
        $lines[] = '';
        $lines[] = '**(b) `graph_rag.retries.{max_attempts,backoff_ms}`** — a new config block for the ONE AI-provider';
        $lines[] = 'call `KnowledgeAskController::ask()` makes (`AiGateway::completeWithRag()`), not for retrieval.';
        $lines[] = 'Proposed shape:';
        $lines[] = '';
        $lines[] = '```php';
        $lines[] = '\'retries\' => [';
        $lines[] = '    \'max_attempts\' => env(\'GRAPH_RAG_AI_MAX_ATTEMPTS\', 1), // 1 = today\'s behavior, unchanged';
        $lines[] = '    \'backoff_ms\' => env(\'GRAPH_RAG_AI_RETRY_BACKOFF_MS\', 250),';
        $lines[] = '],';
        $lines[] = '```';
        $lines[] = '';
        $lines[] = 'Not implemented here, for the same reason as (a): it would change `KnowledgeAskController`\'s';
        $lines[] = 'existing `catch (Throwable)` -> `ai_call_failed` behavior, which is outside this initiative\'s';
        $lines[] = 'additive-only scope.';
        $lines[] = '';
        $lines[] = '**(c) Missing `tenant_id` index check — none found.** Every hot table this benchmark actually';
        $lines[] = 'touches already has a `tenant_id`-leading index per';
        $lines[] = '`database/migrations/2026_08_02_000100_backfill_missing_indexes.php`:';
        $lines[] = '`hpbrain_knowledge_assets` (`idx_knowledge_assets_tenant` on `tenant_id, category`),';
        $lines[] = '`hpbrain_learnings` (`idx_learnings_tenant`), `hpbrain_eso_definitions`';
        $lines[] = '(`idx_eso_definitions_org`, `idx_eso_definitions_kasba_node`), `hpbrain_evidence`';
        $lines[] = '(`idx_evidence_tenant`), and `hpbrain_signals` (`idx_signals_tenant`). No new index is proposed —';
        $lines[] = 'this was checked against the real migration, not assumed.';
        $lines[] = '';

        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }
}
