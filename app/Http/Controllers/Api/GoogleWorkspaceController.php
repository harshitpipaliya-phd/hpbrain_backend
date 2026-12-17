<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\GoogleWorkspace\GoogleWorkspaceException;
use App\Domain\GoogleWorkspace\GoogleWorkspaceService;
use App\Http\Controllers\Controller;
use App\Jobs\RunGoogleWorkspaceSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Gmail + Google Calendar connectors API.
 *
 * Every authenticated route takes the tenant from the VERIFIED token. The one public route is the
 * OAuth callback, which Google's redirect reaches without an Authorization header; it trusts nothing
 * but the encrypted, expiring state minted by begin() for a logged-in admin, and it never returns data —
 * only a redirect back to the app. Tokens are never returned, logged or placed in a URL. The Google app
 * keys are managed by the Google Drive credentials endpoints (shared), not here.
 */
final class GoogleWorkspaceController extends Controller
{
    /** Gmail label ids and calendar ids. Mirrors GoogleWorkspaceClient::safeId. */
    private const ID_RULE = ['string', 'max:256', 'regex:/^[A-Za-z0-9@._#%+=~-]+$/'];

    public function __construct(private readonly GoogleWorkspaceService $google)
    {
    }

    /** GET google-workspace — setup state and both connections. */
    public function show(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json($this->google->status($this->tenantId($request))));
    }

    /** POST google-workspace/{service}/connect — the Google sign-in address for this admin. */
    public function connect(Request $request, string $service): JsonResponse
    {
        return $this->guard(fn () => response()->json([
            'url' => $this->google->begin($this->tenantId($request), $this->actorId($request), $service),
        ]));
    }

    /** GET google-workspace/callback — public; Google redirects the browser here. */
    public function callback(Request $request): RedirectResponse
    {
        $back = rtrim((string) config('brain.google_workspace.frontend_url'), '/');
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');
        $service = $state !== '' ? $this->google->stateService($state) : null;

        $to = fn (string $result, string $extra = ''): RedirectResponse => redirect()->away(
            $back.'/?gws='.$result.($service !== null ? '&service='.$service : '').$extra
        );

        if ($request->query('error') !== null || $code === '' || $state === '') {
            return $to('denied');
        }

        try {
            $conn = $this->google->complete($code, $state);
            $verified = $this->google->verifyState($state);
            $this->audit($verified['tenant'], 'connected', (string) $conn['id'], $verified['user']);

            return $to('connected');
        } catch (GoogleWorkspaceException $e) {
            return $to('error', '&reason='.rawurlencode($e->errorCode));
        } catch (\Throwable $e) {
            Log::error('google_workspace.callback_error', ['exception' => $e::class]);

            return $to('error', '&reason=unexpected');
        }
    }

    /** GET google-workspace/gmail/labels */
    public function labels(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json(['labels' => $this->google->labels($this->tenantId($request))]));
    }

    /** PUT google-workspace/gmail/scope */
    public function chooseGmailScope(Request $request): JsonResponse
    {
        $data = $request->validate([
            'label_ids' => ['required', 'array', 'min:1', 'max:10'],
            'label_ids.*' => ['required', ...self::ID_RULE, 'distinct'],
            'days_back' => ['required', 'integer', Rule::in([30, 90, 180, 365])],
        ]);

        return $this->guard(function () use ($request, $data) {
            $conn = $this->google->chooseGmailScope($this->tenantId($request), $data);
            $this->audit($this->tenantId($request), 'scope_chosen', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn]);
        });
    }

    /** GET google-workspace/calendar/calendars */
    public function calendars(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json(['calendars' => $this->google->calendars($this->tenantId($request))]));
    }

    /** PUT google-workspace/calendar/scope */
    public function chooseCalendarScope(Request $request): JsonResponse
    {
        $data = $request->validate([
            'calendar_ids' => ['required', 'array', 'min:1', 'max:5'],
            'calendar_ids.*' => ['required', ...self::ID_RULE, 'distinct'],
            'days_back' => ['required', 'integer', Rule::in([30, 90, 180, 365])],
        ]);

        return $this->guard(function () use ($request, $data) {
            $conn = $this->google->chooseCalendarScope($this->tenantId($request), $data);
            $this->audit($this->tenantId($request), 'scope_chosen', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn]);
        });
    }

    /** POST google-workspace/{service}/sync — queue a sync; overlap is refused. */
    public function sync(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $tenant = $this->tenantId($request);
            $conn = $this->google->markQueued($tenant, $service);
            RunGoogleWorkspaceSyncJob::dispatch($tenant, $service, $this->actorId($request));
            $this->audit($tenant, 'sync_started', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn], 202);
        });
    }

    /** DELETE google-workspace/{service} — forget the link. Imported records stay. */
    public function destroy(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $this->google->disconnect($this->tenantId($request), $service);
            $this->audit($this->tenantId($request), 'disconnected', '-', $this->actorId($request));

            return response()->json(['disconnected' => true]);
        });
    }

    private function audit(string $tenant, string $action, string $entityId, string $actor = 'oauth'): void
    {
        try {
            if (! \Illuminate\Support\Facades\Schema::hasTable('hpbrain_audit_logs')) {
                return;
            }

            \Illuminate\Support\Facades\DB::table('hpbrain_audit_logs')->insert([
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(), 'tenant_id' => $tenant, 'entity_type' => 'google_workspace_connection',
                'entity_id' => substr($entityId, 0, 36), 'action' => 'google_workspace.'.$action,
                'actor_id' => substr($actor, 0, 36), 'actor_name' => substr($actor, 0, 36), 'changes' => '{}',
                'ip_address' => request()->ip(), 'user_agent' => mb_substr((string) request()->userAgent(), 0, 255), 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('google_workspace.audit_failed', ['exception' => $e::class]);
        }
    }

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (GoogleWorkspaceException $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('google_workspace.unexpected', ['exception' => $e::class]);

            return response()->json(['error' => 'google_workspace_error', 'message' => 'The request could not be completed. It was logged for the administrator.'], 500);
        }
    }
}
