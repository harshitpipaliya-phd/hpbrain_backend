<?php

declare(strict_types=1);

namespace Tests\Feature\SharedContext;

use App\Domain\Authorization\Role;
use App\Domain\Graph\GraphQueryPort;
use App\Domain\SharedContext\ContextAssemblyContract;
use App\Domain\SharedContext\Rejected;
use App\Support\Jwt;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * The Shared Context Graph's `ContextAssembler` — Enterprise Brain's
 * implementation of `ContextAssemblyContract`.
 *
 * ENTITY SCENARIOS USE SUBJECT TYPE `Organization`, NOT `Person`. For
 * `Organization`, `GraphProjection::ensureNode()` resolves whenever
 * `entityId === tenantId` — no ERP fixture or entity mapping required — and
 * refuses (null) for any other id, which is exactly the "found for my
 * tenant" / "not found, including a cross-tenant id" split this suite needs
 * to exercise without duplicating `ContextTenantIsolationTest`'s larger ERP
 * fixture. One case deliberately uses `Person` with no entity mapping
 * installed at all, to prove the same not_found path for a genuinely
 * unprovisioned entity type.
 */
final class ContextAssemblerTest extends TestCase
{
    use BuildsBrainSchema;

    private const ALPHA = 'alpha-tenant';

    private const BETA = 'beta-tenant';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
    }

    // ---- Domain-level: app(ContextAssemblyContract::class) directly -------

    public function test_a_scope_with_no_entity_or_task_is_a_valid_sparse_object_not_a_rejection(): void
    {
        $result = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'role' => 'viewer',
        ]);

        self::assertNotInstanceOf(Rejected::class, $result);
        self::assertSame(self::ALPHA, $result->tenantId);
        self::assertSame([], $result->knowledgeRefs);
        self::assertNull($result->decisionId);
        self::assertNull($result->situation);
        self::assertSame(1, $result->contextSchemaVersion);
        self::assertNotSame('', $result->traceId);
    }

    public function test_entity_type_without_entity_id_is_ambiguous_scope(): void
    {
        $result = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'entity_type' => 'Organization',
        ]);

        self::assertInstanceOf(Rejected::class, $result);
        self::assertSame(Rejected::AMBIGUOUS_SCOPE, $result->reason);
    }

    public function test_entity_id_without_entity_type_is_ambiguous_scope(): void
    {
        $result = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'entity_id' => self::ALPHA,
        ]);

        self::assertInstanceOf(Rejected::class, $result);
        self::assertSame(Rejected::AMBIGUOUS_SCOPE, $result->reason);
    }

    public function test_an_entity_type_this_product_has_no_subject_for_is_ambiguous_scope(): void
    {
        $result = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'entity_type' => 'Role',
            'entity_id' => '1',
        ]);

        self::assertInstanceOf(Rejected::class, $result);
        self::assertSame(Rejected::AMBIGUOUS_SCOPE, $result->reason);
    }

    public function test_the_callers_own_organization_resolves_with_a_knowledge_ref(): void
    {
        $result = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'entity_type' => 'Organization',
            'entity_id' => self::ALPHA,
        ]);

        self::assertNotInstanceOf(Rejected::class, $result);
        self::assertSame(
            [
                'entityType' => 'Organization',
                'entityId' => self::ALPHA,
                'tenantId' => self::ALPHA,
                // GRAPH_DRIVER=mysql under test (phpunit.xml) — GraphProjection
                // answers, so this is honestly 'sql_projection', never 'neo4j_live'.
                'source' => 'sql_projection',
                'verified' => false,
            ],
            $result->knowledgeRefs[0],
        );
        self::assertSame('sql_projection', $result->knowledgeGraphSource);
    }

    public function test_a_graph_lookup_failure_is_tagged_graph_unavailable_never_presented_as_not_found(): void
    {
        // A genuine lookup failure (thrown exception) must degrade the
        // knowledge layer only — never reject the whole context, and never
        // be confused with a clean lookup that found nothing. Faults the
        // real ContextGraphService's own GraphQueryPort dependency (an
        // interface, not final) rather than stubbing ContextGraphService
        // itself (final) — ContextGraphService::build() calls detail()
        // first and lets it propagate uncaught, so this reaches
        // ContextAssembler's try/catch exactly as a live outage would.
        $this->app->bind(GraphQueryPort::class, fn () => new class implements GraphQueryPort {
            public function overview(string $tenant, int $depth = 1, array $include = []): array
            {
                return [];
            }

            public function expand(string $tenant, string $label, string $id, array $include = [], int $offset = 0): array
            {
                return [];
            }

            public function detail(string $tenant, string $label, string $id): ?array
            {
                throw new \RuntimeException('graph connection failed');
            }

            public function search(string $tenant, string $term, array $labels = []): array
            {
                return [];
            }

            public function summary(string $tenant): array
            {
                return [];
            }

            public function reasoningTrail(string $tenant, string $label, string $id): array
            {
                return [];
            }

            public function path(string $tenant, string $fromLabel, string $fromId, string $toLabel, string $toId, int $maxHops = 4): array
            {
                return ['found' => false, 'source' => 'mysql'];
            }

            public function source(): string
            {
                return 'mysql';
            }
        });

        $result = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'entity_type' => 'Organization',
            'entity_id' => self::ALPHA,
        ]);

        self::assertNotInstanceOf(Rejected::class, $result, 'a graph outage must degrade, not reject the whole context');
        self::assertSame('Organization', $result->entityType);
        self::assertSame(self::ALPHA, $result->entityId);
        self::assertCount(1, $result->knowledgeRefs);
        self::assertSame('graph_unavailable', $result->knowledgeRefs[0]['source']);
        self::assertFalse($result->knowledgeRefs[0]['verified']);
        self::assertSame('graph_unavailable', $result->knowledgeGraphSource);
    }

    public function test_mixed_provenance_aggregates_to_mixed_never_to_a_single_verified_value(): void
    {
        $result = $this->assembler()->assemble(['tenant_id' => self::ALPHA, 'user_id' => 'user-1']);
        self::assertNotInstanceOf(Rejected::class, $result);

        // Directly exercise the aggregation rule via reflection, since
        // producing genuinely mixed-source refs through a live
        // ContextGraphService call isn't reachable in this fixture (one
        // call shares one backend) — the rule itself must still hold.
        $method = new \ReflectionMethod($this->assembler(), 'aggregateKnowledgeGraphSource');
        $method->setAccessible(true);

        $mixed = $method->invoke($this->assembler(), [
            ['source' => 'neo4j_live'],
            ['source' => 'not_synced'],
        ]);
        self::assertSame('mixed', $mixed);

        $uniform = $method->invoke($this->assembler(), [
            ['source' => 'neo4j_live'],
            ['source' => 'neo4j_live'],
        ]);
        self::assertSame('neo4j_live', $uniform);

        self::assertNull($method->invoke($this->assembler(), []));
    }

    public function test_a_nonexistent_entity_id_is_not_found(): void
    {
        $result = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'entity_type' => 'Organization',
            'entity_id' => 'no-such-organization',
        ]);

        self::assertInstanceOf(Rejected::class, $result);
        self::assertSame(Rejected::NOT_FOUND, $result->reason);
    }

    /**
     * THE CROSS-TENANT CASE, DOMAIN-LEVEL. BETA's own "Organization" entity
     * id equals BETA's tenant id, so requesting it while scoped to ALPHA
     * must answer exactly the same `not_found` a wholly imaginary id gets —
     * never a distinguishable rejection that would confirm BETA exists.
     * Mirrors `ContextTenantIsolationTest`'s own invariant.
     */
    public function test_another_tenants_entity_is_indistinguishable_from_a_nonexistent_one(): void
    {
        $foreign = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'entity_type' => 'Organization',
            'entity_id' => self::BETA,
        ]);

        $imaginary = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'entity_type' => 'Organization',
            'entity_id' => 'wholly-imaginary',
        ]);

        self::assertInstanceOf(Rejected::class, $foreign);
        self::assertInstanceOf(Rejected::class, $imaginary);
        self::assertSame($imaginary->toArray(), $foreign->toArray());
    }

    public function test_a_subject_type_with_no_entity_mapping_at_all_is_not_found(): void
    {
        // No hpbrain_entity_mappings row for Person on this tenant at all —
        // the "unprovisioned tenant" case, same as
        // ContextTenantIsolationTest::test_an_unprovisioned_tenant_resolves_nothing_and_borrows_nothing.
        $result = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'entity_type' => 'Person',
            'entity_id' => '101',
        ]);

        self::assertInstanceOf(Rejected::class, $result);
        self::assertSame(Rejected::NOT_FOUND, $result->reason);
    }

    // ---- Role scenarios -----------------------------------------------------

    /** @return array<string, array{0: string, 1: string}> */
    public static function roles(): array
    {
        return [
            'viewer' => ['viewer', 'viewer'],
            'analyst' => ['analyst', 'staff'],
            'manager' => ['manager', 'staff'],
            'admin' => ['admin', 'admin'],
            'tenant_admin' => ['tenant_admin', 'admin'],
        ];
    }

    /** @dataProvider roles */
    public function test_each_real_role_gets_its_permissions_and_normalized_category(string $role, string $expectedCategory): void
    {
        $result = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'role' => $role,
        ]);

        self::assertNotInstanceOf(Rejected::class, $result);
        self::assertSame($role, $result->role);
        self::assertSame($expectedCategory, $result->roleCategory);
        self::assertSame(Role::from($role)->permissions(), $result->authorizationScope);
    }

    /**
     * The known, pre-existing `'member'` role gap (AuthController can issue
     * it; the `Role` enum has no case for it) — the assembler must not
     * crash or invent a category for a role this product does not define.
     */
    public function test_an_unrecognized_role_carries_through_with_no_category_and_no_permissions(): void
    {
        $result = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'role' => 'member',
        ]);

        self::assertNotInstanceOf(Rejected::class, $result);
        self::assertSame('member', $result->role);
        self::assertNull($result->roleCategory);
        self::assertSame([], $result->authorizationScope);
    }

    // ---- Decision context ---------------------------------------------------

    public function test_a_task_id_naming_a_real_decision_populates_decision_context(): void
    {
        DB::table('hpbrain_decisions')->insert([
            'id' => 'dec-sc-1',
            'tenant_id' => self::ALPHA,
            'recommendation_id' => null,
            'decided_by' => 'user-1',
            'rationale' => 'Approved outreach',
            'status' => 'approved',
            'confidence' => 0.75,
            'explanation' => 'Grounded on three signals.',
            'created_date' => '2026-08-02 00:00:00',
        ]);
        DB::statement("UPDATE hpbrain_decisions SET trace = '[\"ev-1\",\"ev-2\"]' WHERE id = 'dec-sc-1'");

        $result = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'task_id' => 'dec-sc-1',
        ]);

        self::assertNotInstanceOf(Rejected::class, $result);
        self::assertSame('dec-sc-1', $result->decisionId);
        self::assertSame('approved', $result->decisionType);
        self::assertSame(0.75, $result->confidence);
        self::assertSame('Grounded on three signals.', $result->explanation);
        self::assertSame(['ev-1', 'ev-2'], $result->evidenceRefs);
        self::assertSame('decision approved', $result->situation);
        self::assertSame([['entityType' => 'Decision', 'entityId' => 'dec-sc-1']], $result->sourceRecordRefs);
    }

    public function test_a_task_id_that_does_not_resolve_to_a_decision_is_not_an_error(): void
    {
        $result = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'task_id' => 'no-such-decision',
        ]);

        self::assertNotInstanceOf(Rejected::class, $result);
        self::assertNull($result->decisionId);
        self::assertSame([], $result->evidenceRefs);
    }

    public function test_a_decision_in_another_tenant_is_not_read_across(): void
    {
        DB::table('hpbrain_decisions')->insert([
            'id' => 'dec-sc-beta',
            'tenant_id' => self::BETA,
            'recommendation_id' => null,
            'decided_by' => 'user-2',
            'rationale' => 'Beta only',
            'status' => 'approved',
            'confidence' => 0.9,
            'created_date' => '2026-08-02 00:00:00',
        ]);

        $result = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'task_id' => 'dec-sc-beta',
        ]);

        self::assertNotInstanceOf(Rejected::class, $result);
        self::assertNull($result->decisionId);
    }

    // ---- intentHint: a hint, never a claim ----------------------------------

    public function test_intent_hint_is_carried_through_but_never_used_for_authorization(): void
    {
        $result = $this->assembler()->assemble(
            ['tenant_id' => self::ALPHA, 'user_id' => 'user-1'],
            ['intentHint' => 'reviewing quarterly attrition'],
        );

        self::assertNotInstanceOf(Rejected::class, $result);
        self::assertSame('reviewing quarterly attrition', $result->intentHint);
    }

    // ---- HTTP surface: trust boundary inherited from the route group -------

    public function test_an_unauthenticated_request_is_refused(): void
    {
        $this->getJson('/api/v1/shared-context/'.self::ALPHA)
            ->assertStatus(401);
    }

    public function test_a_route_tenant_that_differs_from_the_token_is_refused(): void
    {
        $this->getJson('/api/v1/shared-context/'.self::BETA, $this->token(self::ALPHA))
            ->assertStatus(403)
            ->assertJson(['error' => 'tenant_mismatch']);
    }

    public function test_the_http_endpoint_returns_the_assembled_context_for_the_tokens_own_tenant(): void
    {
        $body = $this->getJson(
            '/api/v1/shared-context/'.self::ALPHA.'?entityType=Organization&entityId='.self::ALPHA,
            $this->token(self::ALPHA),
        )->assertOk()->json();

        self::assertSame(self::ALPHA, $body['tenantId']);
        self::assertSame(1, $body['contextSchemaVersion']);
    }

    public function test_the_http_endpoint_maps_ambiguous_scope_to_422(): void
    {
        $this->getJson(
            '/api/v1/shared-context/'.self::ALPHA.'?entityType=Organization',
            $this->token(self::ALPHA),
        )->assertStatus(422)->assertJson(['reason' => Rejected::AMBIGUOUS_SCOPE]);
    }

    public function test_the_http_endpoint_maps_not_found_to_404(): void
    {
        $this->getJson(
            '/api/v1/shared-context/'.self::ALPHA.'?entityType=Organization&entityId=no-such-organization',
            $this->token(self::ALPHA),
        )->assertStatus(404)->assertJson(['reason' => Rejected::NOT_FOUND]);
    }

    // ---- Phase 6: stale/unauthorized context cannot survive an identity change ----

    /**
     * No caching exists anywhere in this layer (Phase 5 — deferred by
     * design). This proves that empirically: two sequential `assemble()`
     * calls for two different tenants/roles/entities, back to back, must
     * each reflect ONLY their own identity — nothing from the first call
     * (role, permissions, knowledge refs) may leak into or be reused by the
     * second, which is exactly what a naive cache keyed too loosely (or not
     * invalidated on identity change) would get wrong.
     */
    public function test_a_second_call_with_a_different_identity_never_reuses_the_first_calls_context(): void
    {
        $first = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'role' => 'admin',
            'entity_type' => 'Organization',
            'entity_id' => self::ALPHA,
        ]);

        $second = $this->assembler()->assemble([
            'tenant_id' => self::BETA,
            'user_id' => 'user-2',
            'role' => 'viewer',
        ]);

        self::assertNotInstanceOf(Rejected::class, $first);
        self::assertNotInstanceOf(Rejected::class, $second);

        self::assertSame(self::ALPHA, $first->tenantId);
        self::assertSame('admin', $first->role);
        self::assertNotEmpty($first->knowledgeRefs);

        // The second call must not carry ANY trace of the first's tenant,
        // role, permissions or knowledge refs — a fresh assembly, not a
        // reused or merged one.
        self::assertSame(self::BETA, $second->tenantId);
        self::assertSame('viewer', $second->role);
        self::assertSame([], $second->knowledgeRefs);
        self::assertNotSame($first->authorizationScope, $second->authorizationScope);
        self::assertNotSame($first->traceId, $second->traceId);

        // Same identity (ALPHA/admin) called again later must still resolve
        // independently — not short-circuited by the earlier BETA call.
        $third = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'role' => 'admin',
            'entity_type' => 'Organization',
            'entity_id' => self::ALPHA,
        ]);

        self::assertNotInstanceOf(Rejected::class, $third);
        self::assertSame($first->role, $third->role);
        self::assertNotSame($first->traceId, $third->traceId, 'a fresh assembly gets a fresh trace id even for the same identity');
    }

    /**
     * A permission/role change must be reflected on the VERY NEXT call —
     * there is nothing to invalidate because nothing is ever cached.
     */
    public function test_a_role_change_between_calls_is_reflected_immediately_with_no_stale_permissions(): void
    {
        $before = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'role' => 'admin',
        ]);

        $after = $this->assembler()->assemble([
            'tenant_id' => self::ALPHA,
            'user_id' => 'user-1',
            'role' => 'viewer',
        ]);

        self::assertNotInstanceOf(Rejected::class, $before);
        self::assertNotInstanceOf(Rejected::class, $after);
        self::assertNotSame($before->authorizationScope, $after->authorizationScope);
        self::assertSame(Role::VIEWER->permissions(), $after->authorizationScope);
        self::assertNotContains('tenant.manage', $after->authorizationScope, 'the downgraded role must not retain the admin-only permission it had a moment ago');
    }

    // ---- fixture -------------------------------------------------------------

    private function assembler(): ContextAssemblyContract
    {
        return app(ContextAssemblyContract::class);
    }

    /** @return array<string, string> */
    private function token(string $tenant, string $role = 'admin'): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-1', 'tenantId' => $tenant, 'role' => $role,
        ])];
    }
}
