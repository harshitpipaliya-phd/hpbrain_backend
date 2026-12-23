<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Authorization\Role;
use App\Domain\Universal\EntityResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class Controller
{
    protected function tenantId(Request $request): string
    {
        return (string) $request->attributes->get('tenantId');
    }

    protected function authTenantId(Request $request): string
    {
        return (string) $request->attributes->get('auth.tenantId');
    }

    /**
     * The actor as the Brain knows it: a string id (UUID from
     * hpbrain_auth_users, or 'dev-user-1' under the dev-bypass token). Correct
     * for every hpbrain_* table, all of which type created_by as text.
     */
    protected function actorId(Request $request): string
    {
        return (string) $request->attributes->get('auth.userId');
    }

    /**
     * The reviewer id for an action that asserts a human validated something
     * (e.g. approving a relationship candidate or a quarantined entity) —
     * stricter than actorId(). A human token is always attributable. A
     * service-to-service token (AuthenticateCrossProductCaller, auth.role ===
     * Role::SERVICE) is only attributable when the calling product told us
     * who on its own side triggered this (`on_behalf_of`); without that
     * claim, a bare service call must not be able to make a write look like
     * a person reviewed it — it would otherwise fall back to a generic
     * 'service:k-12'/'service:g2g' id that no one actually chose.
     *
     * Intentionally not used by reject()/rollback() — declining or reverting
     * something is not asserting a validated fact, so those stay reachable
     * by a bare service token like every other legitimate service-to-service
     * operation.
     *
     * @throws RuntimeException when a service caller has no on_behalf_of claim
     */
    protected function attributableReviewerId(Request $request): string
    {
        $onBehalfOf = $request->attributes->get('auth.onBehalfOf');

        if (is_string($onBehalfOf) && $onBehalfOf !== '') {
            return $onBehalfOf;
        }

        if ($request->attributes->get('auth.role') === Role::SERVICE->value) {
            throw new RuntimeException(
                'This action requires an attributable human reviewer. A service-to-service call must include on_behalf_of.'
            );
        }

        // Matches GraphQuarantineController's own actorId() ?: auth()->id()
        // fallback: callers authenticated via a guard (tests, actingAs)
        // rather than AuthenticateCrossProductCaller's request attributes
        // still get a non-empty reviewer id.
        return $this->actorId($request) ?: (string) auth()->id();
    }

    /**
     * The actor as the source system knows it: a numeric person id, or null.
     *
     * The ERP's own tables type created_by as BIGINT, while Brain identities
     * are strings. Writing
     * actorId() into them raised
     *
     *     SQLSTATE[22007]: Incorrect integer value: 'dev-user-1' for column created_by
     *
     * which made creating an organization, department or person fail for every
     * caller — not just under the dev token, since hpbrain_auth_users ids are
     * UUIDs too.
     *
     * Resolution order: a numeric id is used as-is; otherwise the Brain user's
     * email is matched against the resolved Person source to find their real
     * ERP row. If neither
     * resolves, the column is left NULL — it is nullable on all four tables, and
     * an honest NULL beats attributing the write to whichever employee happens
     * to hold id 1.
     */
    protected function actorErpId(Request $request): ?int
    {
        $actor = $request->attributes->get('auth.userId');

        if (is_numeric($actor)) {
            return (int) $actor;
        }

        $email = DB::table('hpbrain_auth_users')->where('id', $actor)->value('email');

        if (is_string($email) && $email !== '') {
            $person = app(EntityResolver::class)->resolve($this->tenantId($request), 'Person');

            $id = DB::table($person->table)
                ->where($person->field('email'), $email)
                ->where($person->tenantKey, $this->tenantId($request))
                ->whereNull('deleted_at')
                ->value($person->primaryKey);
            if ($id !== null) {
                return (int) $id;
            }
        }

        return null;
    }
}
