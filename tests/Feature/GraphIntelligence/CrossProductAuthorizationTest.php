<?php

declare(strict_types=1);

namespace Tests\Feature\GraphIntelligence;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Universal Graph Intelligence API (EB slice) — cross-product authorization.
 *
 * Exercises the real `AuthenticateCrossProductCaller` service-JWT path (the
 * same path GraphIngestControllerTest already proved for the ingest bridge)
 * against all 5 new `graph-intelligence` routes, for both callers the
 * middleware accepts today (`K-12`, `G2G`). Token-minting helper copied from
 * GraphIngestControllerTest::serviceToken() verbatim — same secret config,
 * same claim shape — rather than re-derived.
 *
 * NOT TESTED HERE (deliberately, per spec): a K-12-vs-G2G per-route
 * restriction. AuthenticateCrossProductCaller::tryServiceToken()'s
 * `allowed_callers` check is flat/global — either issuer passes every
 * route's authentication layer identically — so there is no such
 * distinction to assert.
 */
final class CrossProductAuthorizationTest extends TestCase
{
    use BuildsBrainSchema;

    private const SECRET = 'test-cross-product-secret';
    private const TENANT = 'tenant-graph-intel-auth';
    private const SIGNAL_ID = '11111111-1111-1111-1111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();

        config([
            'cross_product.service_jwt_secrets' => [self::SECRET],
            'cross_product.allowed_callers' => ['K-12', 'G2G'],
        ]);

        DB::table('hpbrain_signals')->insert([
            'id' => self::SIGNAL_ID,
            'tenant_id' => self::TENANT,
            'source' => 'test-fixture',
            'classification' => 'Attendance Anomaly',
            'priority' => 'normal',
            'severity' => 'low',
            'status' => 'new',
            'created_by' => 'system',
            'created_date' => now()->format('Y-m-d H:i:s'),
        ]);

        DB::table('hpbrain_evidence')->insert([
            'id' => '44444444-4444-4444-4444-444444444444',
            'tenant_id' => self::TENANT,
            'signal_id' => self::SIGNAL_ID,
            'source' => 'test-fixture',
            'evidence_type' => 'observation',
            'content' => json_encode(['summary' => 'Three consecutive unexplained absences.']),
            'provenance' => json_encode(['source' => 'test', 'ts' => now()->toIso8601String(), 'confidence' => 0.75]),
            'confidence' => 0.75,
            'hash' => str_repeat('a', 64),
            'status' => 'active',
            'observed_date' => now()->subDay()->format('Y-m-d H:i:s'),
            'created_by' => 'system',
            'created_date' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    private function serviceToken(string $issuer, string $tenantId, int $ttl = 60): string
    {
        return JWT::encode([
            'is_service' => true,
            'iss' => $issuer,
            'tenant_id' => $tenantId,
            'on_behalf_of' => 'system:test',
            'exp' => time() + $ttl,
        ], self::SECRET, 'HS256');
    }

    /** @return iterable<string, array{string}> */
    public static function issuers(): iterable
    {
        yield 'K-12' => ['K-12'];
        yield 'G2G' => ['G2G'];
    }

    // ---- Happy path, both issuers, all 5 routes ----------------------------

    #[DataProvider('issuers')]
    public function test_search_happy_path(string $issuer): void
    {
        $token = $this->serviceToken($issuer, self::TENANT);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/search', ['term' => 'Attendance'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['term', 'hits', 'truncated']]);
    }

    #[DataProvider('issuers')]
    public function test_traverse_happy_path(string $issuer): void
    {
        $token = $this->serviceToken($issuer, self::TENANT);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/traverse', [
                'from' => ['label' => 'Signal', 'id' => self::SIGNAL_ID],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['mode', 'nodes', 'edges', 'explanation']]);
    }

    #[DataProvider('issuers')]
    public function test_resolve_entity_happy_path(string $issuer): void
    {
        $token = $this->serviceToken($issuer, self::TENANT);

        // permission:update — granted to Role::SERVICE, unlike permission:create.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/entities/resolve', [
                'label' => 'Signal',
                'candidate' => ['name' => 'A brand new candidate signal'],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['status', 'matched', 'candidates', 'explanation']]);
    }

    #[DataProvider('issuers')]
    public function test_evidence_happy_path(string $issuer): void
    {
        $token = $this->serviceToken($issuer, self::TENANT);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/evidence', [])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.count', 1)
            ->assertJsonStructure(['data' => ['items', 'count', 'limit']]);
    }

    /**
     * recommend is gated at `permission:create` — matching
     * ReasoningEngineController::recommend()'s own route exactly, per spec.
     * Role::SERVICE, which EVERY service-JWT cross-product caller resolves
     * to (AuthenticateCrossProductCaller::tryServiceToken() sets
     * `auth.role` to Role::SERVICE->value unconditionally), grants
     * read+update only — never create (Role::permissions()). So the
     * correct, honest result for a bare service-JWT caller here is 403:
     * the authorization gate working exactly as designed, not a defect
     * introduced by this slice. GraphIntelligenceEndpointsTest proves the
     * route+controller logic itself with a caller whose role DOES hold
     * create.
     */
    #[DataProvider('issuers')]
    public function test_recommend_is_forbidden_for_a_bare_service_token(string $issuer): void
    {
        $token = $this->serviceToken($issuer, self::TENANT);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/recommend', ['signalId' => self::SIGNAL_ID])
            ->assertStatus(403);
    }

    // ---- Unauthorized cases (one representative route: search) ------------

    public function test_rejects_a_request_with_no_token(): void
    {
        $this->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/search', ['term' => 'x'])
            ->assertStatus(401);
    }

    public function test_rejects_a_malformed_token(): void
    {
        $this->withHeader('Authorization', 'Bearer not-a-real-jwt-at-all')
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/search', ['term' => 'x'])
            ->assertStatus(401);
    }

    public function test_rejects_an_expired_token(): void
    {
        $token = $this->serviceToken('K-12', self::TENANT, -60);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/search', ['term' => 'x'])
            ->assertStatus(401);
    }

    public function test_rejects_an_issuer_not_in_allowed_callers(): void
    {
        $token = $this->serviceToken('EB', self::TENANT);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/search', ['term' => 'x'])
            ->assertStatus(401);
    }

    public function test_rejects_a_valid_token_missing_the_tenant_id_claim(): void
    {
        $token = JWT::encode([
            'is_service' => true,
            'iss' => 'K-12',
            'on_behalf_of' => 'system:test',
            'exp' => time() + 60,
        ], self::SECRET, 'HS256');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/search', ['term' => 'x'])
            ->assertStatus(401);
    }
}
