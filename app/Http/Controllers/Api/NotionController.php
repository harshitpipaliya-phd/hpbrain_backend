<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\AtlassianNotion\AtlassianNotionException;
use App\Domain\AtlassianNotion\NotionService;
use App\Http\Controllers\Controller;
use App\Jobs\RunNotionSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Notion connector API (internal integration token -> pages & databases).
 *
 * Tenant id ALWAYS comes from the verified JWT. The integration token is write-only
 * and never returned, logged, or placed in any response.
 */
final class NotionController extends Controller
{
    private const UUID_RULE = ['required', 'string', 'max:36', 'regex:/^[0-9a-fA-F]{8}-?[0-9a-fA-F]{4}-?[0-9a-fA-F]{4}-?[0-9a-fA-F]{4}-?[0-9a-fA-F]{12}$/'];

    public function __construct(private readonly NotionService $notion)
    {
    }

    /** GET notion — setup state and the connection. */
    public function show(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json($this->notion->status($this->tenantId($request))));
    }

    /** PUT notion/credentials — tests and seals the internal integration token (write-only). */
    public function saveCredentials(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'min:10', 'max:500', 'regex:/^\S+$/'],
        ]);

        return $this->guard(function () use ($request, $data) {
            $tenant = $this->tenantId($request);
            $status = $this->notion->saveCredentials($tenant, $data['token'], $this->actorId($request));
            $this->audit($tenant, 'credentials_saved', (string) ($status['connection']['id'] ?? '-'), $this->actorId($request));

            return response()->json($status);
        });
    }

    /** DELETE notion/credentials — clears the sealed integration token. */
    public function clearCredentials(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $tenant = $this->tenantId($request);
            $status = $this->notion->clearCredentials($tenant);
            $this->audit($tenant, 'credentials_cleared', '-', $this->actorId($request));

            return response()->json($status);
        });
    }

    /** GET notion/pages — searches pages and databases shared with the integration. */
    public function pages(Request $request): JsonResponse
    {
        $data = $request->validate([
            'query' => ['nullable', 'string', 'max:200'],
        ]);

        return $this->guard(fn () => response()->json([
            'pages' => $this->notion->pages($this->tenantId($request), trim((string) ($data['query'] ?? ''))),
        ]));
    }

    /** PUT notion/scope — selects up to 20 pages or databases. */
    public function chooseScope(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.id' => self::UUID_RULE,
            'items.*.type' => ['required', 'string', Rule::in(['page', 'database'])],
        ]);

        return $this->guard(function () use ($request, $data) {
            $tenant = $this->tenantId($request);
            $conn = $this->notion->chooseScope($tenant, $data['items']);
            $this->audit($tenant, 'scope_chosen', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn]);
        });
    }

    /** POST notion/sync — queues a Notion sync; overlap is refused. */
    public function sync(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $tenant = $this->tenantId($request);
            $conn = $this->notion->markQueued($tenant);
            RunNotionSyncJob::dispatch($tenant, $this->actorId($request));
            $this->audit($tenant, 'sync_started', (string) $conn['id'], $this->actorId($request));

            return response()->json(['connection' => $conn], 202);
        });
    }

    /** DELETE notion — disconnects Notion and deletes the sealed token and cursor. */
    public function destroy(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $tenant = $this->tenantId($request);
            $this->notion->disconnect($tenant);
            $this->audit($tenant, 'disconnected', '-', $this->actorId($request));

            return response()->json(['disconnected' => true]);
        });
    }

    private function audit(string $tenant, string $action, string $entityId, string $actor): void
    {
        try {
            if (! Schema::hasTable('hpbrain_audit_logs')) {
                return;
            }

            DB::table('hpbrain_audit_logs')->insert([
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(),
                'tenant_id' => $tenant,
                'entity_type' => 'notion_connection',
                'entity_id' => substr($entityId, 0, 36),
                'action' => 'notion.'.$action,
                'actor_id' => substr($actor, 0, 36),
                'actor_name' => substr($actor, 0, 36),
                'changes' => '{}',
                'ip_address' => request()->ip(),
                'user_agent' => mb_substr((string) request()->userAgent(), 0, 255),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('notion.audit_failed', ['exception' => $e::class]);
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
            Log::error('notion.unexpected', ['exception' => $e::class]);

            return response()->json([
                'error' => 'notion_error',
                'message' => 'The request could not be completed. It was logged for the administrator.',
            ], 500);
        }
    }
}
