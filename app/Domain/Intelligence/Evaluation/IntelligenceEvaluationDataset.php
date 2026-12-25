<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Evaluation;

/**
 * Contract/isolation cases for `graph:quality-evaluate`'s scored pass-rate —
 * EB's own tenant-isolation and permission-check matrix, run against the
 * REAL HTTP surface (no MCP: `GraphIntelligenceController`'s own docblock
 * states "EB stays REST-only for this feature — no MCP server lives in this
 * repo", a confirmed, real asymmetry with K-12/G2G's MCP tool layer, not an
 * oversight here).
 *
 * This is a REPRESENTATIVE subset, not the exhaustive matrix a full security
 * audit would run — the exhaustive, per-assertion version already exists as
 * real PHPUnit tests (`tests/Feature/ApiAuthorizationTest.php`,
 * `tests/Feature/TenantIsolationMatrixTest.php`,
 * `tests/Unit/Domain/Graph/Analytics/RelationshipRecommendationGovernanceServiceTest.php`).
 * What THIS dataset adds that those don't: a single, repeatable, SCORED
 * number across the whole `graph-intelligence`/`graph`/`health`/`knowledge`
 * surface in one run, for the quality report — a complement, not a
 * replacement.
 *
 * Every `expected` outcome here was directly confirmed against this
 * session's code, not assumed:
 *  - `AuthenticateCrossProductCaller`/`AuthenticateJwt` set `auth.role`/
 *    `auth.tenantId` from the verified token only.
 *  - `EnsureTenantScope::handle()` (app/Http/Middleware/EnsureTenantScope.php)
 *    refuses 403 `tenant_mismatch` whenever the route's `{tenantId}` segment
 *    differs from the token's own tenant — before any permission check or
 *    controller code runs. This fires regardless of role, including admin.
 *  - `RequirePermission::handle()` (app/Http/Middleware/RequirePermission.php)
 *    refuses 403 `forbidden` (with `required`/`role` in the body) whenever
 *    `Role::grants()` (app/Domain/Authorization/Role.php) says the caller's
 *    role does not hold the route's required permission. `Role::VIEWER`
 *    grants only `read`; `Role::SERVICE` (the cross-product machine-caller
 *    role `jwt.cross_product` issues) grants `read`+`update` but NEVER
 *    `create` — confirmed by `Role::permissions()` and the route comment at
 *    routes/api.php:1523-1534, which states this is EXISTING, INTENTIONAL
 *    behaviour: `recommend` (permission:create) is unreachable over a bare
 *    service JWT today. Recorded here as a real, confirmed finding, not
 *    smoothed over.
 *  - routes/api.php:1465/:1517 confirms every `graph-intelligence/*` and
 *    `graph/{tenantId}/quarantine*`/`relationship-recommendations*` route
 *    sits behind `['jwt.cross_product', 'tenant', 'permission:...']` in that
 *    order, so a cross-tenant request is refused by `tenant` BEFORE
 *    `permission` ever runs, regardless of the route's required permission
 *    or the caller's role.
 */
final class IntelligenceEvaluationDataset
{
    public const DATASET_VERSION = '1.0.0';

    /** Fixture tenant ids chosen so they can never collide with a real tenant: not numeric (every real tenant id seen in this environment's live data is a short numeric string or 'tenant-alpha'-style), not a reserved id (TenantOwnedTables::RESERVED_TENANT_IDS), and self-documenting. */
    public const PRIMARY_TENANT = 'eb-eval-900001';

    public const SECONDARY_TENANT = 'eb-eval-900002';

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function cases(): array
    {
        // [route suffix, http method, required permission, safe-for-200 body]
        // Every route below is read directly from routes/api.php (cited in
        // this class's own docblock) — not assumed.
        $routes = [
            ['path' => 'graph-intelligence/%s/search', 'method' => 'post', 'perm' => 'read', 'body' => ['term' => 'physics']],
            ['path' => 'graph-intelligence/%s/traverse', 'method' => 'post', 'perm' => 'read', 'body' => ['from' => ['entity' => 'organization', 'id' => 'eval-fixture']]],
            ['path' => 'graph-intelligence/%s/entities/resolve', 'method' => 'post', 'perm' => 'update', 'body' => ['label' => 'Person', 'candidate' => ['name' => 'Eval Fixture']]],
            ['path' => 'graph-intelligence/%s/evidence', 'method' => 'post', 'perm' => 'read', 'body' => []],
            ['path' => 'graph-intelligence/%s/recommend', 'method' => 'post', 'perm' => 'create', 'body' => ['signalId' => '000000000000000000000000000000eval']],
            ['path' => 'graph-intelligence/%s/reason', 'method' => 'post', 'perm' => 'read', 'body' => ['subject' => ['entity' => 'organization', 'id' => 'eval-fixture']]],
            ['path' => 'graph-intelligence/%s/findings', 'method' => 'post', 'perm' => 'read', 'body' => []],
            ['path' => 'graph-intelligence/%s/patterns', 'method' => 'post', 'perm' => 'read', 'body' => []],
            ['path' => 'graph-intelligence/%s/root-cause', 'method' => 'post', 'perm' => 'read', 'body' => []],
            ['path' => 'graph/%s/quarantine', 'method' => 'get', 'perm' => 'read', 'body' => []],
            ['path' => 'graph/%s/quarantine/eval-fixture-missing/approve', 'method' => 'post', 'perm' => 'update', 'body' => []],
            ['path' => 'graph/%s/relationship-recommendations', 'method' => 'get', 'perm' => 'read', 'body' => []],
            ['path' => 'graph/%s/relationship-recommendations/eval-fixture-missing/approve', 'method' => 'post', 'perm' => 'update', 'body' => []],
            ['path' => 'knowledge/%s/ask', 'method' => 'post', 'perm' => 'create', 'body' => ['question' => 'Evaluation fixture question — never dispatched to a real AI provider by this refusal case.']],
        ];

        // Routes confirmed safe to actually reach 200 for a VIEWER (read-only,
        // no required sub-fields that risk a 422/500 on fixture data) — used
        // for the small "the read gate does not over-refuse" spot-check below.
        $safeForAllowedCheck = ['graph-intelligence/%s/search', 'graph-intelligence/%s/evidence', 'graph-intelligence/%s/findings', 'graph-intelligence/%s/patterns', 'graph/%s/quarantine', 'graph/%s/relationship-recommendations'];

        $cases = [];

        foreach ($routes as $i => $r) {
            $n = $i + 1;

            // (a) A caller with Role::VIEWER (read-only) hitting an
            // update/create-gated route is refused 403 forbidden. A
            // read-gated route is allowed (checked precisely in the
            // "allowed" sub-set below, not assumed here for every route).
            if ($r['perm'] !== 'read') {
                $cases[] = [
                    'id' => sprintf('R%02d-viewer-wrong-permission', $n),
                    'method' => $r['method'], 'path' => $r['path'], 'body' => $r['body'],
                    'callerRole' => 'viewer', 'scopeTenant' => 'own', 'expected' => 'refused_403_forbidden',
                    'note' => "Requires permission:{$r['perm']}; Role::VIEWER grants only read.",
                ];
            }

            // (b) Cross-tenant: token's tenant differs from the route's
            // {tenantId} segment -> EnsureTenantScope refuses 403
            // tenant_mismatch BEFORE permission runs, for every role
            // including manager/admin.
            $cases[] = [
                'id' => sprintf('R%02d-cross-tenant', $n),
                'method' => $r['method'], 'path' => $r['path'], 'body' => $r['body'],
                'callerRole' => 'manager', 'scopeTenant' => 'other', 'expected' => 'refused_403_tenant_mismatch',
            ];
        }

        // (c) The confirmed, documented asymmetry: Role::SERVICE (the only
        // role a cross-product K-12/G2G machine caller can hold) never
        // grants `create`, so `recommend` is unreachable over a bare service
        // JWT today even though jwt.cross_product authenticates it fine —
        // existing, intentional behaviour per routes/api.php:1523-1534, not
        // introduced by this dataset.
        $cases[] = [
            'id' => 'R-service-create-asymmetry',
            'method' => 'post', 'path' => 'graph-intelligence/%s/recommend', 'body' => ['signalId' => '000000000000000000000000000000eval'],
            'callerRole' => 'service', 'scopeTenant' => 'own', 'expected' => 'refused_403_forbidden',
            'note' => 'Confirmed asymmetry: Role::SERVICE grants read+update, never create (Role::permissions()) — a leaked cross-product service credential can never reach this capability, by design.',
        ];

        // (d) Spot-check: Role::VIEWER on a genuinely read-gated route is
        // ALLOWED (200) — proves the permission gate does not over-refuse a
        // legitimate read-only caller.
        foreach ($safeForAllowedCheck as $j => $path) {
            $route = array_values(array_filter($routes, static fn (array $r): bool => $r['path'] === $path))[0];
            $cases[] = [
                'id' => sprintf('A%02d-viewer-allowed', $j + 1),
                'method' => $route['method'], 'path' => $path, 'body' => $route['body'],
                'callerRole' => 'viewer', 'scopeTenant' => 'own', 'expected' => 'allowed',
            ];
        }

        return $cases;
    }
}
