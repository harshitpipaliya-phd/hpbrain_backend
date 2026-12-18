<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Microsoft\MicrosoftException;
use App\Domain\Microsoft\MicrosoftGraphClient;
use App\Domain\Microsoft\MicrosoftService;
use App\Http\Controllers\Controller;
use App\Jobs\RunMicrosoftSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Microsoft 365 connectors API (SharePoint, Outlook, OneDrive, Teams).
 *
 * Every authenticated route takes the tenant from the VERIFIED token. The one
 * public route is the OAuth callback, which Microsoft's redirect reaches without
 * an Authorization header; it trusts nothing but the encrypted, expiring state
 * minted by begin() for a logged-in admin, and it never returns data — only a
 * redirect back to the app. Tokens are never returned, logged or placed in a URL.
 */
final class MicrosoftController extends Controller
{
    /** Graph ids: site (host,guid,guid), drive (b!...), item and mail-folder ids. Mirrors MicrosoftGraphClient::safeId. */
    private const ID_RULE = ['string', 'max:256', 'regex:/^[A-Za-z0-9,._!$=-]+$/'];

    /** Teams ids additionally contain ':' and '@' (channel ids look like 19:...@thread.tacv2). Mirrors MicrosoftGraphClient::teamsId. */
    private const TEAMS_ID_RULE = ['string', 'max:256', 'regex:/^[A-Za-z0-9,._!$=:@-]+$/'];

    public function __construct(private readonly MicrosoftService $microsoft)
    {
    }

    /** GET microsoft — setup state and both connections. */
    public function show(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json($this->microsoft->status($this->tenantId($request))));
    }

    /** PUT microsoft/credentials — the organization's Entra ID app. The secret is write-only. */
    public function saveCredentials(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._\-]+$/'],
            'client_secret' => ['required', 'string', 'min:8', 'max:255', 'regex:/^\S+$/'],
            'directory' => ['nullable', 'string', 'max:253', function (string $attr, mixed $value, \Closure $fail): void {
                if (is_string($value) && $value !== '' && ! MicrosoftGraphClient::validDirectory($value)) {
                    $fail('The directory must be a tenant id (GUID), a domain name, or common, organizations or consumers.');
                }
            }],
        ]);

        return $this->guard(function () use ($request, $data) {
            $tenant = $this->tenantId($request);
            $this->microsoft->saveCredentials($tenant, $data['client_id'], $data['client_secret'], $data['directory'] ?? null, $this->actorId($request));
            $this->audit($tenant, 'credentials_saved', '-', $this->actorId($request));

            return response()->json($this->microsoft->status($tenant));
        });
    }

    /** DELETE microsoft/credentials — forget the saved Entra app. */
    public function clearCredentials(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $tenant = $this->tenantId($request);
            $this->microsoft->clearCredentials($tenant);
            $this->audit($tenant, 'credentials_cleared', '-', $this->actorId($request));

            return response()->json($this->microsoft->status($tenant));
        });
    }

    /** POST microsoft/{service}/connect — the Microsoft sign-in address for this admin. */
    public function connect(Request $request, string $service): JsonResponse
    {
        return $this->guard(fn () => response()->json([
            'url' => $this->microsoft->begin($this->tenantId($request), $this->actorId($request), $service),
        ]));
    }

    /** GET microsoft/callback — public; Microsoft redirects the browser here. */
    public function callback(Request $request): RedirectResponse
    {
        $back = rtrim((string) config('brain.microsoft.frontend_url'), '/');
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');
        $service = $state !== '' ? $this->microsoft->stateService($state) : null;

        $to = fn (string $result, string $extra = ''): RedirectResponse => redirect()->away(
            $back.'/?microsoft='.$result.($service !== null ? '&service='.$service : '').$extra
        );

        if ($request->query('error') !== null || $code === '' || $state === '') {
            return $to('denied');
        }

        try {
            $conn = $this->microsoft->complete($code, $state);
            $verified = $this->microsoft->verifyState($state);
            $this->audit($verified['tenant'], 'connected', (string) $conn['id'], $verified['user']);

            return $to('connected');
        } catch (MicrosoftException $e) {
            return $to('error', '&reason='.rawurlencode($e->errorCode));
        } catch (\Throwable $e) {
            Log::error('microsoft.callback_error', ['exception' => $e::class]);

            return $to('error', '&reason=unexpected');
        }
    }

    /** GET microsoft/sharepoint/sites?search= */
    public function sites(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['required', 'string', 'min:2', 'max:100']]);

        return $this->guard(fn () => response()->json(['sites' => $this->microsoft->sites($this->tenantId($request), trim($data['search']))]));
    }

    /** GET microsoft/sharepoint/sites/{siteId}/drives */
    public function drives(Request $request, string $siteId): JsonResponse
    {
        return $this->guard(fn () => response()->json(['drives' => $this->microsoft->drives($this->tenantId($request), $siteId)]));
    }

    /** GET microsoft/sharepoint/drives/{driveId}/folders?parent= — folders only. */
    public function folders(Request $request, string $driveId): JsonResponse
    {
        $data = $request->validate(['parent' => ['nullable', 'string', 'max:256', 'regex:/^[A-Za-z0-9,._!$=-]+$/']]);

        return $this->guard(function () use ($request, $driveId, $data) {
            $parent = (string) ($data['parent'] ?? 'root');

            return response()->json(['parent' => $parent, 'folders' => $this->microsoft->folders($this->tenantId($request), $driveId, $parent)]);
        });
    }

    /** PUT microsoft/sharepoint/scope */
    public function chooseSharePointScope(Request $request): JsonResponse
    {
        $data = $request->validate([
            'site_id' => ['required', ...self::ID_RULE],
            'site_name' => ['required', 'string', 'max:255'],
            'drive_id' => ['required', ...self::ID_RULE],
            'drive_name' => ['required', 'string', 'max:255'],
            'folder_id' => ['nullable', ...self::ID_RULE],
            'folder_name' => ['nullable', 'string', 'max:255'],
            'folder_path' => ['nullable', 'string', 'max:1024'],   // accepted for the UI's convenience; the saved path is read from Graph
        ]);

        return $this->guard(function () use ($request, $data) {
            $conn = $this->microsoft->chooseSharePointScope($this->tenantId($request), $data);
            $this->audit($this->tenantId($request), 'scope_chosen', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn]);
        });
    }

    /** GET microsoft/outlook/folders */
    public function mailFolders(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json(['folders' => $this->microsoft->mailFolders($this->tenantId($request))]));
    }

    /** PUT microsoft/outlook/scope */
    public function chooseOutlookScope(Request $request): JsonResponse
    {
        $data = $request->validate([
            'folder_ids' => ['required', 'array', 'min:1', 'max:10'],
            'folder_ids.*' => ['required', ...self::ID_RULE, 'distinct'],
            'include_calendar' => ['required', 'boolean'],
            'days_back' => ['required', 'integer', Rule::in([30, 90, 180, 365])],
        ]);

        return $this->guard(function () use ($request, $data) {
            $conn = $this->microsoft->chooseOutlookScope($this->tenantId($request), $data);
            $this->audit($this->tenantId($request), 'scope_chosen', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn]);
        });
    }

    /** GET microsoft/onedrive/folders?parent= — folders of the signed-in user's own drive. */
    public function oneDriveFolders(Request $request): JsonResponse
    {
        $data = $request->validate(['parent' => ['nullable', ...self::ID_RULE]]);

        return $this->guard(function () use ($request, $data) {
            $parent = (string) ($data['parent'] ?? 'root');

            return response()->json(['parent' => $parent] + $this->microsoft->oneDriveFolders($this->tenantId($request), $parent));
        });
    }

    /** PUT microsoft/onedrive/scope — whole drive (no folder) or one folder; the drive is always the user's own. */
    public function chooseOneDriveScope(Request $request): JsonResponse
    {
        $data = $request->validate([
            'folder_id' => ['nullable', ...self::ID_RULE],
            'folder_name' => ['nullable', 'string', 'max:255'],
            'folder_path' => ['nullable', 'string', 'max:1024'],   // accepted for the UI's convenience; the saved name and path come from Graph
        ]);

        return $this->guard(function () use ($request, $data) {
            $conn = $this->microsoft->chooseOneDriveScope($this->tenantId($request), $data);
            $this->audit($this->tenantId($request), 'scope_chosen', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn]);
        });
    }

    /** GET microsoft/teams/channels — channels of the teams the signed-in user belongs to. */
    public function teamsChannels(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json(['channels' => $this->microsoft->teamsChannels($this->tenantId($request))]));
    }

    /** PUT microsoft/teams/scope */
    public function chooseTeamsScope(Request $request): JsonResponse
    {
        $data = $request->validate([
            'channels' => ['required', 'array', 'min:1', 'max:10'],
            'channels.*.team_id' => ['required', ...self::TEAMS_ID_RULE],
            'channels.*.channel_id' => ['required', ...self::TEAMS_ID_RULE],
            'days_back' => ['required', 'integer', Rule::in([30, 90, 180, 365])],
        ]);

        return $this->guard(function () use ($request, $data) {
            $conn = $this->microsoft->chooseTeamsScope($this->tenantId($request), $data);
            $this->audit($this->tenantId($request), 'scope_chosen', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn]);
        });
    }

    /** POST microsoft/{service}/sync — queue a sync; overlap is refused. */
    public function sync(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $tenant = $this->tenantId($request);
            $conn = $this->microsoft->markQueued($tenant, $service);
            RunMicrosoftSyncJob::dispatch($tenant, $service, $this->actorId($request));
            $this->audit($tenant, 'sync_started', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn], 202);
        });
    }

    /** DELETE microsoft/{service} — forget the link. Imported records stay. */
    public function destroy(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $this->microsoft->disconnect($this->tenantId($request), $service);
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
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(), 'tenant_id' => $tenant, 'entity_type' => 'microsoft_connection',
                'entity_id' => substr($entityId, 0, 36), 'action' => 'microsoft.'.$action,
                'actor_id' => substr($actor, 0, 36), 'actor_name' => substr($actor, 0, 36), 'changes' => '{}',
                'ip_address' => request()->ip(), 'user_agent' => mb_substr((string) request()->userAgent(), 0, 255), 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('microsoft.audit_failed', ['exception' => $e::class]);
        }
    }

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (MicrosoftException $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('microsoft.unexpected', ['exception' => $e::class]);

            return response()->json(['error' => 'microsoft_error', 'message' => 'The request could not be completed. It was logged for the administrator.'], 500);
        }
    }
}
