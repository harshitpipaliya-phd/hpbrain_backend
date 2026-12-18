<?php

declare(strict_types=1);

namespace App\Domain\GraphRag\Evaluation;

use Illuminate\Support\Facades\DB;

/**
 * Evaluation & Integration layer, built on top of the already-tested Shared
 * Evidence Contract (`App\Domain\GraphRag\EvidenceOrchestrator` and friends —
 * see `tests/Feature/EvidenceOrchestratorTest.php`). This dataset does not
 * add, change or re-verify any retrieval/evidence/graph behavior; it only
 * names, versions and fixtures the questions `GraphRagEvaluationService`
 * replays against that existing pipeline.
 *
 * VERSIONED ON PURPOSE. `DATASET_VERSION` is bumped whenever a case is added,
 * removed, or its expected outcome changes — `EVALUATION_BASELINE.md` and
 * `EVALUATION_INTEGRATION_REPORT.md` both record which version produced the
 * numbers they quote, so a baseline is never silently compared against a
 * dataset that has since drifted underneath it.
 *
 * QUERIES ARE SHORT, LITERAL MARKER PHRASES, NOT FULL NATURAL-LANGUAGE
 * QUESTIONS — a deliberate, honestly-stated adaptation of
 * `App\Services\EvaluationService::defaultRagCases()`'s HR/ops question
 * style to a harness that must run deterministically with zero network
 * calls. `RetrievalService::searchDocuments()` only reaches its semantic/
 * embedding path when a real embedding provider is configured and reachable
 * (`GeminiProvider::fromConfig()->embed()` — a live network call); under
 * this repo's own CI default (`AI_PROVIDER=""`, see `phpunit.xml` and
 * `.github/workflows/backend.yml`) that call always fails and
 * `RetrievalService` falls back to its keyword `LIKE` path, which matches
 * the ENTIRE query string as one substring against `title`/`content`/`tags`
 * (see `RetrievalService::searchDocumentsKeyword()`). A full natural-language
 * question ("How many paid leave days...") essentially never appears
 * verbatim in a policy document, so it would not keyword-match and every
 * "normal" case would spuriously score as `missing_data`. Each case's
 * `query` is therefore a short marker phrase embedded verbatim in its own
 * fixture content — the same convention `EvidenceOrchestratorTest` and
 * `EbOrganizationalQueryEndToEndTest` already use (`'eb-org-query-marker'`,
 * `'access-gate-eso-marker'`, …) — while the surrounding fixture content
 * still reads as a real HR/ops policy, so `expectedFact` remains a genuine,
 * human-readable fact rather than a synthetic token.
 */
final class GraphRagEvaluationDataset
{
    public const DATASET_VERSION = '1.0.0';

    /**
     * @return array<int, array{
     *     id: string,
     *     caseType: 'normal'|'missing_data'|'ambiguous_scope'|'unauthorized',
     *     workflowCategory: string,
     *     query: string,
     *     subjectType?: string,
     *     subjectId?: string,
     *     callerRole?: string,
     *     expectedAnswerStatus: string,
     *     expectedEvidenceIds?: array<int, string>,
     *     expectedFact?: string,
     * }>
     */
    public static function cases(): array
    {
        return [
            // --- caseType: normal (8 cases, spirit of EvaluationService::defaultRagCases()) ---
            [
                'id' => 'leave-accrual-cap',
                'caseType' => 'normal',
                'workflowCategory' => 'hr_policy',
                'query' => 'graphrag-eval-leave-accrual-cap',
                'callerRole' => 'manager',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:'.self::assetId('leave-accrual-cap')],
                'expectedFact' => '18 days',
            ],
            [
                'id' => 'travel-expense-deadline',
                'caseType' => 'normal',
                'workflowCategory' => 'finance_policy',
                'query' => 'graphrag-eval-travel-expense-deadline',
                'callerRole' => 'manager',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:'.self::assetId('travel-expense-deadline')],
                'expectedFact' => '30 days',
            ],
            [
                'id' => 'probation-period-length',
                'caseType' => 'normal',
                'workflowCategory' => 'hr_policy',
                'query' => 'graphrag-eval-probation-period-length',
                'callerRole' => 'manager',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:'.self::assetId('probation-period-length')],
                'expectedFact' => '90 days',
            ],
            [
                'id' => 'resignation-notice-period',
                'caseType' => 'normal',
                'workflowCategory' => 'hr_policy',
                'query' => 'graphrag-eval-resignation-notice-period',
                'callerRole' => 'manager',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:'.self::assetId('resignation-notice-period')],
                'expectedFact' => '60 days',
            ],
            [
                'id' => 'remote-work-days-cap',
                'caseType' => 'normal',
                'workflowCategory' => 'ops_policy',
                'query' => 'graphrag-eval-remote-work-days-cap',
                'callerRole' => 'manager',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:'.self::assetId('remote-work-days-cap')],
                'expectedFact' => '2 days',
            ],
            [
                'id' => 'referral-bonus-amount',
                'caseType' => 'normal',
                'workflowCategory' => 'hr_policy',
                'query' => 'graphrag-eval-referral-bonus-amount',
                'callerRole' => 'manager',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:'.self::assetId('referral-bonus-amount')],
                'expectedFact' => '25000',
            ],
            [
                'id' => 'laptop-refresh-cycle',
                'caseType' => 'normal',
                'workflowCategory' => 'it_policy',
                'query' => 'graphrag-eval-laptop-refresh-cycle',
                'callerRole' => 'manager',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:'.self::assetId('laptop-refresh-cycle')],
                'expectedFact' => '4 years',
            ],
            [
                'id' => 'overtime-weekly-cap',
                'caseType' => 'normal',
                'workflowCategory' => 'ops_policy',
                'query' => 'graphrag-eval-overtime-weekly-cap',
                'callerRole' => 'manager',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:'.self::assetId('overtime-weekly-cap')],
                'expectedFact' => '12 hours',
            ],

            // --- caseType: ambiguous_scope — a named subjectType with no
            // subjectId, the exact rejection path ContextAssembler::assemble()
            // and KnowledgeAskSharedContextTest already prove live. ---
            [
                'id' => 'ambiguous-scope-named-subject-type-only',
                'caseType' => 'ambiguous_scope',
                'workflowCategory' => 'shared_context',
                'query' => 'graphrag-eval-ambiguous-scope-query',
                'subjectType' => 'Organization',
                // subjectId deliberately omitted.
                'callerRole' => 'manager',
                'expectedAnswerStatus' => 'ambiguous_scope',
            ],

            // --- caseType: missing_data — a query with no matching evidence
            // anywhere for this tenant; no fixture is seeded for this id. ---
            [
                'id' => 'missing-data-no-matching-evidence',
                'caseType' => 'missing_data',
                'workflowCategory' => 'knowledge_retrieval',
                'query' => 'graphrag-eval-term-that-matches-absolutely-nothing-zzz',
                'callerRole' => 'manager',
                'expectedAnswerStatus' => 'ok_no_evidence',
                'expectedEvidenceIds' => [],
            ],

            // --- caseType: unauthorized. EB's own ContextAssembler never
            // actually produces Rejected::UNAUTHORIZED today (cross-tenant
            // entity lookups answer not_found by design — see that class's
            // docblock); KnowledgeAskSharedContextTest already establishes
            // the precedent of proving the controller's own handling of this
            // branch against a bound fake ContextAssemblyContract, since
            // nothing in this product can currently trigger it live.
            // GraphRagEvaluationService::evaluate() follows the same,
            // already-established precedent for this one case only — see
            // its own docblock.
            [
                'id' => 'unauthorized-subject-rejection',
                'caseType' => 'unauthorized',
                'workflowCategory' => 'shared_context',
                'query' => 'graphrag-eval-unauthorized-query',
                'subjectType' => 'Person',
                'subjectId' => 'graphrag-eval-unauthorized-person-id',
                'callerRole' => 'manager',
                'expectedAnswerStatus' => 'unauthorized_entity',
            ],
        ];
    }

    /**
     * The deterministic `hpbrain_knowledge_assets.id` a `normal` case's
     * fixture document is seeded under — `'doc:'.assetId($caseId)` is then
     * the exact `RagEvidenceItem::evidenceId` `EvidenceOrchestrator::
     * mapDocument()` produces for it (see that method's own `$isDocument`
     * branch), which is what makes `expectedEvidenceIds` above checkable
     * without a live run having to discover a fresh UUID first.
     */
    public static function assetId(string $caseId): string
    {
        return 'ga'.md5('graphrag-eval-asset:'.$caseId);
    }

    /**
     * Seeds exactly the `hpbrain_knowledge_assets` rows this dataset's
     * `normal` cases need, mirroring the raw-insert style
     * `EvidenceOrchestratorTest`/`EvaluationService::ensureFixtureAsset()`
     * already use. Idempotent (`updateOrInsert`) so re-running
     * `graphrag:evaluate` for the same tenant never duplicates rows.
     *
     * No row is seeded for `missing_data`/`ambiguous_scope`/`unauthorized`
     * cases — their whole point is that no evidence exists (or retrieval is
     * never reached at all), and seeding one would quietly defeat the case.
     */
    public static function seedFixtures(string $tenantId): void
    {
        $now = now();

        foreach (self::cases() as $case) {
            if ($case['caseType'] !== 'normal') {
                continue;
            }

            $assetId = self::assetId($case['id']);

            DB::table('hpbrain_knowledge_assets')->updateOrInsert(
                ['id' => $assetId],
                [
                    'tenant_id' => $tenantId,
                    'title' => self::titleFor($case['id']),
                    'category' => 'policy',
                    'content' => self::contentFor($case['id'], $case['query'], (string) ($case['expectedFact'] ?? '')),
                    'tags' => json_encode([$case['workflowCategory']]),
                    'confidence' => 0.7,
                    'related_person_ids' => json_encode([]),
                    'related_capability_ids' => json_encode([]),
                    'reuse_count' => 0,
                    'status' => 'active',
                    'created_by' => 'graphrag_eval_harness',
                    'created_date' => $now,
                    'updated_date' => $now,
                ],
            );
        }
    }

    private static function titleFor(string $caseId): string
    {
        return 'GraphRAG Evaluation Fixture — '.str_replace('-', ' ', ucwords($caseId, '-'));
    }

    private static function contentFor(string $caseId, string $marker, string $expectedFact): string
    {
        return sprintf(
            'Policy fixture for GraphRAG evaluation case "%s". Under the %s rule, the '
            .'applicable figure is %s. This content exists solely for the versioned '
            .'GraphRagEvaluationDataset (v%s) and is not real organizational policy.',
            $caseId,
            $marker,
            $expectedFact !== '' ? $expectedFact : 'not applicable',
            self::DATASET_VERSION,
        );
    }
}
