<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\GoogleDrive\DriveException;
use App\Domain\GoogleDrive\DriveService;
use App\Http\Controllers\Controller;
use App\Jobs\RunDriveSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Google Drive connector API.
 *
 * Every authenticated route takes the tenant from the VERIFIED token. The one
 * public route is the OAuth callback, which Google's redirect reaches without
 * an Authorization header; it trusts nothing but the signed, expiring state
 * minted by begin() for a logged-in admin, and it never returns data — only a
 * redirect back to the app.
 *
 * Tokens are never returned, logged or placed in a URL we create.
 */
final class GoogleDriveController extends Controller
{
    public function __construct(private readonly DriveService $drive)
    {
    }

    /** GET google-drive — setup state and the current link, if any. */
    public function show(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json($this->drive->status($this->tenantId($request))));
    }

    /** PUT google-drive/credentials — the organization's Google OAuth client. The secret is write-only. */
    public function saveCredentials(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._\-]+$/'],
            'client_secret' => ['required', 'string', 'min:8', 'max:255', 'regex:/^\S+$/'],
        ]);

        return $this->guard(function () use ($request, $data) {
            $tenant = $this->tenantId($request);
            $this->drive->saveCredentials($tenant, $data['client_id'], $data['client_secret'], $this->actorId($request));
            $this->audit($tenant, 'credentials_saved', '-', $this->actorId($request));

            return response()->json($this->drive->status($tenant));
        });
    }

    /** DELETE google-drive/credentials — forget the saved Google OAuth client. */
    public function clearCredentials(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $tenant = $this->tenantId($request);
            $this->drive->clearCredentials($tenant);
            $this->audit($tenant, 'credentials_cleared', '-', $this->actorId($request));

            return response()->json($this->drive->status($tenant));
        });
    }

    /** POST google-drive/connect — the Google sign-in address for this admin. */
    public function connect(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json([
            'auth_url' => $this->drive->begin($this->tenantId($request), $this->actorId($request)),
        ]));
    }

    /** GET google-drive/callback — public; Google redirects the browser here. */
    public function callback(Request $request): RedirectResponse
    {
        $back = rtrim((string) config('brain.google_drive.frontend_url'), '/');
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');

        if ($request->query('error') !== null || $code === '' || $state === '') {
            return redirect()->away($back.'/?drive=denied');
        }

        try {
            $conn = $this->drive->complete($code, $state);
            $this->audit($this->drive->verifyState($state)['tenant'], 'connected', (string) $conn['id']);

            return redirect()->away($back.'/?drive=connected');
        } catch (DriveException $e) {
            return redirect()->away($back.'/?drive=error&reason='.rawurlencode($e->errorCode));
        } catch (\Throwable $e) {
            Log::error('google_drive.callback_error', ['exception' => $e::class]);

            return redirect()->away($back.'/?drive=error&reason=unexpected');
        }
    }

    /** GET google-drive/folders?parent= — sub-folders to choose from. */
    public function folders(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $parent = (string) $request->query('parent', 'root');

            return response()->json(['parent' => $parent, 'folders' => $this->drive->folders($this->tenantId($request), $parent)]);
        });
    }

    /** PUT google-drive/folder — choose the one folder to read. */
    public function chooseFolder(Request $request): JsonResponse
    {
        $data = $request->validate(['folder_id' => ['required', 'string', 'max:128']]);

        return $this->guard(function () use ($request, $data) {
            $conn = $this->drive->chooseFolder($this->tenantId($request), $data['folder_id']);
            $this->audit($this->tenantId($request), 'folder_chosen', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn]);
        });
    }

    /** POST google-drive/sync — queue a sync; overlap is refused. */
    public function sync(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $tenant = $this->tenantId($request);
            $conn = $this->drive->markQueued($tenant);
            RunDriveSyncJob::dispatch($tenant, $this->actorId($request));
            $this->audit($tenant, 'sync_started', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn], 202);
        });
    }

    /** DELETE google-drive — revoke and forget the link. Imported records stay. */
    public function destroy(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $this->drive->disconnect($this->tenantId($request));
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
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(), 'tenant_id' => $tenant, 'entity_type' => 'drive_connection',
                'entity_id' => substr($entityId, 0, 36), 'action' => 'google_drive.'.$action,
                'actor_id' => substr($actor, 0, 36), 'actor_name' => substr($actor, 0, 36), 'changes' => '{}',
                'ip_address' => request()->ip(), 'user_agent' => mb_substr((string) request()->userAgent(), 0, 255), 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('google_drive.audit_failed', ['exception' => $e::class]);
        }
    }

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (DriveException $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('google_drive.unexpected', ['exception' => $e::class]);

            return response()->json(['error' => 'drive_error', 'message' => 'The request could not be completed. It was logged for the administrator.'], 500);
        }
    }
}
