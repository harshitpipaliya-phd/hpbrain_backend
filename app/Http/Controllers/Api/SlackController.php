<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Slack\SlackException;
use App\Domain\Slack\SlackService;
use App\Http\Controllers\Controller;
use App\Jobs\RunSlackSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Slack connector API (public channels -> messages).
 *
 * Every authenticated route takes the tenant from the VERIFIED token. The one public route is the OAuth
 * callback, which Slack's redirect reaches without an Authorization header; it trusts nothing but the
 * encrypted, expiring state minted by connect() for a logged-in admin, and it never returns data — only
 * a redirect back to the app. Tokens are never returned, logged or placed in a URL.
 */
final class SlackController extends Controller
{
    public function __construct(private readonly SlackService $slack)
    {
    }

    /** GET slack — setup state and the connection. */
    public function show(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json($this->slack->status($this->tenantId($request))));
    }

    /** PUT slack/credentials — the organization's Slack app. The secret is write-only. */
    public function saveCredentials(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._\-]+$/'],
            'client_secret' => ['required', 'string', 'min:8', 'max:255', 'regex:/^\S+$/'],
        ]);

        return $this->guard(function () use ($request, $data) {
            $tenant = $this->tenantId($request);
            $this->slack->saveCredentials($tenant, $data['client_id'], $data['client_secret'], $this->actorId($request));
            $this->audit($tenant, 'credentials_saved', '-', $this->actorId($request));

            return response()->json($this->slack->status($tenant));
        });
    }

    /** DELETE slack/credentials — forget the saved Slack app. */
    public function clearCredentials(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $tenant = $this->tenantId($request);
            $this->slack->clearCredentials($tenant);
            $this->audit($tenant, 'credentials_cleared', '-', $this->actorId($request));

            return response()->json($this->slack->status($tenant));
        });
    }

    /** POST slack/connect — the Slack "Add to Slack" address for this admin. */
    public function connect(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json(['url' => $this->slack->begin($this->tenantId($request), $this->actorId($request))]));
    }

    /** GET slack/callback — public; Slack redirects the browser here. */
    public function callback(Request $request): RedirectResponse
    {
        $back = rtrim((string) config('brain.slack.frontend_url'), '/');
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');
        $to = fn (string $result, string $extra = ''): RedirectResponse => redirect()->away($back.'/?slack='.$result.'&service=slack'.$extra);

        if ($request->query('error') !== null || $code === '' || $state === '') {
            return $to('denied');
        }

        try {
            $conn = $this->slack->complete($code, $state);
            $verified = $this->slack->verifyState($state);
            $this->audit($verified['tenant'], 'connected', (string) $conn['id'], $verified['user']);

            return $to('connected');
        } catch (SlackException $e) {
            return $to('error', '&reason='.rawurlencode($e->errorCode));
        } catch (\Throwable $e) {
            Log::error('slack.callback_error', ['exception' => $e::class]);

            return $to('error', '&reason=unexpected');
        }
    }

    /** GET slack/channels — public channels. */
    public function channels(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json(['channels' => $this->slack->channels($this->tenantId($request))]));
    }

    /** PUT slack/scope */
    public function chooseScope(Request $request): JsonResponse
    {
        $data = $request->validate([
            'channel_ids' => ['required', 'array', 'min:1', 'max:20'],
            'channel_ids.*' => ['required', 'string', 'regex:/^C[A-Z0-9]{2,30}$/', 'distinct'],
            'days_back' => ['required', 'integer', Rule::in([30, 90, 180, 365])],
        ]);

        return $this->guard(function () use ($request, $data) {
            $tenant = $this->tenantId($request);
            $conn = $this->slack->chooseScope($tenant, $data);
            $this->audit($tenant, 'scope_chosen', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn]);
        });
    }

    /** POST slack/sync — queue a sync; overlap is refused. */
    public function sync(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $tenant = $this->tenantId($request);
            $conn = $this->slack->markQueued($tenant);
            RunSlackSyncJob::dispatch($tenant, $this->actorId($request));
            $this->audit($tenant, 'sync_started', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn], 202);
        });
    }

    /** DELETE slack — forget the link. Imported records stay. */
    public function destroy(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $tenant = $this->tenantId($request);
            $this->slack->disconnect($tenant);
            $this->audit($tenant, 'disconnected', '-', $this->actorId($request));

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
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(), 'tenant_id' => $tenant, 'entity_type' => 'slack_connection',
                'entity_id' => substr($entityId, 0, 36), 'action' => 'slack.'.$action,
                'actor_id' => substr($actor, 0, 36), 'actor_name' => substr($actor, 0, 36), 'changes' => '{}',
                'ip_address' => request()->ip(), 'user_agent' => mb_substr((string) request()->userAgent(), 0, 255), 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('slack.audit_failed', ['exception' => $e::class]);
        }
    }

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (SlackException $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('slack.unexpected', ['exception' => $e::class]);

            return response()->json(['error' => 'slack_error', 'message' => 'The request could not be completed. It was logged for the administrator.'], 500);
        }
    }
}
