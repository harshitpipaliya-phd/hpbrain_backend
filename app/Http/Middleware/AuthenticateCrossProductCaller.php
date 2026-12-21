<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Authorization\Role;
use App\Support\Jwt;
use Closure;
use Firebase\JWT\JWT as FirebaseJwt;
use Firebase\JWT\Key;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Unified KG Phase 1 — accepts either a normal human access token (same
 * contract as AuthenticateJwt) or a short-lived service JWT minted by K-12
 * or G2G's own backend on behalf of one of their admins (never the
 * browser — see lms_k12's / g2gv0's server-side Route Handlers for the
 * Enrichment Engine quarantine review UI).
 *
 * A service token never replaces EnsureTenantScope/RequirePermission below
 * it: it is bound to one tenant (the `tenant_id` claim) and the least-
 * privilege Role::SERVICE (read + update only), exactly like any other
 * caller — this middleware only decides WHO is calling, not what they may
 * do once authenticated.
 */
final class AuthenticateCrossProductCaller
{
    private const ALGO = 'HS256';

    public function handle(Request $request, Closure $next): Response
    {
        $header = $request->header('Authorization', '');

        if (! str_starts_with($header, 'Bearer ')) {
            return response()->json(['error' => 'missing_token'], 401);
        }

        $rawToken = substr($header, 7);

        if ($this->tryHumanToken($request, $rawToken)) {
            return $next($request);
        }

        if ($this->tryServiceToken($request, $rawToken)) {
            return $next($request);
        }

        return response()->json(['error' => 'invalid_token'], 401);
    }

    private function tryHumanToken(Request $request, string $rawToken): bool
    {
        try {
            $claims = Jwt::verify($rawToken);
        } catch (Throwable) {
            return false;
        }

        if (($claims['type'] ?? null) !== 'access') {
            return false;
        }

        $request->attributes->set('auth.userId', $claims['sub'] ?? null);
        $request->attributes->set('auth.tenantId', $claims['tenantId'] ?? null);
        $request->attributes->set('auth.role', $claims['role'] ?? null);

        return true;
    }

    private function tryServiceToken(Request $request, string $rawToken): bool
    {
        $secrets = (array) config('cross_product.service_jwt_secrets', []);
        $allowedCallers = (array) config('cross_product.allowed_callers', []);

        foreach ($secrets as $secret) {
            if ($secret === '') {
                continue;
            }

            try {
                $claims = (array) FirebaseJwt::decode($rawToken, new Key($secret, self::ALGO));
            } catch (Throwable) {
                // Wrong secret, or this secret's decode failed for any other
                // reason (bad signature, expired, malformed) — try the next
                // configured secret rather than failing on the first miss.
                continue;
            }

            $issuer = (string) ($claims['iss'] ?? '');

            if (
                ($claims['is_service'] ?? false) !== true
                || ! in_array($issuer, $allowedCallers, true)
                || empty($claims['tenant_id'])
            ) {
                continue;
            }

            $request->attributes->set('auth.userId', 'service:'.strtolower($issuer));
            $request->attributes->set('auth.tenantId', (string) $claims['tenant_id']);
            $request->attributes->set('auth.role', Role::SERVICE->value);

            // The real human who triggered this call on the calling product's
            // own side, if it told us — so EB's quarantine/health audit trail
            // can read "approved by priya@school.example (via K-12)" instead
            // of a generic "service:k-12" for every single review.
            if (! empty($claims['on_behalf_of']) && is_string($claims['on_behalf_of'])) {
                $request->attributes->set('auth.onBehalfOf', $claims['on_behalf_of']);
            }

            return true;
        }

        return false;
    }
}
