<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\GraphRag\EvidenceOrchestrator;
use App\Domain\GraphRag\RagEvidenceItem;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;
use Tests\Support\BuildsAiIntelligenceSchema;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Shared Evidence Contract, Phase A (Enterprise Brain) — EvidenceOrchestrator
 * maps GraphRagContextBuilder's existing retrieval into RagEvidenceItem,
 * honestly tagging authorization and identity (corrections #2/#3), and
 * EvidenceOrchestrator::detectConflicts() implements the conservative
 * conflict rule (correction #4) directly on synthetic fixtures — not
 * against live/production data, per correction #8.
 *
 * REGRESSION, added after an independent verification found a real
 * misclassification bug: GraphVocabulary::LABEL_FAMILY genuinely puts
 * 'Learning' and 'KnowledgeAsset' in FAMILY_INTELLIGENCE, so a
 * hpbrain_learnings/hpbrain_knowledge_assets row that matches a search term
 * is legitimately found BOTH by RetrievalService (type='memory'/'document')
 * AND by graph traversal (type='Learning'/'KnowledgeAsset') — same row id,
 * two different $originalType labels. EvidenceOrchestrator::mapDocument()
 * previously trusted $retrievalIndex by id alone, which either silently
 * dropped the graph-sourced item (document branch) or kept it mislabeled as
 * organizational_memory with a false retrievalMethod (memory branch). The
 * fix gates that index lookup on $originalType actually being one of
 * RetrievalService's own type labels; the tests below (isolated fixtures,
 * same in-memory schema as every other test here — never live data) prove
 * both items now survive, correctly classified.
 */
final class EvidenceOrchestratorTest extends TestCase
{
    use BuildsBrainSchema;
    use BuildsAiIntelligenceSchema;

    private const TENANT_A = 'tenant-evidence-a';

    private const TENANT_B = 'tenant-evidence-b';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
        $this->buildAiIntelligenceSchema();

        DB::table('hpbrain_signals')->insert([
            ['id' => 'sig-ev-a', 'tenant_id' => self::TENANT_A, 'source' => 'test',
                'classification' => 'orchestrator-unique-marker', 'created_by' => 'system',
                'created_date' => '2026-08-01 00:00:00'],
            ['id' => 'sig-ev-b', 'tenant_id' => self::TENANT_B, 'source' => 'test',
                'classification' => 'orchestrator-unique-marker', 'created_by' => 'system',
                'created_date' => '2026-08-01 00:00:00'],
        ]);
    }

    private function orchestrator(): EvidenceOrchestrator
    {
        return $this->app->make(EvidenceOrchestrator::class);
    }

    #[Group('critical-security')]
    public function test_tenant_b_evidence_never_appears_in_tenant_a_result(): void
    {
        $result = $this->orchestrator()->build(self::TENANT_A, 'orchestrator-unique-marker');

        self::assertNotEmpty($result->items, 'tenant A\'s own signal must be found');

        foreach ($result->items as $item) {
            self::assertSame(self::TENANT_A, $item->tenantId);
            self::assertNotSame('sig-ev-b', $item->sourceId);
        }
    }

    public function test_every_item_carries_an_honest_authorization_trail(): void
    {
        $result = $this->orchestrator()->build(self::TENANT_A, 'orchestrator-unique-marker');

        self::assertNotEmpty($result->items);

        foreach ($result->items as $item) {
            // Enterprise Brain can only honestly assert tenant scope today -
            // hpbrain_knowledge_assets has no row-level ACL column, and this
            // must never be overstated as a richer check.
            self::assertContains('tenant_scope', $item->authorizationChecksPerformed);
            self::assertNotSame('', $item->permissionValidationStatus);
        }
    }

    public function test_a_retrieval_trace_id_is_returned_and_an_audit_row_is_written(): void
    {
        $result = $this->orchestrator()->build(self::TENANT_A, 'orchestrator-unique-marker');

        self::assertNotSame('', $result->retrievalTraceId);

        $row = DB::table('hpbrain_ai_audit_logs')
            ->where('tenant_id', self::TENANT_A)
            ->where('event_type', 'evidence.retrieved')
            ->where('related_id', $result->retrievalTraceId)
            ->first();

        self::assertNotNull($row, 'EvidenceOrchestrator::build() must record one evidence.retrieved audit row per request');
    }

    public function test_a_query_matching_nothing_returns_an_empty_result_not_an_error(): void
    {
        $result = $this->orchestrator()->build(self::TENANT_A, 'no-such-term-anywhere-zzz');

        self::assertSame([], $result->items);
        self::assertSame([], $result->conflicts);
    }

    // --- Graph/document/memory overlap regression (the bug this fix addresses) ---

    public function test_a_knowledge_asset_matched_by_both_document_search_and_graph_traversal_is_classified_as_both(): void
    {
        $marker = 'overlap-document-graph-marker';
        $assetId = Uuid::uuid4()->toString();

        DB::table('hpbrain_knowledge_assets')->insert([
            'id' => $assetId, 'tenant_id' => self::TENANT_A,
            'title' => $marker, 'category' => 'policy',
            'content' => 'Document body mentioning '.$marker.'.',
            'created_by' => 'system', 'created_date' => '2026-08-01 00:00:00',
        ]);

        $result = $this->orchestrator()->build(self::TENANT_A, $marker);

        $byType = $this->groupByType($result->items);

        self::assertArrayHasKey('document_chunk', $byType, 'the row must still be found via direct document search');
        self::assertArrayHasKey('graph_fact', $byType, 'the SAME row, also a KnowledgeAsset graph node, must not be silently dropped');

        self::assertCount(1, $byType['document_chunk']);
        self::assertCount(1, $byType['graph_fact']);

        $documentItem = $byType['document_chunk'][0];
        $graphItem = $byType['graph_fact'][0];

        // Correct provenance and retrievalMethod — neither item borrows the other's.
        self::assertSame($assetId, $documentItem->documentId);
        self::assertSame('hpbrain_knowledge_assets', $documentItem->sourceType);
        self::assertSame('keyword_only', $documentItem->retrievalMethod, 'unembedded in this test fixture, so the honest fallback label applies');

        self::assertSame($assetId, $graphItem->sourceId);
        self::assertSame('GraphQueryPort::reasoningTrail', $graphItem->sourceType);
        self::assertSame('graph_traversal', $graphItem->retrievalMethod);
        self::assertContains($assetId, $graphItem->graphNodeIds);

        // Correct evidence IDs and deduplication: same underlying sourceId, but
        // distinct evidenceIds because they are genuinely distinct evidence —
        // different retrieval method, different content — never collapsed into one.
        self::assertNotSame($documentItem->evidenceId, $graphItem->evidenceId);
        self::assertNotSame($documentItem->evidenceContent, $graphItem->evidenceContent);
    }

    public function test_a_learning_matched_by_both_memory_search_and_graph_traversal_is_classified_as_both(): void
    {
        $marker = 'overlap-memory-graph-marker';
        $learningId = Uuid::uuid4()->toString();

        DB::table('hpbrain_learnings')->insert([
            'id' => $learningId, 'tenant_id' => self::TENANT_A,
            'pattern' => $marker, 'description' => 'Learning pattern for '.$marker,
            'created_by' => 'system', 'created_date' => '2026-08-01 00:00:00',
        ]);

        $result = $this->orchestrator()->build(self::TENANT_A, $marker);

        $byType = $this->groupByType($result->items);

        self::assertArrayHasKey('organizational_memory', $byType, 'the row must still be found via direct memory search');
        self::assertArrayHasKey('graph_fact', $byType, 'the SAME row, also a Learning graph node, must not be mislabeled as organizational_memory instead');

        self::assertCount(1, $byType['organizational_memory']);
        self::assertCount(1, $byType['graph_fact']);

        $memoryItem = $byType['organizational_memory'][0];
        $graphItem = $byType['graph_fact'][0];

        self::assertSame($learningId, $memoryItem->sourceId);
        self::assertSame('hpbrain_learnings', $memoryItem->sourceType);
        self::assertSame('keyword_only', $memoryItem->retrievalMethod);
        self::assertNull($memoryItem->documentId, 'a memory row is never reported as a document');

        self::assertSame($learningId, $graphItem->sourceId);
        self::assertSame('GraphQueryPort::reasoningTrail', $graphItem->sourceType);
        self::assertSame('graph_traversal', $graphItem->retrievalMethod, 'must not be falsely reported as keyword_only');

        self::assertNotSame($memoryItem->evidenceId, $graphItem->evidenceId);
        self::assertNotSame($memoryItem->evidenceContent, $graphItem->evidenceContent);
    }

    public function test_graph_document_and_memory_evidence_together_are_all_retrieved_with_no_item_lost_or_misclassified(): void
    {
        $marker = 'overlap-triple-marker';
        $assetId = Uuid::uuid4()->toString();
        $learningId = Uuid::uuid4()->toString();

        DB::table('hpbrain_signals')->insert([
            'id' => 'sig-overlap-triple', 'tenant_id' => self::TENANT_A, 'source' => 'test',
            'classification' => $marker, 'created_by' => 'system',
            'created_date' => '2026-08-01 00:00:00',
        ]);
        DB::table('hpbrain_knowledge_assets')->insert([
            'id' => $assetId, 'tenant_id' => self::TENANT_A,
            'title' => $marker, 'category' => 'policy',
            'content' => 'Document body mentioning '.$marker.'.',
            'created_by' => 'system', 'created_date' => '2026-08-01 00:00:00',
        ]);
        DB::table('hpbrain_learnings')->insert([
            'id' => $learningId, 'tenant_id' => self::TENANT_A,
            'pattern' => $marker, 'description' => 'Learning pattern for '.$marker,
            'created_by' => 'system', 'created_date' => '2026-08-01 00:00:00',
        ]);

        $result = $this->orchestrator()->build(self::TENANT_A, $marker);
        $byType = $this->groupByType($result->items);

        // Five distinct pieces of evidence are genuinely present for this
        // query (document, memory, and three graph-traversal matches — the
        // signal, the KnowledgeAsset node, and the Learning node) — none
        // silently disappear, and none are misclassified into the wrong type.
        self::assertCount(1, $byType['document_chunk'] ?? []);
        self::assertCount(1, $byType['organizational_memory'] ?? []);
        self::assertCount(3, $byType['graph_fact'] ?? [], 'the signal, the KnowledgeAsset node, and the Learning node must all survive as graph_fact');

        $graphSourceIds = array_map(static fn (RagEvidenceItem $i): ?string => $i->sourceId, $byType['graph_fact']);
        self::assertEqualsCanonicalizing(['sig-overlap-triple', $assetId, $learningId], $graphSourceIds);

        foreach ($byType['graph_fact'] as $item) {
            self::assertSame('graph_traversal', $item->retrievalMethod);
        }

        // Every evidenceId across all 5 items is unique — no two distinct
        // pieces of evidence were collapsed into one by the dedup step.
        $evidenceIds = array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $result->items);
        self::assertSame($evidenceIds, array_unique($evidenceIds));
        self::assertCount(5, $result->items);
    }

    /** @return array<string, array<int, RagEvidenceItem>> */
    private function groupByType(array $items): array
    {
        $byType = [];

        foreach ($items as $item) {
            $byType[$item->evidenceType][] = $item;
        }

        return $byType;
    }

    // --- EvidenceOrchestrator::detectConflicts() (correction #4), on synthetic fixtures only ---

    private function item(string $evidenceId, array $provenance, ?string $version = null, ?string $timestamp = null): RagEvidenceItem
    {
        return new RagEvidenceItem(
            evidenceId: $evidenceId,
            evidenceType: 'graph_fact',
            productId: 'enterprise_brain',
            tenantId: 'tenant-synthetic',
            sourceType: 'test-fixture',
            sourceVersion: $version,
            sourceTimestamp: $timestamp,
            evidenceContent: 'synthetic content for '.$evidenceId,
            provenanceMetadata: $provenance,
        );
    }

    public function test_same_subject_same_dimension_different_value_is_a_conflict(): void
    {
        $a = $this->item('ev-a', ['subjectKey' => 'Person:123', 'dimension' => 'mastery_level', 'value' => 'advanced']);
        $b = $this->item('ev-b', ['subjectKey' => 'Person:123', 'dimension' => 'mastery_level', 'value' => 'beginner']);

        $conflicts = EvidenceOrchestrator::detectConflicts([$a, $b]);

        self::assertCount(1, $conflicts);
        self::assertSame('Person:123', $conflicts[0]->subjectKey);
        self::assertSame('mastery_level', $conflicts[0]->conflictDimension);
        self::assertEqualsCanonicalizing(['ev-a', 'ev-b'], $conflicts[0]->conflictingEvidenceIds);
        self::assertSame(['ev-a' => 'advanced', 'ev-b' => 'beginner'], $conflicts[0]->values);
    }

    public function test_same_subject_different_timestamp_is_history_not_a_conflict(): void
    {
        $a = $this->item('ev-a', ['subjectKey' => 'Person:123', 'dimension' => 'mastery_level', 'value' => 'advanced'], timestamp: '2026-01-01');
        $b = $this->item('ev-b', ['subjectKey' => 'Person:123', 'dimension' => 'mastery_level', 'value' => 'beginner'], timestamp: '2025-01-01');

        self::assertSame([], EvidenceOrchestrator::detectConflicts([$a, $b]));
    }

    public function test_same_subject_different_version_is_history_not_a_conflict(): void
    {
        $a = $this->item('ev-a', ['subjectKey' => 'Document:9', 'dimension' => 'policy_text', 'value' => 'v2 text'], version: '2');
        $b = $this->item('ev-b', ['subjectKey' => 'Document:9', 'dimension' => 'policy_text', 'value' => 'v1 text'], version: '1');

        self::assertSame([], EvidenceOrchestrator::detectConflicts([$a, $b]));
    }

    public function test_different_subjects_are_never_compared_even_with_identical_dimension_and_value(): void
    {
        $a = $this->item('ev-a', ['subjectKey' => 'Person:123', 'dimension' => 'mastery_level', 'value' => 'advanced']);
        $b = $this->item('ev-b', ['subjectKey' => 'Person:456', 'dimension' => 'mastery_level', 'value' => 'advanced']);

        self::assertSame([], EvidenceOrchestrator::detectConflicts([$a, $b]));
    }

    public function test_items_with_no_subject_or_dimension_tagged_are_never_flagged(): void
    {
        $a = $this->item('ev-a', []);
        $b = $this->item('ev-b', []);

        self::assertSame([], EvidenceOrchestrator::detectConflicts([$a, $b]), 'absent tagging must never be guessed at');
    }

    // --- Gap A: lightweight role-category evidence gate ---

    public function test_eso_definitions_are_denied_for_viewer_and_allowed_for_staff_and_admin(): void
    {
        $marker = 'access-gate-eso-marker';

        DB::table('hpbrain_eso_definitions')->insert([
            'id' => Uuid::uuid4()->toString(), 'tenant_id' => self::TENANT_A,
            'eso_code' => 'ESO-ACCESS-GATE', 'name' => $marker,
        ]);

        $denied = $this->orchestrator()->build(self::TENANT_A, $marker, ['roleCategory' => 'viewer']);
        self::assertSame([], $denied->items, 'viewer must never see an ESO definition via evidence retrieval');

        $staffResult = $this->orchestrator()->build(self::TENANT_A, $marker, ['roleCategory' => 'staff']);
        self::assertNotEmpty($staffResult->items, 'staff meets the floor and must see it');
        self::assertSame('organizational_memory', $staffResult->items[0]->evidenceType);
        self::assertSame('hpbrain_eso_definitions', $staffResult->items[0]->sourceType);

        $adminResult = $this->orchestrator()->build(self::TENANT_A, $marker, ['roleCategory' => 'admin']);
        self::assertNotEmpty($adminResult->items, 'admin exceeds the floor and must see it');
    }

    public function test_a_missing_role_category_is_treated_as_viewer_fail_closed(): void
    {
        $marker = 'access-gate-fail-closed-marker';

        DB::table('hpbrain_eso_definitions')->insert([
            'id' => Uuid::uuid4()->toString(), 'tenant_id' => self::TENANT_A,
            'eso_code' => 'ESO-FAIL-CLOSED', 'name' => $marker,
        ]);

        $result = $this->orchestrator()->build(self::TENANT_A, $marker);

        self::assertSame([], $result->items, 'an absent roleCategory must rank as viewer, not as trusted/unrestricted');
    }

    public function test_an_access_denial_is_recorded_on_the_evidence_retrieved_audit_row(): void
    {
        $marker = 'access-gate-audit-marker';

        DB::table('hpbrain_eso_definitions')->insert([
            'id' => Uuid::uuid4()->toString(), 'tenant_id' => self::TENANT_A,
            'eso_code' => 'ESO-AUDIT', 'name' => $marker,
        ]);

        $result = $this->orchestrator()->build(self::TENANT_A, $marker, ['roleCategory' => 'viewer']);

        $row = DB::table('hpbrain_ai_audit_logs')
            ->where('tenant_id', self::TENANT_A)
            ->where('event_type', 'evidence.retrieved')
            ->where('related_id', $result->retrievalTraceId)
            ->first();

        self::assertNotNull($row);
        $payload = json_decode((string) $row->payload, true);
        self::assertArrayHasKey('accessDenied', $payload);
        self::assertNotEmpty($payload['accessDenied']);
    }

    public function test_a_source_type_with_no_declared_floor_is_never_denied_regardless_of_role_category(): void
    {
        $marker = 'access-gate-no-floor-marker';
        $assetId = Uuid::uuid4()->toString();

        DB::table('hpbrain_knowledge_assets')->insert([
            'id' => $assetId, 'tenant_id' => self::TENANT_A,
            'title' => $marker, 'category' => 'policy',
            'content' => 'Document body mentioning '.$marker.'.',
            'created_by' => 'system', 'created_date' => '2026-08-01 00:00:00',
        ]);

        $result = $this->orchestrator()->build(self::TENANT_A, $marker, ['roleCategory' => 'viewer']);

        self::assertNotEmpty($result->items, 'hpbrain_knowledge_assets has no configured floor, so viewer must still see it');
    }

    // --- Gap C: graphPath ---

    public function test_a_graph_fact_carries_a_populated_graph_path(): void
    {
        $marker = 'graphpath-signal-evidence-marker';
        $signalId = Uuid::uuid4()->toString();
        $evidenceId = Uuid::uuid4()->toString();

        DB::table('hpbrain_signals')->insert([
            'id' => $signalId, 'tenant_id' => self::TENANT_A, 'source' => 'test',
            'classification' => $marker, 'created_by' => 'system',
            'created_date' => '2026-08-01 00:00:00',
        ]);

        DB::table('hpbrain_evidence')->insert([
            'id' => $evidenceId, 'tenant_id' => self::TENANT_A, 'signal_id' => $signalId,
            'source' => 'erp.test', 'evidence_type' => 'observation',
            'content' => json_encode(['issue' => 'graphpath test']),
            'provenance' => json_encode(['source' => 'erp']),
            'confidence' => 1.0, 'hash' => hash('sha256', $evidenceId), 'status' => 'active',
            'created_by' => 'system', 'created_date' => '2026-08-01 00:00:00',
        ]);

        $result = $this->orchestrator()->build(self::TENANT_A, $marker, ['roleCategory' => 'admin']);

        $signalItem = null;

        foreach ($result->items as $item) {
            if ($item->sourceId === $signalId) {
                $signalItem = $item;
            }
        }

        self::assertNotNull($signalItem, 'the signal itself must be found as a graph_fact');
        self::assertNotNull($signalItem->graphPath, 'graphPath must be populated for a graph_fact item');
        self::assertSame('Signal', $signalItem->graphPath['origin']['label']);
        self::assertSame($signalId, $signalItem->graphPath['origin']['id']);
        self::assertNotEmpty($signalItem->graphPath['steps']);
        self::assertSame($signalId, $signalItem->graphPath['steps'][0]['id'], 'the origin node itself is the first step');
    }

    public function test_non_graph_fact_evidence_types_never_carry_a_graph_path(): void
    {
        $marker = 'graphpath-document-only-marker';

        DB::table('hpbrain_knowledge_assets')->insert([
            'id' => Uuid::uuid4()->toString(), 'tenant_id' => self::TENANT_A,
            'title' => $marker, 'category' => 'policy',
            'content' => 'Document body mentioning '.$marker.' only, no graph node.',
            'created_by' => 'system', 'created_date' => '2026-08-01 00:00:00',
        ]);

        $result = $this->orchestrator()->build(self::TENANT_A, $marker, ['roleCategory' => 'admin']);

        $byType = $this->groupByType($result->items);

        self::assertNotEmpty($byType['document_chunk'] ?? []);
        self::assertNull($byType['document_chunk'][0]->graphPath);
    }

    // --- Gap B: retrieval/token/time budgets (trim and still answer) ---

    public function test_a_tiny_item_budget_trims_the_result_and_flags_truncation(): void
    {
        $marker = 'budget-trim-marker';

        DB::table('hpbrain_signals')->insert([
            'id' => Uuid::uuid4()->toString(), 'tenant_id' => self::TENANT_A, 'source' => 'test',
            'classification' => $marker, 'created_by' => 'system',
            'created_date' => '2026-08-01 00:00:00',
        ]);
        DB::table('hpbrain_knowledge_assets')->insert([
            'id' => Uuid::uuid4()->toString(), 'tenant_id' => self::TENANT_A,
            'title' => $marker, 'category' => 'policy',
            'content' => 'Document body mentioning '.$marker.'.',
            'created_by' => 'system', 'created_date' => '2026-08-01 00:00:00',
        ]);

        config(['graph_rag.budgets.max_evidence_items' => 1]);

        $result = $this->orchestrator()->build(self::TENANT_A, $marker, ['roleCategory' => 'admin']);

        self::assertTrue($result->truncated);
        self::assertContains('max_items_exceeded', $result->truncationReasons);
        self::assertCount(1, $result->items);

        $row = DB::table('hpbrain_ai_audit_logs')
            ->where('tenant_id', self::TENANT_A)
            ->where('event_type', 'evidence.truncated')
            ->where('related_id', $result->retrievalTraceId)
            ->first();

        self::assertNotNull($row, 'a truncation must write its own evidence.truncated audit row');
    }

    public function test_under_the_default_budget_nothing_is_truncated(): void
    {
        $result = $this->orchestrator()->build(self::TENANT_A, 'orchestrator-unique-marker');

        self::assertFalse($result->truncated);
        self::assertSame([], $result->truncationReasons);
    }
}
