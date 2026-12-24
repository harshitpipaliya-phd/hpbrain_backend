<?php

declare(strict_types=1);

namespace Tests\Feature\Intelligence\Findings;

use App\Domain\Intelligence\Findings\FindingComposer;
use App\Domain\Intelligence\Findings\FindingVocabulary;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * End-to-end over the suite's pinned in-memory SQLite (BuildsBrainSchema),
 * same convention as GraphQuarantineApiTest/CrossProductAuthorizationTest.
 * Proves composition, classification (always HYPOTHESIS for an
 * explanatory claim, never VALIDATED_FACT however high its confidence),
 * tenant isolation and the SufficiencyCheck gate — reusing that REAL class,
 * not a re-derived copy.
 */
class FindingComposerTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT_A = 'tenant-findings-a';

    private const TENANT_B = 'tenant-findings-b';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
    }

    private function composer(): FindingComposer
    {
        return app(FindingComposer::class);
    }

    private function seedCase(string $tenant): string
    {
        $id = (string) Str::uuid();

        DB::table('hpbrain_cases')->insert([
            'id' => $id,
            'tenant_id' => $tenant,
            'title' => 'Repeated unexplained absences',
            'status' => 'open',
            'created_by' => 'system',
            'created_date' => now(),
        ]);

        return $id;
    }

    private function seedEvidence(string $tenant): string
    {
        $id = (string) Str::uuid();

        DB::table('hpbrain_evidence')->insert([
            'id' => $id,
            'tenant_id' => $tenant,
            'source' => 'test-fixture',
            'evidence_type' => 'observation',
            'content' => 'Three consecutive unexplained absences.',
            'provenance' => json_encode(['source' => 'test']),
            'confidence' => 0.75,
            'hash' => str_repeat('a', 64),
            'status' => 'active',
            'observed_date' => now()->subDay(),
            'created_by' => 'system',
            'created_date' => now(),
        ]);

        return $id;
    }

    private function seedHypothesis(string $tenant, array $overrides = []): string
    {
        $id = (string) Str::uuid();

        DB::table('hpbrain_hypotheses')->insert(array_merge([
            'id' => $id,
            'tenant_id' => $tenant,
            'case_id' => $this->seedCase($tenant),
            'statement' => 'Attendance is declining because of an unresolved transport issue.',
            'root_cause_family' => 'External',
            'confidence' => 0.7,
            'status' => 'proposed',
            'supporting_evidence_ids' => json_encode([]),
            'proposed_by' => 'test-agent',
            'created_date' => now(),
        ], $overrides));

        return $id;
    }

    public function test_a_hypothesis_with_no_evidence_is_undetermined_not_a_finding(): void
    {
        $this->seedHypothesis(self::TENANT_A);

        $result = $this->composer()->compose(['hpbrain_hypotheses'], [], self::TENANT_A);

        $this->assertSame([], $result['findings']);
        $this->assertNotEmpty($result['undetermined']);
        $this->assertContains('what_evidence_supports_it', $result['undetermined'][0]['unanswered']);
    }

    public function test_a_hypothesis_with_evidence_is_hypothesis_never_validated_fact(): void
    {
        $evidenceId = $this->seedEvidence(self::TENANT_A);
        $this->seedHypothesis(self::TENANT_A, [
            'supporting_evidence_ids' => json_encode([$evidenceId]),
            'confidence' => 0.95,
        ]);

        $result = $this->composer()->compose(['hpbrain_hypotheses'], [], self::TENANT_A);

        $this->assertNotEmpty($result['findings']);
        $finding = $result['findings'][0];
        $this->assertSame(FindingVocabulary::HYPOTHESIS, $finding->classification);
        $this->assertSame('External', $finding->rootCauseFamily);
        $this->assertSame(0.95, $finding->confidence);
    }

    public function test_evidence_provenance_is_preserved(): void
    {
        $evidenceId = $this->seedEvidence(self::TENANT_A);
        $this->seedHypothesis(self::TENANT_A, ['supporting_evidence_ids' => json_encode([$evidenceId])]);

        $finding = $this->composer()->compose(['hpbrain_hypotheses'], [], self::TENANT_A)['findings'][0];

        $this->assertNotEmpty($finding->evidence);
        $this->assertSame('hpbrain_evidence', $finding->evidence[0]['ref_type']);
        $this->assertTrue($finding->evidence[0]['verified']);
    }

    public function test_tenant_isolation_a_hypothesis_seeded_under_one_tenant_never_appears_under_another(): void
    {
        $evidenceId = $this->seedEvidence(self::TENANT_A);
        $this->seedHypothesis(self::TENANT_A, ['supporting_evidence_ids' => json_encode([$evidenceId])]);

        $resultA = $this->composer()->compose(['hpbrain_hypotheses'], [], self::TENANT_A);
        $resultB = $this->composer()->compose(['hpbrain_hypotheses'], [], self::TENANT_B);

        $this->assertNotEmpty($resultA['findings']);
        $this->assertSame([], $resultB['findings']);
    }

    public function test_a_missing_tenant_is_refused(): void
    {
        $result = $this->composer()->compose([], [], '');

        $this->assertSame([], $result['findings']);
        $this->assertSame('access_restricted', $result['sources'][0]['state']);
    }

    public function test_an_unknown_source_key_is_safely_omitted(): void
    {
        $result = $this->composer()->compose(['not_a_real_source'], [], self::TENANT_A);

        $this->assertSame([], $result['findings']);
        $this->assertSame('not_applicable', $result['sources'][0]['state']);
    }
}
