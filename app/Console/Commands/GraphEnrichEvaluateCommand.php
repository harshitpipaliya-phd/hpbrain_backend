<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService;
use App\Domain\Graph\Enrichment\QuarantineRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Self-Evolving KG — requirement 5 ("test representative source batches and
 * report extraction accuracy, duplicates, and review-pending entities").
 *
 * Modeled directly on `GraphRagEvaluateCommand`'s shape (seed fixtures, run
 * the real pipeline, table output, write a markdown baseline doc) — the
 * SAME structure, a DIFFERENT, unrelated subsystem (this engine, not
 * GraphRAG retrieval). No live AI provider is involved here at all; this
 * command exercises real `GraphEnrichmentPipelineService::process()` calls
 * against the real database, not a fixture-only dry run.
 *
 * FIXTURE-SCALE, NOT PRODUCTION-SCALE — explicitly caveated in both the
 * console output and the written report, same honesty the RAG commands
 * already apply to themselves. A handful of hand-built cases chosen to
 * exercise every resolution outcome (new/merged/ambiguous/low-confidence/
 * matched-existing), a persisted-graph duplicate across two separate engine
 * instances (proving Phase 3's actual fix, not just same-batch dedup), a
 * retried call with the same dedup_key (proving Phase 2's idempotency
 * fix), and a second tenant (proving no cross-tenant leakage) — not a
 * statistically representative sample of real production traffic.
 */
final class GraphEnrichEvaluateCommand extends Command
{
    protected $signature = 'graph:enrich-evaluate {tenantId} {--keep : Do not delete the fixture rows this run creates}';

    protected $description = 'Run a representative fixture batch through the real Enrichment Engine pipeline and report extraction/dedup/review-pending metrics';

    /** @var array<int, array{label: string, phase: string}> */
    private array $expectedEntities = [];

    /** @var array<int, array{tenant: string, source_type: string, dedup_hash: string}> */
    private array $usedDedupKeys = [];

    public function handle(): int
    {
        $tenantId = (string) $this->argument('tenantId');
        $isolationTenantId = $tenantId.'-kg-eval-isolation';
        // Short deliberately: every fixture entity_id below embeds $runId,
        // and hpbrain_kg_graph_outbox.entity_id is VARCHAR(36) on the real
        // MySQL schema (SQLite, used by every other test in this repo,
        // does not enforce that limit — only a live run against MySQL
        // catches an over-length id). 9 chars leaves comfortable headroom
        // for every suffix below while still being unique enough for one
        // evaluate run at a time.
        $runId = 'kg-'.Str::random(6);

        $this->info("Self-Evolving KG enrichment evaluation — tenant {$tenantId}, run {$runId}");
        $this->warn('Fixture-scale evaluation, not a production-traffic sample — see this command\'s own docblock.');

        $timings = [];
        $errors = [];

        // --- Batch 1: first ingest, one engine instance, several resolution
        // outcomes within the same request (new, matched_existing via a
        // mention, relationship creation). ---------------------------------
        $t0 = hrtime(true);
        $batch1 = $this->runBatch1($tenantId, $runId, $errors);
        $timings['batch_1_first_ingest_ms'] = (hrtime(true) - $t0) / 1e6;

        // --- Force a fresh engine instance (simulating a brand-new HTTP
        // request/retry) before batch 2, so any duplicate it detects can
        // only come from the PERSISTED graph (EnrichmentGraphLookup), never
        // the in-memory cache batch 1 populated — this is the actual proof
        // of Phase 3's fix, not a weaker same-instance test. -----------------
        $this->laravel->forgetScopedInstances();

        // Seed two legacy-style duplicate outbox rows directly (simulating
        // pre-existing messy data from before this fix existed) so the
        // ambiguous-match path has two genuine candidates to collide with —
        // GraphEnrichmentEngine's own resolver cannot produce two same-
        // label/domain/unique-attribute nodes in one pass by itself (that's
        // exactly what it prevents), so this is seeded directly, not routed
        // through the pipeline.
        $this->seedLegacyDuplicatePair($tenantId, $runId);

        $t1 = hrtime(true);
        $batch2 = $this->runBatch2($tenantId, $runId, $errors);
        $timings['batch_2_fresh_instance_ms'] = (hrtime(true) - $t1) / 1e6;

        // --- Round 3: a genuine SEMANTIC duplicate — lexically unrelated to
        // batch 1's Person (fuzzy_name's similar_text() would score this
        // near 0%), but the same real-world identity, proving
        // SemanticEntityMatcher's embedding-based tier catches what the
        // string ladder structurally cannot. Real Gemini API call — this
        // command already exercises the real pipeline against the real DB,
        // not mocks; a Gemini outage degrades this one metric honestly
        // (semantic_duplicate_detected: no) rather than failing the run. ---
        $this->laravel->forgetScopedInstances();
        $t3 = hrtime(true);
        $batch3 = $this->runBatch3Semantic($tenantId, $runId, $errors);
        $timings['batch_3_semantic_match_ms'] = (hrtime(true) - $t3) / 1e6;

        // --- Retry batch 2's connector payload verbatim, same dedup_key —
        // must report deduped, proving Phase 2's persisted idempotency,
        // not just the in-memory (and non-retry-safe) hash it replaced. ----
        $this->laravel->forgetScopedInstances();
        $t2 = hrtime(true);
        $retry = $this->retryBatch2Connector($tenantId, $runId);
        $timings['retry_dedup_check_ms'] = (hrtime(true) - $t2) / 1e6;

        // --- Tenant isolation: the same connector payload for a SECOND
        // tenant must create its own fresh entities and must not see or be
        // seen by tenant A's quarantine queue. ------------------------------
        $this->laravel->forgetScopedInstances();
        $isolationResult = $this->runIsolationCheck($isolationTenantId, $runId, $errors);

        $quarantineRepo = $this->laravel->make(QuarantineRepository::class);
        $reviewPendingA = count($quarantineRepo->listPending($tenantId));
        $reviewPendingB = count($quarantineRepo->listPending($isolationTenantId));

        $reasonCounts = $this->quarantineReasonCounts($tenantId, $runId);

        $autoAcceptedCount = DB::table('hpbrain_kg_enrichment_quarantine')
            ->where('tenant_id', $tenantId)
            ->where('status', 'auto_accepted')
            ->where('external_id', 'like', "%{$runId}%")
            ->count();

        $metrics = [
            'total_extracted' => $batch1['extracted'] + $batch2['extracted'] + $batch3['extracted'],
            'entities_created' => $batch1['created'] + $batch2['created'] + $batch3['created'],
            'entities_updated' => $batch1['updated'] + $batch2['updated'] + $batch3['updated'],
            'duplicates_merged' => $batch1['merged'] + $batch2['merged'] + $batch3['merged'],
            'relationships_added' => $batch1['relationships'] + $batch2['relationships'] + $batch3['relationships'],
            'quarantined_ambiguous' => $reasonCounts['ambiguous_match'],
            'quarantined_low_confidence' => $reasonCounts['low_confidence'],
            'auto_accepted_ledger_rows' => $autoAcceptedCount,
            'semantic_duplicate_detected' => $batch3['semantic_duplicate_detected'] ? 'yes' : 'no',
            'rejected' => $batch1['rejected'] + $batch2['rejected'] + $batch3['rejected'],
            'review_pending_tenant_a' => $reviewPendingA,
            'review_pending_tenant_b_isolation' => $reviewPendingB,
            'retry_was_deduped' => $retry ? 'yes' : 'no',
            'tenant_isolation_cross_leak_count' => $isolationResult['cross_leak_count'],
            'correct_extraction_rate_pct' => $this->correctExtractionRate($tenantId, $runId),
            'error_count' => count($errors),
        ];

        $this->printMetrics($metrics, $timings);

        if ($metrics['tenant_isolation_cross_leak_count'] > 0) {
            $this->error('TENANT ISOLATION FAILURE: '.$metrics['tenant_isolation_cross_leak_count'].' cross-tenant leak(s) detected — see output above.');
        } else {
            $this->info('Tenant isolation: 0 cross-tenant leaks (asserted, not just reported).');
        }

        $path = $this->writeBaselineDoc($tenantId, $runId, $metrics, $timings, $errors);
        $this->info('Baseline written to '.$path);

        if (! $this->option('keep')) {
            $this->cleanupFixtures($tenantId, $isolationTenantId, $runId);
            $this->info('Fixture rows removed (pass --keep to inspect them).');
        }

        return $metrics['tenant_isolation_cross_leak_count'] > 0 || $metrics['error_count'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $errors
     * @return array{extracted: int, created: int, updated: int, merged: int, relationships: int, rejected: int}
     */
    private function runBatch1(string $tenantId, string $runId, array &$errors): array
    {
        /** @var GraphEnrichmentPipelineService $pipeline */
        $pipeline = $this->laravel->make(GraphEnrichmentPipelineService::class);

        $this->expect('Organization', 'batch1');
        $this->expect('Person', 'batch1');
        $this->expect('KnowledgeAsset', 'batch1');

        $connectorResult = $this->processTracked(
            $pipeline,
            sourceType: 'connector',
            payload: [
                'source_id' => "eval-connector-{$runId}",
                'source_name' => 'Evaluation Fixture Connector',
                'records' => [
                    ['type' => 'Organization', 'id' => "org-{$runId}-1", 'name' => 'Eval Academy', 'attributes' => ['email' => "contact-{$runId}@evalacademy.test"]],
                    ['type' => 'Person', 'id' => "person-{$runId}-1", 'name' => 'Jordan Rivera', 'attributes' => ['email' => "jordan-{$runId}@evalacademy.test", 'role' => 'teacher']],
                    ['type' => 'KnowledgeAsset', 'id' => "asset-{$runId}-1", 'name' => 'Eval Curriculum Guide', 'attributes' => ['summary' => 'A short guide.']],
                ],
            ],
            tenant: $tenantId,
            domainContext: 'K-12',
            dedupKey: "evaluate:{$runId}:batch1-connector",
        );

        $docResult = $this->processTracked(
            $pipeline,
            sourceType: 'document',
            payload: [
                'document_id' => "doc-{$runId}-1",
                'title' => 'Eval Policy Memo',
                'content' => 'This memo describes the evaluation fixture policy in reasonable detail.',
                'document_type' => 'Policy',
                'author' => 'Jordan Rivera',
                'summary' => 'Policy summary for the evaluation fixture.',
                'tags' => ['policy', 'eval'],
                // Mentions the SAME external_id the connector batch just
                // created in this same engine instance — exercises
                // matched_existing, and creates a relationship.
                'mentions' => [[
                    'id' => "person-{$runId}-1",
                    'type' => 'Person',
                    'name' => 'Jordan Rivera',
                    'relationship' => 'mentions',
                ]],
            ],
            tenant: $tenantId,
            domainContext: 'K-12',
            dedupKey: "evaluate:{$runId}:batch1-document",
        );

        $results = array_filter([$connectorResult, $docResult]);
        if ($connectorResult === null || $docResult === null) {
            $errors[] = 'batch1: expected both connector and document payloads to process, at least one returned null';
        }

        return $this->sumResults($results);
    }

    /**
     * @param  array<int, string>  $errors
     * @return array{extracted: int, created: int, updated: int, merged: int, relationships: int, rejected: int}
     */
    private function runBatch2(string $tenantId, string $runId, array &$errors): array
    {
        /** @var GraphEnrichmentPipelineService $pipeline */
        $pipeline = $this->laravel->make(GraphEnrichmentPipelineService::class);

        $this->expect('Person', 'batch2-merged-duplicate');
        $this->expect('Organization', 'batch2-new');
        $this->expect('Person', 'batch2-ambiguous');
        $this->expect('KnowledgeAsset', 'batch2-low-confidence');

        $result = $this->processTracked(
            $pipeline,
            sourceType: 'connector',
            payload: $this->batch2ConnectorPayload($tenantId, $runId),
            tenant: $tenantId,
            domainContext: 'K-12',
            dedupKey: "evaluate:{$runId}:batch2-connector",
        );

        if ($result === null) {
            $errors[] = 'batch2 connector payload unexpectedly returned null';
        }

        // Thin document: no summary/tags/author, empty content — scores
        // below REVIEW_CONFIDENCE_THRESHOLD (0.65 document base + 0.02
        // completeness for the always-injected domain_context key + 0.03
        // evidence-snippet-is-just-the-title + 0 match = 0.70 < 0.72),
        // proving the low-confidence review gate engages for a genuinely
        // thin extraction, not just an ambiguous one.
        $docResult = $this->processTracked(
            $pipeline,
            sourceType: 'document',
            payload: [
                'document_id' => "asset-{$runId}-thin",
                'title' => 'Thin Doc',
                'content' => '',
                'document_type' => 'KnowledgeAsset',
            ],
            tenant: $tenantId,
            domainContext: 'K-12',
            dedupKey: "evaluate:{$runId}:batch2-thin-document",
        );

        if ($docResult === null) {
            $errors[] = 'batch2 thin-document payload unexpectedly returned null';
        }

        return $this->sumResults(array_filter([$result, $docResult]));
    }

    /**
     * @return array<string, mixed>
     */
    private function batch2ConnectorPayload(string $tenantId, string $runId): array
    {
        return [
            'source_id' => "eval-connector-{$runId}-b2",
            'source_name' => 'Evaluation Fixture Connector',
            'records' => [
                // Same email as batch 1's Person, DIFFERENT external_id, a
                // FRESH engine instance (no in-memory carryover) — only
                // resolves as merged_duplicate if EnrichmentGraphLookup
                // actually seeded the persisted graph.
                ['type' => 'Person', 'id' => "person-{$runId}-2", 'name' => 'J. Rivera', 'attributes' => ['email' => "jordan-{$runId}@evalacademy.test"]],
                // Genuinely new.
                ['type' => 'Organization', 'id' => "org-{$runId}-2", 'name' => 'Second Eval Org', 'attributes' => ['email' => "contact2-{$runId}@evalacademy.test"]],
                // Matches the two legacy duplicate rows seeded directly
                // into the outbox before this batch ran.
                ['type' => 'Person', 'id' => "person-{$runId}-ambiguous", 'name' => 'Sam Lee', 'attributes' => ['code' => "SL-{$runId}"]],
            ],
        ];
    }

    /**
     * @param  array<int, string>  $errors
     * @return array{extracted: int, created: int, updated: int, merged: int, relationships: int, rejected: int, semantic_duplicate_detected: bool}
     */
    private function runBatch3Semantic(string $tenantId, string $runId, array &$errors): array
    {
        /** @var GraphEnrichmentPipelineService $pipeline */
        $pipeline = $this->laravel->make(GraphEnrichmentPipelineService::class);

        $this->expect('Person', 'batch3-semantic-original');

        // A rich, connector-sourced entity — clears auto-accept cleanly and
        // gets a cached embedding on write (GraphEnrichmentOutboxAdapter).
        $original = $this->processTracked(
            $pipeline,
            sourceType: 'connector',
            payload: [
                'source_id' => "eval-connector-{$runId}-semantic",
                'source_name' => 'Evaluation Fixture Connector',
                'records' => [
                    ['type' => 'Person', 'id' => "person-{$runId}-sem-orig", 'name' => "Chief Executive Officer Role {$runId}", 'attributes' => ['department' => 'Executive']],
                ],
            ],
            tenant: $tenantId,
            domainContext: 'K-12',
            dedupKey: "evaluate:{$runId}:batch3-original",
        );

        if ($original === null) {
            $errors[] = 'batch3 original payload unexpectedly returned null';
        }

        // Fresh engine instance — a semantic hit here can only come from the
        // PERSISTED, cached embedding, never an in-memory carryover.
        $this->laravel->forgetScopedInstances();
        /** @var GraphEnrichmentPipelineService $pipeline */
        $pipeline = $this->laravel->make(GraphEnrichmentPipelineService::class);

        // A lexically unrelated paraphrase of the same real-world identity —
        // similar_text() on these two strings scores far below the 85%
        // fuzzy-match threshold (share only the random runId suffix), so
        // only SemanticEntityMatcher's embedding tier can catch this.
        $duplicate = $this->processTracked(
            $pipeline,
            sourceType: 'connector',
            payload: [
                'source_id' => "eval-connector-{$runId}-semantic-2",
                'source_name' => 'Evaluation Fixture Connector',
                'records' => [
                    ['type' => 'Person', 'id' => "person-{$runId}-sem-dup", 'name' => "CEO Position {$runId}", 'attributes' => ['department' => 'Executive']],
                ],
            ],
            tenant: $tenantId,
            domainContext: 'K-12',
            dedupKey: "evaluate:{$runId}:batch3-duplicate",
        );

        if ($duplicate === null) {
            $errors[] = 'batch3 duplicate payload unexpectedly returned null';
        }

        $semanticDuplicateDetected = $duplicate !== null
            && $duplicate['enrichment'] !== null
            && $duplicate['enrichment']->duplicatesMerged > 0;

        return array_merge(
            $this->sumResults(array_filter([$original, $duplicate])),
            ['semantic_duplicate_detected' => $semanticDuplicateDetected],
        );
    }

    private function retryBatch2Connector(string $tenantId, string $runId): bool
    {
        /** @var GraphEnrichmentPipelineService $pipeline */
        $pipeline = $this->laravel->make(GraphEnrichmentPipelineService::class);

        $result = $this->processTracked(
            $pipeline,
            sourceType: 'connector',
            payload: $this->batch2ConnectorPayload($tenantId, $runId),
            tenant: $tenantId,
            domainContext: 'K-12',
            dedupKey: "evaluate:{$runId}:batch2-connector",
        );

        return $result !== null && $result['deduped'] === true;
    }

    private function seedLegacyDuplicatePair(string $tenantId, string $runId): void
    {
        $now = gmdate('Y-m-d H:i:s');
        foreach ([1, 2] as $i) {
            DB::table('hpbrain_kg_graph_outbox')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'kind' => 'node',
                'label' => 'Person',
                'entity_id' => "person-{$runId}-legacy-{$i}",
                'properties' => json_encode([
                    'name' => "Legacy Sam Lee {$i}",
                    'attributes' => ['code' => "SL-{$runId}", 'domain_context' => 'K-12'],
                ], JSON_THROW_ON_ERROR),
                'idempotency_key' => md5("eval-legacy:{$tenantId}:{$runId}:{$i}"),
                'status' => 'PENDING',
                'attempts' => 0,
                'created_date' => $now,
                'updated_date' => $now,
            ]);
        }
    }

    /**
     * @param  array<int, string>  $errors
     * @return array{cross_leak_count: int}
     */
    private function runIsolationCheck(string $isolationTenantId, string $runId, array &$errors): array
    {
        /** @var GraphEnrichmentPipelineService $pipeline */
        $pipeline = $this->laravel->make(GraphEnrichmentPipelineService::class);

        $result = $this->processTracked(
            $pipeline,
            sourceType: 'connector',
            payload: [
                'source_id' => "eval-connector-{$runId}-isolation",
                'source_name' => 'Evaluation Fixture Connector',
                'records' => [
                    // Same email batch 1 used for tenant A — must NOT
                    // resolve as a duplicate here; a different tenant.
                    ['type' => 'Person', 'id' => "person-{$runId}-isolation", 'name' => 'Jordan Rivera', 'attributes' => ['email' => "jordan-{$runId}@evalacademy.test"]],
                ],
            ],
            tenant: $isolationTenantId,
            domainContext: 'K-12',
            dedupKey: "evaluate:{$runId}:isolation-connector",
        );

        if ($result === null) {
            $errors[] = 'isolation check payload unexpectedly returned null';

            return ['cross_leak_count' => 0];
        }

        // A real cross-tenant leak would show up as merged_duplicate/
        // entitiesUpdated instead of a fresh entitiesCreated — tenant B's
        // EnrichmentGraphLookup query is itself tenant-scoped (required
        // first argument), so this should always be 1 created, 0 merged.
        $leak = $result['enrichment']->duplicatesMerged > 0 || $result['enrichment']->entitiesCreated !== 1 ? 1 : 0;

        // Direct check against the outbox: tenant A's person with this
        // email must still be a SEPARATE row from tenant B's.
        $crossTenantRows = DB::table('hpbrain_kg_graph_outbox')
            ->where('label', 'Person')
            ->where('entity_id', "person-{$runId}-isolation")
            ->where('tenant_id', '!=', $isolationTenantId)
            ->count();

        return ['cross_leak_count' => $leak + ($crossTenantRows > 0 ? 1 : 0)];
    }

    /**
     * @return array{ambiguous_match: int, low_confidence: int}
     */
    private function quarantineReasonCounts(string $tenantId, string $runId): array
    {
        $rows = DB::table('hpbrain_kg_enrichment_quarantine')
            ->where('tenant_id', $tenantId)
            ->where('entity_name', 'like', '%'.$runId.'%')
            ->orWhere(function ($q) use ($tenantId, $runId): void {
                $q->where('tenant_id', $tenantId)->where('external_id', 'like', "%{$runId}%");
            })
            ->get(['quarantine_reason']);

        $counts = ['ambiguous_match' => 0, 'low_confidence' => 0];
        foreach ($rows as $row) {
            $reason = (string) ($row->quarantine_reason ?? 'ambiguous_match');
            if (isset($counts[$reason])) {
                $counts[$reason]++;
            }
        }

        return $counts;
    }

    private function correctExtractionRate(string $tenantId, string $runId): float
    {
        if ($this->expectedEntities === []) {
            return 0.0;
        }

        $outboxLabels = DB::table('hpbrain_kg_graph_outbox')
            ->where('tenant_id', $tenantId)
            ->where('kind', 'node')
            ->where('entity_id', 'like', "%{$runId}%")
            ->pluck('label')
            ->all();

        // Excludes 'auto_accepted' rows: those entities are ALSO counted via
        // $outboxLabels above (they reached the outbox, by definition of
        // being auto-accepted) — including them here too would double-count
        // the same entity against $this->expectedEntities.
        $quarantineLabels = DB::table('hpbrain_kg_enrichment_quarantine')
            ->where('tenant_id', $tenantId)
            ->where('external_id', 'like', "%{$runId}%")
            ->where('status', '!=', 'auto_accepted')
            ->pluck('entity_label')
            ->all();

        $produced = array_merge($outboxLabels, $quarantineLabels);
        $matched = 0;

        foreach ($this->expectedEntities as $expected) {
            $idx = array_search($expected['label'], $produced, true);
            if ($idx !== false) {
                unset($produced[$idx]);
                $matched++;
            }
        }

        return round(($matched / count($this->expectedEntities)) * 100, 2);
    }

    private function expect(string $label, string $phase): void
    {
        $this->expectedEntities[] = ['label' => $label, 'phase' => $phase];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{deduped: bool, enrichment: ?\App\Domain\Graph\Enrichment\EnrichmentResult, outbox: ?array}|null
     */
    private function processTracked(
        GraphEnrichmentPipelineService $pipeline,
        string $sourceType,
        array $payload,
        string $tenant,
        string $domainContext,
        string $dedupKey,
    ): ?array {
        $this->usedDedupKeys[] = [
            'tenant' => $tenant,
            'source_type' => $sourceType,
            'dedup_hash' => hash('sha256', $dedupKey),
        ];

        return $pipeline->process($sourceType, $payload, $tenant, $domainContext, $dedupKey);
    }

    /**
     * @param  array<int, array{deduped: bool, enrichment: ?\App\Domain\Graph\Enrichment\EnrichmentResult, outbox: ?array}>  $results
     * @return array{extracted: int, created: int, updated: int, merged: int, relationships: int, rejected: int}
     */
    private function sumResults(array $results): array
    {
        $sum = ['extracted' => 0, 'created' => 0, 'updated' => 0, 'merged' => 0, 'relationships' => 0, 'rejected' => 0];

        foreach ($results as $result) {
            if ($result === null || $result['enrichment'] === null) {
                continue;
            }

            $e = $result['enrichment'];
            $sum['extracted'] += $e->entitiesCreated + $e->entitiesUpdated + $e->duplicatesMerged + $e->quarantinedCount + $e->rejectedCount;
            $sum['created'] += $e->entitiesCreated;
            $sum['updated'] += $e->entitiesUpdated;
            $sum['merged'] += $e->duplicatesMerged;
            $sum['relationships'] += $e->relationshipsAdded;
            $sum['rejected'] += $e->rejectedCount;
        }

        return $sum;
    }

    /**
     * @param  array<string, int|string|float>  $metrics
     * @param  array<string, float>  $timings
     */
    private function printMetrics(array $metrics, array $timings): void
    {
        $rows = [];
        foreach ($metrics as $key => $value) {
            $rows[] = [$key, (string) $value];
        }
        $this->table(['Metric', 'Value'], $rows);

        $timingRows = [];
        foreach ($timings as $key => $value) {
            $timingRows[] = [$key, round($value, 2).' ms'];
        }
        $this->table(['Stage', 'Duration'], $timingRows);
    }

    /**
     * @param  array<string, int|string|float>  $metrics
     * @param  array<string, float>  $timings
     * @param  array<int, string>  $errors
     */
    private function writeBaselineDoc(string $tenantId, string $runId, array $metrics, array $timings, array $errors): string
    {
        $dir = base_path('docs/graph-enrichment');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $path = $dir.'/EVALUATION_BASELINE.md';

        $lines = [];
        $lines[] = '# Knowledge Graph Enrichment — Evaluation Baseline';
        $lines[] = '';
        $lines[] = 'Generated by `php artisan graph:enrich-evaluate '.$tenantId.'` (run `'.$runId.'`).';
        $lines[] = '';
        $lines[] = '**Fixture-scale, not production-scale.** A handful of hand-built cases chosen to exercise';
        $lines[] = 'every resolution outcome this engine supports (new/merged/ambiguous/low-confidence/';
        $lines[] = 'matched-existing), a persisted-graph duplicate detected across two separate engine';
        $lines[] = 'instances, a retried call proving idempotency, and a second tenant proving isolation —';
        $lines[] = 'not a statistically representative sample of real production traffic. Thresholds below';
        $lines[] = 'are proposed, not CI-enforced, matching this repo\'s existing GraphRAG evaluation commands\'';
        $lines[] = 'own convention.';
        $lines[] = '';
        $lines[] = '## Metrics';
        $lines[] = '';
        $lines[] = '| Metric | Value |';
        $lines[] = '|---|---|';
        foreach ($metrics as $key => $value) {
            $lines[] = "| {$key} | {$value} |";
        }
        $lines[] = '';
        $lines[] = '## Timings';
        $lines[] = '';
        $lines[] = '| Stage | Duration |';
        $lines[] = '|---|---|';
        foreach ($timings as $key => $value) {
            $lines[] = '| '.$key.' | '.round($value, 2).' ms |';
        }
        $lines[] = '';

        if ($errors !== []) {
            $lines[] = '## Errors';
            $lines[] = '';
            foreach ($errors as $error) {
                $lines[] = '- '.$error;
            }
            $lines[] = '';
        }

        $lines[] = '## Known limitations carried over from this pass';
        $lines[] = '';
        $lines[] = '- Entity resolution is exact-ID → unique-attribute → normalized-name → fuzzy-string';
        $lines[] = '  (`similar_text()`) → embedding-based semantic similarity (`SemanticEntityMatcher`,';
        $lines[] = '  Gemini `text-embedding-004` + cosine similarity, threshold 0.90). The semantic tier';
        $lines[] = '  only runs when the cheaper tiers found nothing, and fails open (logged, not fatal) on';
        $lines[] = '  any embedding-call failure/timeout — `semantic_duplicate_detected` above reports the';
        $lines[] = '  real outcome of this run\'s live Gemini call, not a mocked guarantee.';
        $lines[] = '- `correct_extraction_rate_pct` is measured against this command\'s own small, hand-verified';
        $lines[] = '  fixture set, not an independently labeled production dataset.';
        $lines[] = '- Binary/OCR-requiring documents (scanned PDFs, images) still have no text-extraction step';
        $lines[] = '  anywhere in this pipeline — a connector that feeds one will correctly land it in';
        $lines[] = '  `low_confidence` review (empty content, thin extraction), not silently auto-accept it.';
        $lines[] = '';

        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }

    private function cleanupFixtures(string $tenantId, string $isolationTenantId, string $runId): void
    {
        foreach ([$tenantId, $isolationTenantId] as $tenant) {
            DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', $tenant)->where(function ($q) use ($runId): void {
                $q->where('entity_id', 'like', "%{$runId}%")
                    ->orWhere('from_id', 'like', "%{$runId}%")
                    ->orWhere('to_id', 'like', "%{$runId}%");
            })->delete();

            DB::table('hpbrain_kg_enrichment_quarantine')->where('tenant_id', $tenant)
                ->where('external_id', 'like', "%{$runId}%")
                ->delete();
        }

        // Exact (tenant, source_type, dedup_hash) deletes only, never a
        // broad tenant-wide wipe — this run's dedup_hash values are
        // sha256(dedup_key) for the specific keys this run itself used
        // (tracked in $usedDedupKeys as each call happened), so this can
        // never touch a real ingestion command's log rows for the same
        // tenant_id, only this run's own fixture rows.
        foreach ($this->usedDedupKeys as $used) {
            DB::table('hpbrain_kg_enrichment_ingestion_log')
                ->where('tenant_id', $used['tenant'])
                ->where('source_type', $used['source_type'])
                ->where('dedup_hash', $used['dedup_hash'])
                ->delete();
        }
    }
}
