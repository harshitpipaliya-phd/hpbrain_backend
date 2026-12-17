<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\RestConnector\RestConnectorService;
use App\Domain\RestConnector\RestRules;
use App\Domain\RestConnector\WebhookReceiver;
use App\Http\Controllers\Controller;
use App\Jobs\RunRestSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Generic REST API connector. No route carries a tenant id: every call uses the VERIFIED
 * token's tenant and every query includes it, so another tenant's connection id is a 404.
 * Secrets are accepted on create/update and never returned; the webhook secret is returned
 * exactly once (create / enable / rotate). The public webhook() action is the only
 * unauthenticated entry point and trusts only the HMAC signature (see WebhookReceiver).
 */
final class RestConnectorController extends Controller
{
    public function __construct(private readonly RestConnectorService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json(['connections' => $this->service->list($this->tenantId($request))]));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->guard(fn () => response()->json(['connection' => $this->service->view($this->service->require($this->tenantId($request), $id))]));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $tenant = $this->tenantId($request);
            $this->service->assertReady();
            $in = $this->validated($request->all(), $tenant, null, null);
            $res = $this->service->create($tenant, $this->actorId($request), $in);
            $this->audit($request, 'create', (string) $res['row']['id'], ['name' => $in['name'], 'auth_type' => $in['auth_type']]);

            return response()->json($this->envelope($res), 201);
        });
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $tenant = $this->tenantId($request);
            $existing = $this->service->require($tenant, $id);
            $in = $this->validated($this->merged($existing, $request->all()), $tenant, $id, $existing);
            $res = $this->service->update($tenant, $id, $in);
            $this->audit($request, 'update', $id, ['fields' => array_values(array_diff(array_keys($request->all()), ['auth_secret']))]);

            return response()->json($this->envelope($res));
        });
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $this->service->delete($this->tenantId($request), $id);
            $this->audit($request, 'delete', $id);

            return response()->json(['deleted' => true]);
        });
    }

    public function test(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $result = $this->service->test($this->tenantId($request), $id);
            $this->audit($request, 'test', $id, ['ok' => $result['ok']]);

            return response()->json($result);
        });
    }

    public function sync(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $tenant = $this->tenantId($request);
            $run = $this->service->queueSync($tenant, $id, $this->actorId($request));
            $this->audit($request, 'sync', $id);
            RunRestSyncJob::dispatch($tenant, $id, (string) $run['id'], $this->actorId($request));

            return response()->json([
                'connection' => $this->service->view($this->service->require($tenant, $id)),
                'run' => ['id' => $run['id']],
            ], 202);
        });
    }

    public function rotateWebhook(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $res = $this->service->rotateWebhook($this->tenantId($request), $id);
            $this->audit($request, 'webhook_rotate', $id);

            return response()->json($this->envelope($res));
        });
    }

    /** POST webhooks/rest/{connectionId} — PUBLIC; authenticated only by the HMAC signature. */
    public function webhook(Request $request, string $connectionId, WebhookReceiver $receiver): JsonResponse
    {
        [$status, $body] = $receiver->handle(
            $connectionId,
            (string) $request->getContent(),
            $request->header('X-EB-Signature'),
            $request->header('X-EB-Timestamp'),
        );

        return response()->json($body, $status);
    }

    // ---- Validation -----------------------------------------------------------

    /**
     * @param  array<string, mixed>  $existing  a stored row
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>  stored values overlaid with the request (a PUT may send only what changed)
     */
    private function merged(array $existing, array $input): array
    {
        $view = $this->service->view($existing);
        $base = [
            'name' => $view['name'], 'base_url' => $existing['base_url'], 'auth_type' => $view['auth_type'], 'auth_header_name' => $view['auth_header_name'],
            'request_path' => $view['request_path'], 'query_params' => (array) $existing['query_params_json'], 'records_path' => $view['records_path'],
            'id_field' => $view['id_field'], 'updated_field' => $view['updated_field'], 'since_param' => $view['since_param'],
            'pagination_type' => $view['pagination_type'], 'pagination_params' => (array) $view['pagination_params'],
            'field_map' => (array) $existing['field_map_json'], 'webhook_enabled' => $view['webhook_enabled'],
        ];

        return array_replace($base, $input);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $existing
     * @return array<string, mixed>
     *
     * @throws ValidationException  per-field messages
     */
    private function validated(array $data, string $tenant, ?string $exceptId, ?array $existing): array
    {
        $str = fn (string $k) => isset($data[$k]) && is_string($data[$k]) ? trim($data[$k]) : (isset($data[$k]) && is_scalar($data[$k]) ? trim((string) $data[$k]) : '');
        $errors = [];

        $name = $str('name');
        if ($name === '' || mb_strlen($name) > 150) {
            $errors['name'][] = 'Enter a name (max 150 characters).';
        } elseif ($this->service->nameTaken($tenant, $name, $exceptId)) {
            $errors['name'][] = 'A REST connection with this name already exists.';
        }

        $baseUrl = $str('base_url');
        if (($e = RestRules::baseUrl($baseUrl)) !== null) {
            $errors['base_url'][] = $e;
        }

        $auth = $str('auth_type') ?: 'none';
        if (! in_array($auth, RestRules::AUTH_TYPES, true)) {
            $errors['auth_type'][] = 'Choose none, bearer, api_key_header or basic.';
            $auth = 'none';
        }

        $secret = is_string($data['auth_secret'] ?? null) ? (string) $data['auth_secret'] : '';
        $header = $str('auth_header_name');

        if ($auth !== 'none' && $secret === '' && empty($existing['auth_secret_encrypted'])) {
            $errors['auth_secret'][] = 'Enter the credential for this authentication type.';
        }

        if (strlen($secret) > 2000 || preg_match('/[\r\n\x00]/', $secret)) {
            $errors['auth_secret'][] = 'The credential must be a single line of at most 2000 characters.';
        }

        if ($auth === 'basic' && $secret !== '' && ! str_contains($secret, ':')) {
            $errors['auth_secret'][] = 'For basic authentication enter username:password.';
        }

        if ($auth === 'api_key_header') {
            if ($header === '') {
                $errors['auth_header_name'][] = 'Enter the header name that carries the API key.';
            } elseif (($e = RestRules::headerName($header)) !== null) {
                $errors['auth_header_name'][] = $e;
            }
        }

        $path = $str('request_path') ?: '/';
        if (($e = RestRules::requestPath($path)) !== null) {
            $errors['request_path'][] = $e;
        }

        $query = is_array($data['query_params'] ?? null) ? $data['query_params'] : [];
        if (($e = RestRules::queryParams($query)) !== null) {
            $errors['query_params'][] = $e;
        }

        $records = $str('records_path');
        if (($e = RestRules::dotPath($records, true)) !== null) {
            $errors['records_path'][] = $e;
        }

        $idField = $str('id_field');
        if (($e = RestRules::dotPath($idField, false)) !== null) {
            $errors['id_field'][] = $e;
        }

        $updated = $str('updated_field');
        if (($e = RestRules::dotPath($updated, true)) !== null) {
            $errors['updated_field'][] = $e;
        }

        $ptype = $str('pagination_type') ?: 'none';
        $pp = [];
        if (! in_array($ptype, RestRules::PAGINATION_TYPES, true)) {
            $errors['pagination_type'][] = 'Choose none, page, offset or cursor.';
            $ptype = 'none';
        } else {
            $r = RestRules::paginationParams($ptype, is_array($data['pagination_params'] ?? null) ? $data['pagination_params'] : []);
            is_string($r) ? $errors['pagination_params'][] = $r : $pp = $r;
        }

        $since = $str('since_param');
        if ($since !== '' && RestRules::paramName($since) !== null) {
            $errors['since_param'][] = 'The "since" parameter name is not valid.';
        } elseif ($since !== '' && $updated === '') {
            $errors['since_param'][] = 'A "since" parameter needs an updated field.';
        }

        $map = is_array($data['field_map'] ?? null) ? $data['field_map'] : [];
        if (($e = RestRules::fieldMap($map)) !== null) {
            $errors['field_map'][] = $e;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'name' => $name, 'base_url' => $this->normaliseUrl($baseUrl), 'auth_type' => $auth, 'auth_secret' => $secret,
            'auth_header_name' => $header, 'request_path' => $path, 'query_params' => $query, 'records_path' => $records,
            'id_field' => $idField, 'updated_field' => $updated, 'since_param' => $since, 'pagination_type' => $ptype,
            'pagination_params' => $pp, 'field_map' => $map, 'webhook_enabled' => filter_var($data['webhook_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    private function normaliseUrl(string $url): string
    {
        $p = RestRules::parseBaseUrl($url);

        return is_array($p) ? 'https://'.$p['host'].($p['port'] !== 443 ? ':'.$p['port'] : '').$p['path'] : $url;
    }

    /** @param array{row: array<string, mixed>, webhook_secret: ?string} $res @return array<string, mixed> */
    private function envelope(array $res): array
    {
        $out = ['connection' => $this->service->view($res['row'])];

        if ($res['webhook_secret'] !== null) {
            // The only time the signing secret is ever returned.
            $out['webhook'] = ['url' => RestConnectorService::webhookUrl((string) $res['row']['id']), 'secret' => $res['webhook_secret'], 'shown_once' => true];
        }

        return $out;
    }

    private function audit(Request $request, string $action, ?string $entityId, array $changes = []): void
    {
        try {
            if (! Schema::hasTable('hpbrain_audit_logs')) {
                return;
            }

            DB::table('hpbrain_audit_logs')->insert([
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(), 'tenant_id' => $this->tenantId($request),
                'entity_type' => 'rest_connection', 'entity_id' => substr($entityId ?? '-', 0, 36),
                'action' => 'rest_connector.'.$action, 'actor_id' => substr($this->actorId($request), 0, 36), 'actor_name' => substr($this->actorId($request), 0, 36),
                'changes' => json_encode(array_diff_key($changes, array_flip(['auth_secret', 'secret', 'password']))),
                'ip_address' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 255), 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('rest_connector.audit_failed', ['exception' => $e::class]);
        }
    }

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (ConnectorException $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('rest_connector.unexpected', ['exception' => $e::class]);

            return response()->json(['error' => 'connector_error', 'message' => 'The request could not be completed. It was logged for the administrator.'], 500);
        }
    }
}
