<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Jwt;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Phase 1 KG/CG — GET context-graph/{tenantId}/{subjectType}/{subjectId}.
 *
 * Proves the four layers are built from real rows (a Signal naming this
 * person, a Decision they decided, the Outcome that followed it), and that
 * a subject outside this tenant is never answered from — the same
 * tenant-isolation invariant every other graph endpoint already enforces.
 */
final class ContextGraphShowTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-context-graph';
    private const OTHER_TENANT = 'tenant-context-graph-other';
    private const PERSON = 'person-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
        $this->seedPersonHistory();
    }

    private function auth(string $tenant = self::TENANT): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-1', 'tenantId' => $tenant, 'role' => 'admin',
        ])];
    }

    private function seedPersonHistory(): void
    {
        DB::table('hpbrain_signals')->insert([
            'id' => 'sig-ctx-1', 'tenant_id' => self::TENANT, 'source' => 'test',
            'classification' => 'attendance', 'related_entity_type' => 'Person',
            'related_entity_id' => self::PERSON, 'created_by' => 'system',
            'created_date' => '2026-08-01 00:00:00',
        ]);

        DB::table('hpbrain_recommendations')->insert([
            'id' => 'rec-ctx-1', 'tenant_id' => self::TENANT, 'title' => 'Follow up',
            'dependencies' => json_encode([]), 'created_by' => 'system',
            'created_date' => '2026-08-01 00:00:00',
        ]);

        DB::table('hpbrain_decisions')->insert([
            'id' => 'dec-ctx-1', 'tenant_id' => self::TENANT, 'recommendation_id' => 'rec-ctx-1',
            'decided_by' => self::PERSON, 'rationale' => 'Approved outreach', 'status' => 'approved',
            'created_date' => '2026-08-02 00:00:00',
        ]);

        DB::table('hpbrain_outcomes')->insert([
            'id' => 'out-ctx-1', 'tenant_id' => self::TENANT, 'decision_id' => 'dec-ctx-1',
            'result' => 'success', 'metrics' => json_encode([]), 'kpis' => json_encode([]),
            'evidence_ids' => json_encode([]), 'confidence' => 0.8, 'created_by' => 'system',
            'created_date' => '2026-08-05 00:00:00',
        ]);

        // A different tenant's identical-shaped history, which must never
        // leak into this tenant's context graph.
        DB::table('hpbrain_signals')->insert([
            'id' => 'sig-ctx-other', 'tenant_id' => self::OTHER_TENANT, 'source' => 'test',
            'classification' => 'attendance', 'related_entity_type' => 'Person',
            'related_entity_id' => self::PERSON, 'created_by' => 'system',
            'created_date' => '2026-08-01 00:00:00',
        ]);
    }

    public function test_an_unsupported_subject_type_is_rejected(): void
    {
        $this->withHeaders($this->auth())
            ->getJson('/api/v1/context-graph/'.self::TENANT.'/Role/'.self::PERSON)
            ->assertStatus(422)
            ->assertJson(['error' => 'unsupported_subject_type']);
    }

    /**
     * Phase 5 Context Graph — Department is a real, supported subject
     * (related_entity_type genuinely takes this value in this installation's
     * data), not just Person/Organization.
     */
    public function test_a_departments_activity_is_real_signals_filed_against_it(): void
    {
        DB::table('hpbrain_signals')->insert([
            'id' => 'sig-ctx-dept-1', 'tenant_id' => self::TENANT, 'source' => 'test',
            'classification' => 'budget', 'related_entity_type' => 'Department',
            'related_entity_id' => 'dept-ctx-1', 'created_by' => 'system',
            'created_date' => '2026-08-03 00:00:00',
        ]);

        $body = $this->withHeaders($this->auth())
            ->getJson('/api/v1/context-graph/'.self::TENANT.'/Department/dept-ctx-1')
            ->assertOk()
            ->json();

        self::assertSame('Department', $body['subjectType']);

        $activityIds = array_column($body['layers']['activity'], 'id');
        self::assertContains('sig-ctx-dept-1', $activityIds);

        // This person's own signal must never leak into a different department's view.
        self::assertNotContains('sig-ctx-1', $activityIds);
    }

    public function test_a_persons_recent_activity_and_history_are_real_rows(): void
    {
        $body = $this->withHeaders($this->auth())
            ->getJson('/api/v1/context-graph/'.self::TENANT.'/Person/'.self::PERSON)
            ->assertOk()
            ->json();

        self::assertSame('Person', $body['subjectType']);
        self::assertSame(self::PERSON, $body['subjectId']);

        $activityIds = array_column($body['layers']['activity'], 'id');
        self::assertContains('sig-ctx-1', $activityIds);
        self::assertContains('dec-ctx-1', $activityIds);

        $historyIds = array_column($body['layers']['history'], 'id');
        self::assertContains('out-ctx-1', $historyIds);

        self::assertArrayHasKey('nodes', $body['layers']['relationships']);
        self::assertArrayHasKey('edges', $body['layers']['relationships']);
    }

    /**
     * Phase 5 Context Graph — an ESO execution is a different real thing
     * from an outcome (hpbrain_eso_executions.decision_id is its own FK,
     * same shape as hpbrain_outcomes.decision_id) and must appear in history
     * alongside it, not be dropped in favour of one or the other.
     */
    public function test_an_eso_execution_on_the_same_decision_appears_in_history_too(): void
    {
        DB::table('hpbrain_eso_executions')->insert([
            'id' => 'exec-ctx-1', 'tenant_id' => self::TENANT, 'eso_id' => 'eso-1',
            'decision_id' => 'dec-ctx-1', 'status' => 'completed', 'executed_by' => 'system',
            'executor_type' => 'automated', 'input' => json_encode([]),
            'created_date' => '2026-08-06 00:00:00',
        ]);

        $body = $this->withHeaders($this->auth())
            ->getJson('/api/v1/context-graph/'.self::TENANT.'/Person/'.self::PERSON)
            ->assertOk()
            ->json();

        $history = $body['layers']['history'];
        $byId = array_column($history, null, 'id');

        self::assertArrayHasKey('out-ctx-1', $byId);
        self::assertSame('Outcome', $byId['out-ctx-1']['type']);
        self::assertArrayHasKey('exec-ctx-1', $byId);
        self::assertSame('Execution', $byId['exec-ctx-1']['type']);
        self::assertStringContainsString('completed', $byId['exec-ctx-1']['summary']);
    }

    public function test_another_tenants_token_never_sees_this_tenants_history(): void
    {
        $body = $this->withHeaders($this->auth(self::OTHER_TENANT))
            ->getJson('/api/v1/context-graph/'.self::OTHER_TENANT.'/Person/'.self::PERSON)
            ->assertOk()
            ->json();

        $activityIds = array_column($body['layers']['activity'], 'id');
        self::assertContains('sig-ctx-other', $activityIds);
        self::assertNotContains('sig-ctx-1', $activityIds);
        self::assertNotContains('dec-ctx-1', $activityIds);
        self::assertSame([], $body['layers']['history'], 'the other tenant recorded no decisions, so it must have no outcomes either');
    }
}
