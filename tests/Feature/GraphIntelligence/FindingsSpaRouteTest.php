<?php

declare(strict_types=1);

namespace Tests\Feature\GraphIntelligence;

use App\Support\Jwt;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Regression test for the EB SPA's own door onto the Finding contract:
 * `POST /api/v1/graph/{tenantId}/findings` (and its patterns/root-cause/
 * risk-indicators presets), added so a normal `jwt`-authenticated browser
 * session can reach `GraphIntelligenceController::findings()` etc. without
 * needing the `jwt.cross_product` mechanism reserved for K-12/G2G service
 * callers. Proves the new path resolves, answers 200, and — critically —
 * that it did NOT shadow the pre-existing `jwt.cross_product` route
 * registered at the different path `graph-intelligence/{tenantId}/findings`.
 */
final class FindingsSpaRouteTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-findings-spa-route';

    /** @return array<string, string> */
    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-admin-1', 'tenantId' => self::TENANT, 'role' => 'admin',
        ])];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
    }

    public function test_the_spa_route_answers_findings_for_a_normal_jwt_session(): void
    {
        $response = $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph/'.self::TENANT.'/findings', []);

        $response->assertOk()->assertJsonPath('success', true);
        $response->assertJsonStructure(['data' => ['findings', 'undetermined', 'sources']]);
    }

    public function test_the_three_presets_each_answer_on_the_spa_path(): void
    {
        foreach (['patterns', 'root-cause', 'risk-indicators'] as $preset) {
            $response = $this->withHeaders($this->auth())
                ->postJson('/api/v1/graph/'.self::TENANT.'/'.$preset, []);

            $response->assertOk()->assertJsonPath('success', true);
        }
    }

    public function test_the_cross_product_path_still_resolves_to_the_same_controller_unshadowed(): void
    {
        $response = $this->withHeaders($this->auth())
            ->postJson('/api/v1/graph-intelligence/'.self::TENANT.'/findings', []);

        $response->assertOk()->assertJsonPath('success', true);
        $response->assertJsonStructure(['data' => ['findings', 'undetermined', 'sources']]);
    }
}
