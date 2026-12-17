<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Crm\CrmException;
use App\Domain\Crm\CrmRules;
use App\Domain\Crm\CrmService;
use App\Http\Controllers\Controller;
use App\Jobs\RunCrmSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/**
 * Group 3: CRM Connectors API (Salesforce, HubSpot, Zoho CRM).
 *
 * Every authenticated route takes the tenant from the VERIFIED token. The one public route is
 * GET crm/callback, which trusts only the encrypted, expiring state minted by connect().
 * Secrets and OAuth tokens are never returned, logged, or placed in URLs.
 */
final class CrmController extends Controller
{
    public function __construct(private readonly CrmService $crm)
    {
    }

    /** GET crm — setup state and per-service connections. */
    public function show(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json($this->crm->status($this->tenantId($request))));
    }

    /** PUT crm/{service}/credentials — save per-tenant OAuth app credentials (secret is write-only). */
    public function saveCredentials(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            CrmRules::assertService($service);

            $rules = [
                'client_id' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._\-]+$/'],
                'client_secret' => ['required', 'string', 'min:8', 'max:255', 'regex:/^\S+$/'],
            ];

            if ($service === 'salesforce') {
                $rules['env'] = ['nullable', 'string', Rule::in(CrmRules::SALESFORCE_ENVS)];
            } elseif ($service === 'zohocrm') {
                $rules['dc'] = ['nullable', 'string', Rule::in(CrmRules::ZOHO_DCS)];
            }

            $data = $request->validate($rules);
            $tenant = $this->tenantId($request);
            $options = array_filter([
                'env' => $data['env'] ?? null,
                'dc' => $data['dc'] ?? null,
            ], fn ($v) => $v !== null);

            $this->crm->saveCredentials($tenant, $service, $data['client_id'], $data['client_secret'], $options, $this->actorId($request));
            $this->audit($tenant, $service, 'credentials_saved', '-', $this->actorId($request));

            return response()->json($this->crm->status($tenant));
        });
    }

    /** DELETE crm/{service}/credentials — remove per-tenant OAuth app credentials. */
    public function clearCredentials(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $tenant = $this->tenantId($request);
            $this->crm->clearCredentials($tenant, $service);
            $this->audit($tenant, $service, 'credentials_cleared', '-', $this->actorId($request));

            return response()->json($this->crm->status($tenant));
        });
    }

    /** POST crm/{service}/connect — start OAuth 2.0 web flow. */
    public function connect(Request $request, string $service): JsonResponse
    {
        return $this->guard(fn () => response()->json([
            'url' => $this->crm->begin($this->tenantId($request), $this->actorId($request), $service),
        ]));
    }

    /** GET crm/callback — public OAuth callback; trusts only encrypted expiring state. */
    public function callback(Request $request): RedirectResponse
    {
        $back = rtrim((string) config('brain.crm.frontend_url'), '/');
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');
        $service = $state !== '' ? $this->crm->stateService($state) : null;

        $to = fn (string $result, string $extra = ''): RedirectResponse => redirect()->away(
            $back.'/?crm='.$result.($service !== null ? '&service='.$service : '').$extra
        );

        if ($request->query('error') !== null || $code === '' || $state === '') {
            return $to('denied');
        }

        try {
            $conn = $this->crm->complete($code, $state);
            $verified = $this->crm->verifyState($state);
            $this->audit($verified['tenant'], $verified['service'], 'connected', (string) $conn['id'], $verified['user']);

            return $to('connected');
        } catch (CrmException $e) {
            return $to('error', '&reason='.rawurlencode($e->errorCode));
        } catch (\Throwable $e) {
            Log::error('crm.callback_error', ['exception' => $e::class]);

            return $to('error', '&reason=unexpected');
        }
    }

    /** PUT crm/{service}/scope — choose safe objects and historical days_back window. */
    public function chooseScope(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            CrmRules::assertService($service);

            $data = $request->validate([
                'objects' => ['required', 'array', 'min:1', 'max:10'],
                'objects.*' => ['required', 'string', Rule::in(CrmRules::allowedObjects($service)), 'distinct'],
                'days_back' => ['required', 'integer', Rule::in(CrmRules::DAYS_BACK)],
            ]);

            $tenant = $this->tenantId($request);
            $conn = $this->crm->chooseScope($tenant, $service, $data);
            $this->audit($tenant, $service, 'scope_chosen', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn]);
        });
    }

    /** POST crm/{service}/sync — queue a sync; overlap is refused with 409 sync_active. */
    public function sync(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $tenant = $this->tenantId($request);
            $conn = $this->crm->markQueued($tenant, $service);
            RunCrmSyncJob::dispatch($tenant, $service, $this->actorId($request));
            $this->audit($tenant, $service, 'sync_started', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn], 202);
        });
    }

    /** DELETE crm/{service} — disconnect CRM and remove tokens; imported records stay. */
    public function destroy(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $tenant = $this->tenantId($request);
            $this->crm->disconnect($tenant, $service);
            $this->audit($tenant, $service, 'disconnected', '-', $this->actorId($request));

            return response()->json(['disconnected' => true]);
        });
    }

    private function audit(string $tenant, string $service, string $action, string $entityId, string $actor = 'oauth'): void
    {
        try {
            if (! Schema::hasTable('hpbrain_audit_logs')) {
                return;
            }

            DB::table('hpbrain_audit_logs')->insert([
                'id' => (string) Uuid::uuid4(),
                'tenant_id' => $tenant,
                'entity_type' => 'crm_connection',
                'entity_id' => substr($entityId, 0, 36),
                'action' => 'crm.'.$service.'.'.$action,
                'actor_id' => substr($actor, 0, 36),
                'actor_name' => substr($actor, 0, 36),
                'changes' => '{}',
                'ip_address' => request()->ip(),
                'user_agent' => mb_substr((string) request()->userAgent(), 0, 255),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('crm.audit_failed', ['exception' => $e::class]);
        }
    }

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (CrmException $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('crm.unexpected', ['exception' => $e::class]);

            return response()->json([
                'error' => 'crm_error',
                'message' => 'The request could not be completed. It was logged for the administrator.',
            ], 500);
        }
    }
}
