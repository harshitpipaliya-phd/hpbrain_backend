<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\HrIdentity\EntraService;
use App\Domain\HrIdentity\HrIdentityException;
use App\Domain\HrIdentity\HrIdentityRules;
use App\Domain\HrIdentity\HrIdentityService;
use App\Http\Controllers\Controller;
use App\Jobs\RunHrIdentitySyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;

/**
 * Group 5: HR & Identity Connectors (Workday, Darwinbox, Okta, Microsoft Entra ID).
 *
 * Every authenticated route takes the tenant from the verified JWT ($this->tenantId($request)).
 * Only GET hr-identity/entra/callback is public (throttle:30,1) and trusts only the
 * encrypted, expiring OAuth state minted by connectEntra(). Secrets are never returned or logged.
 */
final class HrIdentityController extends Controller
{
    public function __construct(
        private readonly HrIdentityService $hr,
        private readonly EntraService $entra,
    ) {
    }

    /** GET hr-identity — connection status for all 4 services. */
    public function show(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json($this->hr->status($this->tenantId($request))));
    }

    /** PUT hr-identity/{service} — save or update configuration and write-only credentials. */
    public function save(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $service = HrIdentityRules::assertService($service);
            $tenant = $this->tenantId($request);
            $actor = $this->actorId($request);
            $data = $this->validateSave($request, $service);
            $conn = $this->hr->configure($tenant, $service, $data, $actor);
            $this->audit($tenant, $service, 'configured', (string) ($conn['id'] ?? '-'), $actor);

            return response()->json([
                'connection' => $conn,
                'state' => $this->hr->status($tenant),
            ]);
        });
    }

    /** DELETE hr-identity/{service} — disconnect and delete sealed credentials. Imported records remain. */
    public function destroy(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $service = HrIdentityRules::assertService($service);
            $tenant = $this->tenantId($request);
            $this->hr->disconnect($tenant, $service);
            $this->audit($tenant, $service, 'disconnected', '-', $this->actorId($request));

            return response()->json(['disconnected' => true]);
        });
    }

    /** POST hr-identity/{service}/test — verify connection and preview safe organizational fields. */
    public function test(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $service = HrIdentityRules::assertService($service);
            $tenant = $this->tenantId($request);
            $result = $this->hr->test($tenant, $service);
            $this->audit($tenant, $service, 'tested', '-', $this->actorId($request));

            return response()->json($result);
        });
    }

    /** POST hr-identity/entra/connect — return Microsoft Entra ID OAuth URL. */
    public function connectEntra(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json([
            'url' => $this->entra->begin($this->tenantId($request), $this->actorId($request)),
        ]));
    }

    /** GET hr-identity/entra/callback — public OAuth callback; redirects to /?hr=connected|denied|error&service=entra. */
    public function entraCallback(Request $request): RedirectResponse
    {
        $back = rtrim((string) config('brain.hr_identity.frontend_url'), '/');
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');
        $to = fn (string $result, string $extra = ''): RedirectResponse => redirect()->away($back.'/?hr='.$result.'&service=entra'.$extra);

        if ($request->query('error') !== null || $code === '' || $state === '') {
            return $to('denied');
        }

        try {
            $verified = $this->entra->verifyState($state);
            $conn = $this->entra->complete($code, $state);
            $this->audit($verified['tenant'], 'entra', 'connected', (string) ($conn['id'] ?? '-'), $verified['user']);

            return $to('connected');
        } catch (HrIdentityException $e) {
            return $to('error', '&reason='.rawurlencode($e->errorCode));
        } catch (\Throwable $e) {
            Log::error('hr_identity.entra_callback_error', ['exception' => $e::class]);

            return $to('error', '&reason=unexpected');
        }
    }

    /** POST hr-identity/{service}/sync — claim atomic lock and queue directory sync. */
    public function sync(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $service = HrIdentityRules::assertService($service);
            $tenant = $this->tenantId($request);
            $actor = $this->actorId($request);
            $conn = $this->hr->markQueued($tenant, $service);
            RunHrIdentitySyncJob::dispatch($tenant, $service, $actor);
            $this->audit($tenant, $service, 'sync_started', (string) ($conn['id'] ?? '-'), $actor);

            return response()->json(['connection' => $conn], 202);
        });
    }

    /** @return array<string, mixed> */
    private function validateSave(Request $request, string $service): array
    {
        return match ($service) {
            'workday' => $request->validate([
                'base_url' => ['required', 'string', 'max:500'],
                'auth_type' => ['required', 'string', 'in:basic,bearer'],
                'username_or_key' => ['nullable', 'string', 'max:255'],
                'username' => ['nullable', 'string', 'max:255'],
                'secret' => ['nullable', 'string', 'max:2000', 'regex:/^[^\r\n\x00]*$/'],
                'field_map' => ['nullable', 'array', 'max:7'],
                'field_map.*' => ['nullable', 'string', 'max:150'],
            ]),
            'darwinbox' => $request->validate([
                'base_url' => ['required', 'string', 'max:500'],
                'api_key' => ['nullable', 'string', 'max:500', 'regex:/^[^\r\n\x00]*$/'],
                'dataset_key' => ['nullable', 'string', 'max:500', 'regex:/^[^\r\n\x00]*$/'],
                'secret' => ['nullable', 'string', 'max:500', 'regex:/^[^\r\n\x00]*$/'],
                'field_map' => ['nullable', 'array', 'max:7'],
                'field_map.*' => ['nullable', 'string', 'max:150'],
            ]),
            'okta' => $request->validate([
                'base_url' => ['required', 'string', 'max:500'],
                'secret' => ['nullable', 'string', 'max:500', 'regex:/^[^\r\n\x00]*$/'],
                'api_token' => ['nullable', 'string', 'max:500', 'regex:/^[^\r\n\x00]*$/'],
                'scope' => ['nullable', 'array'],
                'scope.sync_users' => ['nullable', 'boolean'],
                'scope.sync_groups' => ['nullable', 'boolean'],
            ]),
            'entra' => $request->validate([
                'client_id' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._\-]*$/'],
                'client_secret' => ['nullable', 'string', 'min:8', 'max:255', 'regex:/^\S+$/'],
                'directory' => ['nullable', 'string', 'max:255'],
                'clear_credentials' => ['nullable', 'boolean'],
                'scope' => ['nullable', 'array'],
                'scope.sync_users' => ['nullable', 'boolean'],
                'scope.sync_groups' => ['nullable', 'boolean'],
            ]),
        };
    }

    private function audit(string $tenant, string $service, string $action, string $entityId, string $actor): void
    {
        try {
            if (! Schema::hasTable('hpbrain_audit_logs')) {
                return;
            }

            DB::table('hpbrain_audit_logs')->insert([
                'id' => (string) Uuid::uuid4(),
                'tenant_id' => $tenant,
                'entity_type' => 'hr_connection',
                'entity_id' => substr($entityId, 0, 36),
                'action' => 'hr_identity.'.$service.'.'.$action,
                'actor_id' => substr($actor, 0, 36),
                'actor_name' => substr($actor, 0, 36),
                'changes' => '{}',
                'ip_address' => request()->ip(),
                'user_agent' => mb_substr((string) request()->userAgent(), 0, 255),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('hr_identity.audit_failed', ['exception' => $e::class]);
        }
    }

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (HrIdentityException $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('hr_identity.unexpected', ['exception' => $e::class]);

            return response()->json([
                'error' => 'hr_identity_error',
                'message' => 'The request could not be completed. It was logged for the administrator.',
            ], 500);
        }
    }
}
