<?php

declare(strict_types=1);

namespace Tests\Feature\GraphIntelligence;

use App\Support\Jwt;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Universal Graph Intelligence API (EB slice) — one happy path and one
 * bounds-rejection case per capability, against the default GraphProjection
 * (MySQL-backed) path. GRAPH_DRIVER=mysql is phpunit.xml's own default, so
 * this needs no live Neo4j connectivity.
 *
 * Authenticated with an ADMIN-role human access token throughout
 * (Role::ADMIN grants every permission, Permission::allValues()), so a
 * failure in any test here is about that capability's own validation/bounds
 * or response shape — never about which permission its route happens to
 * require. CrossProductAuthorizationTest covers the service-JWT/permission
 * matrix (including recommend's permission:create gate) separately.
 */
final class GraphIntelligenceEndpointsTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-graph-intel-endpoints';
    private const SIGNAL_ID = '22222222-2222-2222-2222-222222222222';
    private const EVIDENCE_ID = '33333333-3333-3333-3333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();

        DB::table('hpbrain_signals')->insert([
            'id' => self::SIGNAL_ID,
            'tenant_id' => self::TENANT,
            'source' => 'test-fixture',
            'classification' => 'Fee Shortfall',
            'priority' => 'normal',
            'severity' => 'low',
            'status' => 'new',
            'created_by' => 'system',
            'created_date' => now()->format('Y-m-d H:i:s'),
        ]);

        DB::table('hpbrain_evidence')->insert([
            'id' => self::EVIDENCE_ID,
            'tenant_id' => self::TENANT,
            'signal_id' => self::SIGNAL_ID,
            'source' => 'test-fixture',
            'evidence_type' => 'observation',
            'content' => json_encode(['summary' => 'Three missed fee instalments.']),
            'provenance' => json_encode(['source' => 'test', 'ts' => now()->toIso8601String(), 'confidence' => 0.8]),
            'confidence' => 0.8,
            'hash' => str_repeat('b', 64),
            'status' => 'active',
            'observed_date' => now()->subDay()->format('Y-m-d H:i:s'),
            'created_by' => 'system',
            'created_date' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<string, string> */
    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-admin-1', 'tenantId' => self::TENANT, 'role' => 'admin',
        ])];
    }

    // ---- graph.search -------------------------------------------------------

    public function test_search_happy_path(): void
    {
        $response = $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/search', ['term' => 'Fee Shortfall']);

        $response->assertOk()->assertJsonPath('success', true);
        $data = $response->json('data');

        self::assertNotEmpty($data['hits']);
        self::assertArrayHasKey('node', $data['hits'][0]);
        self::assertNull($data['hits'][0]['relevance']);
        self::assertIsString($data['hits'][0]['explanation']);
        self::assertFalse($data['truncated']);
    }

    public function test_search_rejects_a_missing_term(): void
    {
        $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/search', [])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    // ---- graph.traverse -------------------------------------------------------

    public function test_traverse_happy_path(): void
    {
        $response = $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/traverse', [
                'from' => ['label' => 'Signal', 'id' => self::SIGNAL_ID],
            ]);

        $response->assertOk()->assertJsonPath('success', true);
        $data = $response->json('data');

        self::assertSame('expand', $data['mode']);
        self::assertNotEmpty($data['nodes']);

        foreach ($data['nodes'] as $node) {
            self::assertNull($node['confidence']);
            self::assertIsString($node['explanation']);
        }

        self::assertIsString($data['explanation']);
    }

    public function test_traverse_rejects_maxhops_above_the_bound(): void
    {
        $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/traverse', [
                'from' => ['label' => 'Signal', 'id' => self::SIGNAL_ID],
                'to' => ['label' => 'Case', 'id' => 'c1'],
                'maxHops' => 10,
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    // ---- entity.resolve -------------------------------------------------------

    public function test_resolve_entity_happy_path(): void
    {
        $response = $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/entities/resolve', [
                'label' => 'Signal',
                'candidate' => ['name' => 'A brand new candidate', 'source_type' => 'connector'],
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'new_entity');

        $data = $response->json('data');
        self::assertNull($data['matched']);
        self::assertSame([], $data['candidates']);
        self::assertIsString($data['explanation']);
    }

    public function test_resolve_entity_rejects_an_unknown_label(): void
    {
        $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/entities/resolve', [
                'label' => 'NotARealLabel',
                'candidate' => ['name' => 'Whatever'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'unknown_label');
    }

    // ---- evidence.retrieve ------------------------------------------------

    public function test_evidence_happy_path(): void
    {
        $response = $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/evidence', []);

        $response->assertOk()->assertJsonPath('success', true);
        $data = $response->json('data');

        self::assertSame(1, $data['count']);
        self::assertSame(0.8, $data['items'][0]['confidence']);
        self::assertFalse($data['items'][0]['verified']);
        self::assertNotNull($data['items'][0]['observed_at']);
        self::assertIsString($data['items'][0]['explanation']);
    }

    public function test_evidence_rejects_a_limit_above_the_bound(): void
    {
        $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/evidence', ['limit' => 500])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    // ---- recommend --------------------------------------------------------

    public function test_recommend_happy_path_is_undetermined_with_no_ai_provider_configured(): void
    {
        // AI_PROVIDER="" in phpunit.xml, so RecommendVerb::reason() answers
        // UNDETERMINED honestly rather than faking a recommendation — a
        // real, successful (HTTP 200) outcome per VerbResult's own contract,
        // and a genuine exercise of the route+permission (role=admin grants
        // create) with none of the gaps CrossProductAuthorizationTest found.
        $response = $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/recommend', ['signalId' => self::SIGNAL_ID]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.state', 'UNDETERMINED');

        self::assertIsString($response->json('data.explanation'));
    }

    public function test_recommend_rejects_a_malformed_signal_id(): void
    {
        $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/recommend', ['signalId' => 'too-short'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    // ---- graph.reason -------------------------------------------------------

    public function test_reason_happy_path_for_the_organization_subject(): void
    {
        $response = $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/reason', [
                'subject' => ['entity' => 'organization', 'id' => self::TENANT],
            ]);

        $response->assertOk()->assertJsonPath('success', true);
        $data = $response->json('data');

        self::assertArrayHasKey('findings', $data);
        self::assertArrayHasKey('restricted', $data);
        self::assertArrayHasKey('reason', $data);
        self::assertFalse($data['restricted']);
        self::assertIsArray($data['findings']);

        foreach ($data['findings'] as $finding) {
            self::assertSame('organization', $finding['domain']);
            self::assertContains(
                $finding['finding_type'],
                ['observed_fact', 'calculated_metric', 'trend', 'anomaly', 'hypothesis', 'correlation', 'causal_conclusion', 'risk', 'opportunity', 'recommendation', 'forecast', 'measured_outcome'],
            );
            self::assertSame('weighted_component', $finding['confidence']['model']);
            self::assertNull($finding['graph_path']);
            self::assertFalse($finding['governed']);
            self::assertFalse($finding['persisted']);
        }
    }

    public function test_reason_reports_restricted_for_an_unknown_subject_entity(): void
    {
        $response = $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/reason', [
                'subject' => ['entity' => 'widget', 'id' => '1'],
            ]);

        // Caught by route-level validation (subject.entity is in:person,department,organization)
        // before GraphReasoningService is ever reached — a well-formed-but-unsupported
        // entity never gets this far.
        $response->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_reason_reports_restricted_for_a_person_that_does_not_exist(): void
    {
        $response = $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/reason', [
                'subject' => ['entity' => 'person', 'id' => 'no-such-person-id'],
            ]);

        $response->assertOk()->assertJsonPath('success', true);
        $data = $response->json('data');

        self::assertTrue($data['restricted']);
        self::assertSame([], $data['findings']);
        self::assertIsString($data['reason']);
    }

    public function test_reason_requires_a_subject(): void
    {
        $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/reason', [])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }
}
