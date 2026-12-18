<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\AtlassianNotion\AtlassianNotionException;
use App\Domain\AtlassianNotion\AtlassianService;
use App\Http\Controllers\Controller;
use App\Jobs\RunAtlassianSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Atlassian Cloud connectors API (Confluence Cloud + Jira Cloud).
 *
 * Every authenticated route takes the tenant from the VERIFIED JWT. The one public route is
 * `GET atlassian/callback`, which trusts only the encrypted expiring state minted by connect()
 * and redirects back to the frontend with `/?atlassian=connected|denied|error&service=confluence|jira`.
 */
final class AtlassianController extends Controller
{
    private const CLOUD_ID_RULE = ['required', 'string', 'max:64', 'regex:/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/'];

    public function __construct(private readonly AtlassianService $atlassian)
    {
    }

    /** GET atlassian — setup state and both connections (confluence, jira). */
    public function show(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json($this->atlassian->status($this->tenantId($request))));
    }

    /** PUT atlassian/credentials — shared Atlassian OAuth 2.0 (3LO) app keys. */
    public function saveCredentials(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._\-]+$/'],
            'client_secret' => ['required', 'string', 'min:8', 'max:255', 'regex:/^\S+$/'],
        ]);

        return $this->guard(function () use ($request, $data) {
            $tenant = $this->tenantId($request);
            $this->atlassian->saveCredentials($tenant, $data['client_id'], $data['client_secret'], $this->actorId($request));
            $this->audit($tenant, 'credentials_saved', '-', $this->actorId($request));

            return response()->json($this->atlassian->status($tenant));
        });
    }

    /** DELETE atlassian/credentials — forgets the saved Atlassian OAuth app. */
    public function clearCredentials(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $tenant = $this->tenantId($request);
            $this->atlassian->clearCredentials($tenant);
            $this->audit($tenant, 'credentials_cleared', '-', $this->actorId($request));

            return response()->json($this->atlassian->status($tenant));
        });
    }

    /** POST atlassian/{service}/connect — Atlassian sign-in URL for confluence or jira. */
    public function connect(Request $request, string $service): JsonResponse
    {
        return $this->guard(fn () => response()->json([
            'url' => $this->atlassian->begin($this->tenantId($request), $this->actorId($request), $service),
        ]));
    }

    /** GET atlassian/callback — public OAuth callback. */
    public function callback(Request $request): RedirectResponse
    {
        $back = rtrim((string) config('brain.atlassian_notion.atlassian.frontend_url', 'http://localhost:5173'), '/');
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');
        $service = $state !== '' ? $this->atlassian->stateService($state) : null;

        $to = fn (string $result, string $extra = ''): RedirectResponse => redirect()->away(
            $back.'/?atlassian='.$result.($service !== null ? '&service='.$service : '').$extra
        );

        if ($request->query('error') !== null || $code === '' || $state === '') {
            return $to('denied');
        }

        try {
            $conn = $this->atlassian->complete($code, $state);
            $verified = $this->atlassian->verifyState($state);
            $this->audit($verified['tenant'], 'connected', (string) $conn['id'], $verified['user']);

            return $to('connected');
        } catch (AtlassianNotionException $e) {
            return $to('error', '&reason='.rawurlencode($e->errorCode));
        } catch (\Throwable $e) {
            Log::error('atlassian.callback_error', ['exception' => $e::class]);

            return $to('error', '&reason=unexpected');
        }
    }

    /** GET atlassian/confluence/sites */
    public function confluenceSites(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json([
            'sites' => $this->atlassian->sites($this->tenantId($request), 'confluence'),
        ]));
    }

    /** GET atlassian/confluence/spaces?site_id= */
    public function confluenceSpaces(Request $request): JsonResponse
    {
        $data = $request->validate(['site_id' => self::CLOUD_ID_RULE]);

        return $this->guard(fn () => response()->json([
            'spaces' => $this->atlassian->confluenceSpaces($this->tenantId($request), $data['site_id']),
        ]));
    }

    /** PUT atlassian/confluence/scope */
    public function chooseConfluenceScope(Request $request): JsonResponse
    {
        $data = $request->validate([
            'site_id' => self::CLOUD_ID_RULE,
            'space_ids' => ['required', 'array', 'min:1', 'max:10'],
            'space_ids.*' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/', 'distinct'],
        ]);

        return $this->guard(function () use ($request, $data) {
            $tenant = $this->tenantId($request);
            $conn = $this->atlassian->chooseConfluenceScope($tenant, $data['site_id'], $data['space_ids']);
            $this->audit($tenant, 'scope_chosen', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn]);
        });
    }

    /** GET atlassian/jira/sites */
    public function jiraSites(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json([
            'sites' => $this->atlassian->sites($this->tenantId($request), 'jira'),
        ]));
    }

    /** GET atlassian/jira/projects?site_id= */
    public function jiraProjects(Request $request): JsonResponse
    {
        $data = $request->validate(['site_id' => self::CLOUD_ID_RULE]);

        return $this->guard(fn () => response()->json([
            'projects' => $this->atlassian->jiraProjects($this->tenantId($request), $data['site_id']),
        ]));
    }

    /** PUT atlassian/jira/scope */
    public function chooseJiraScope(Request $request): JsonResponse
    {
        $data = $request->validate([
            'site_id' => self::CLOUD_ID_RULE,
            'project_keys' => ['required', 'array', 'min:1', 'max:10'],
            'project_keys.*' => ['required', 'string', 'max:31', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/', 'distinct'],
        ]);

        return $this->guard(function () use ($request, $data) {
            $tenant = $this->tenantId($request);
            $conn = $this->atlassian->chooseJiraScope($tenant, $data['site_id'], $data['project_keys']);
            $this->audit($tenant, 'scope_chosen', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn]);
        });
    }

    /** POST atlassian/{service}/sync */
    public function sync(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $tenant = $this->tenantId($request);
            $conn = $this->atlassian->markQueued($tenant, $service);
            RunAtlassianSyncJob::dispatch($tenant, $service, $this->actorId($request));
            $this->audit($tenant, 'sync_started', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn], 202);
        });
    }

    /** DELETE atlassian/{service} */
    public function destroy(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $tenant = $this->tenantId($request);
            $this->atlassian->disconnect($tenant, $service);
            $this->audit($tenant, 'disconnected', '-', $this->actorId($request));

            return response()->json(['disconnected' => true]);
        });
    }

    private function audit(string $tenant, string $action, string $entityId, string $actor = 'oauth'): void
    {
        try {
            if (! Schema::hasTable('hpbrain_audit_logs')) {
                return;
            }

            DB::table('hpbrain_audit_logs')->insert([
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(),
                'tenant_id' => $tenant,
                'entity_type' => 'atlassian_connection',
                'entity_id' => substr($entityId, 0, 36),
                'action' => 'atlassian.'.$action,
                'actor_id' => substr($actor, 0, 36),
                'actor_name' => substr($actor, 0, 36),
                'changes' => '{}',
                'ip_address' => request()->ip(),
                'user_agent' => mb_substr((string) request()->userAgent(), 0, 255),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('atlassian.audit_failed', ['exception' => $e::class]);
        }
    }

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (AtlassianNotionException $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('atlassian.unexpected', ['exception' => $e::class]);

            return response()->json([
                'error' => 'atlassian_error',
                'message' => 'The request could not be completed. It was logged for the administrator.',
            ], 500);
        }
    }
}
