<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Navigation\NavigationDefaults;
use App\Support\Jwt;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * The sidebar migration's actual new behaviour: a tenant's first request for
 * its navigation seeds hpbrain_navigation_items from NavigationDefaults, is
 * idempotent on every later request, and returns a role-scoped section/item
 * tree rather than the flat list the repository alone would return.
 *
 * The pinned per-role counts here must stay in step with
 * NavigationDefaults::roleViews() and with the mirrored fixture
 * hp-enterprise-brain/tests/fixtures/navigationFixture.ts — all three are the
 * same fact, stated three times on purpose: once as the real data, once as
 * this backend's own regression test, once as the frontend's render fixture.
 */
final class NavigationDefaultsSeedingTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-navseed';

    /**
     * role_key is a query parameter this endpoint filters by, independent of
     * the caller's own authenticated role — the frontend passes the signed-in
     * user's role as role_key, but nothing here requires them to match. So
     * every call below authenticates as 'admin' (always permitted to read its
     * own tenant) and varies role_key alone to exercise each menu.
     */
    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-navseed', 'tenantId' => self::TENANT, 'role' => 'admin',
        ])];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
    }

    private function leafCount(array $tree): int
    {
        $count = 0;
        foreach ($tree as $node) {
            $count += count($node['children'] ?? []);
        }

        return $count;
    }

    /** @test */
    public function first_request_seeds_the_tenant_and_later_requests_do_not_duplicate(): void
    {
        $this->assertSame(0, DB::table('hpbrain_navigation_items')->where('tenant_id', self::TENANT)->count());

        $this->withHeaders($this->auth())->getJson('/api/v1/navigation/'.self::TENANT)->assertStatus(200);
        $afterFirst = DB::table('hpbrain_navigation_items')->where('tenant_id', self::TENANT)->count();
        $this->assertGreaterThan(0, $afterFirst);

        $this->withHeaders($this->auth())->getJson('/api/v1/navigation/'.self::TENANT)->assertStatus(200);
        $this->withHeaders($this->auth())->getJson('/api/v1/navigation/'.self::TENANT)->assertStatus(200);

        $this->assertSame(
            $afterFirst,
            DB::table('hpbrain_navigation_items')->where('tenant_id', self::TENANT)->count(),
            'a later request must not insert the defaults again',
        );
    }

    /** @test */
    public function returns_a_nested_section_and_item_tree_not_a_flat_list(): void
    {
        $tree = $this->withHeaders($this->auth())
            ->getJson('/api/v1/navigation/'.self::TENANT)
            ->assertStatus(200)
            ->json();

        $this->assertNotEmpty($tree);

        foreach ($tree as $section) {
            $this->assertArrayHasKey('children', $section);
            $this->assertNotEmpty($section['children'], $section['label'].' must have at least one visible item for admin');

            foreach ($section['children'] as $item) {
                $this->assertNotEmpty($item['route']);
                // A leaf still carries a children key (NavigationBuilder sets it on
                // every node), just an empty array — it has no submenu of its own.
                $this->assertSame([], $item['children']);
            }
        }
    }

    public static function roleCounts(): array
    {
        return [
            ['admin', 40],
            ['tenant_admin', 38],
            ['manager', 21],
            ['analyst', 22],
            ['viewer', 11],
            ['member', 2],
        ];
    }

    /**
     * @test
     * @dataProvider roleCounts
     */
    public function offers_each_role_exactly_its_pinned_item_count(string $role, int $expected): void
    {
        $tree = $this->withHeaders($this->auth())
            ->getJson('/api/v1/navigation/'.self::TENANT.'?role_key='.$role)
            ->assertStatus(200)
            ->json();

        $this->assertSame($expected, $this->leafCount($tree), "{$role} should see exactly {$expected} items");
    }

    /** @test */
    public function admin_sees_every_declared_item_and_no_role_sees_one_admin_does_not(): void
    {
        $adminTree = $this->withHeaders($this->auth())
            ->getJson('/api/v1/navigation/'.self::TENANT.'?role_key=admin')
            ->assertStatus(200)->json();

        $adminRoutes = [];
        foreach ($adminTree as $section) {
            foreach ($section['children'] as $item) {
                $adminRoutes[$item['route']] = true;
            }
        }

        $this->assertSame(count(NavigationDefaults::items()), count($adminRoutes));

        foreach (['tenant_admin', 'manager', 'analyst', 'viewer', 'member'] as $role) {
            $tree = $this->withHeaders($this->auth())
                ->getJson('/api/v1/navigation/'.self::TENANT.'?role_key='.$role)
                ->assertStatus(200)->json();

            foreach ($tree as $section) {
                foreach ($section['children'] as $item) {
                    $this->assertArrayHasKey($item['route'], $adminRoutes, "{$role} offers {$item['route']}, which admin does not see");
                }
            }
        }
    }

    /** @test */
    public function keeps_settings_manage_items_out_of_every_role_below_tenant_admin(): void
    {
        $settingsManageItems = ['ingestion', 'rbac', 'scheduler', 'documents', 'integrations', 'audit', 'eventbus'];

        foreach (['manager', 'analyst', 'viewer', 'member'] as $role) {
            $tree = $this->withHeaders($this->auth())
                ->getJson('/api/v1/navigation/'.self::TENANT.'?role_key='.$role)
                ->assertStatus(200)->json();

            $routes = [];
            foreach ($tree as $section) {
                foreach ($section['children'] as $item) {
                    $routes[] = $item['route'];
                }
            }

            foreach ($settingsManageItems as $route) {
                $this->assertNotContains($route, $routes, "{$role} must not see {$route}");
            }
        }
    }

    /** @test */
    public function missing_role_key_defaults_to_member_rather_than_erroring(): void
    {
        $response = $this->withHeaders($this->auth())
            ->getJson('/api/v1/navigation/'.self::TENANT)
            ->assertStatus(200);

        $this->assertSame(2, $this->leafCount($response->json()));
    }
}
