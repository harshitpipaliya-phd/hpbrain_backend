<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\Storage\StorageConnectorService;
use App\Domain\Storage\StorageRules;
use App\Http\Controllers\Controller;
use App\Jobs\RunStorageSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Storage connectors API (Amazon S3 and Local File System).
 *
 * Tenant ALWAYS comes from the verified JWT via $this->tenantId($request).
 * All routes require permission:settings.manage. S3 secret_access_key is write-only.
 */
final class StorageConnectorController extends Controller
{
    public function __construct(private readonly StorageConnectorService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'service' => ['nullable', 'string', Rule::in(StorageRules::SERVICES)],
        ]);

        return $this->guard(fn () => response()->json([
            'connections' => $this->service->list($this->tenantId($request), $data['service'] ?? null),
        ]));
    }

    public function roots(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json([
            'roots' => $this->service->roots(),
        ]));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->guard(fn () => response()->json([
            'connection' => $this->service->view($this->service->require($this->tenantId($request), $id)),
        ]));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $tenant = $this->tenantId($request);
            $this->service->assertReady();
            $in = $this->validated($request->all(), $tenant, null, null);
            $conn = $this->service->create($tenant, $this->actorId($request), $in);
            $this->audit($request, 'create', (string) $conn['id'], ['service' => $in['service'], 'name' => $in['name']]);

            return response()->json(['connection' => $conn], 201);
        });
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $tenant = $this->tenantId($request);
            $existing = $this->service->require($tenant, $id);
            $in = $this->validated($this->merged($existing, $request->all()), $tenant, $id, $existing);
            $conn = $this->service->update($tenant, $id, $in);
            $this->audit($request, 'update', $id, ['fields' => array_values(array_diff(array_keys($request->all()), ['secret_access_key']))]);

            return response()->json(['connection' => $conn]);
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
            $conn = $this->service->queueSync($tenant, $id);
            $this->audit($request, 'sync', $id);
            RunStorageSyncJob::dispatch($tenant, $id, $this->actorId($request));

            return response()->json(['connection' => $conn], 202);
        });
    }

    // ---- Validation -----------------------------------------------------------

    /**
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function merged(array $existing, array $input): array
    {
        $cfg = (array) ($existing['config_json'] ?? []);
        $base = ['service' => $existing['service'], 'name' => $existing['name']] + $cfg;

        return array_replace($base, $input);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $existing
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validated(array $data, string $tenant, ?string $exceptId, ?array $existing): array
    {
        $str = static fn (string $k): string => isset($data[$k]) && is_scalar($data[$k]) ? trim((string) $data[$k]) : '';
        $errors = [];

        $service = $str('service');
        if ($existing !== null && $service !== '' && $service !== (string) $existing['service']) {
            $errors['service'][] = 'The connector service cannot be changed after creation.';
            $service = (string) $existing['service'];
        } elseif (! in_array($service, StorageRules::SERVICES, true)) {
            $errors['service'][] = 'Service must be s3 or localfs.';
        }

        $name = $str('name');
        if ($name === '' || mb_strlen($name) > 150) {
            $errors['name'][] = 'Enter a name (max 150 characters).';
        } elseif (in_array($service, StorageRules::SERVICES, true) && $this->service->nameTaken($tenant, $service, $name, $exceptId)) {
            $errors['name'][] = 'A storage connection with this name already exists.';
        }

        $out = ['service' => $service, 'name' => $name];

        if ($service === 's3') {
            $bucket = $str('bucket');
            if (($e = StorageRules::bucket($bucket)) !== null) {
                $errors['bucket'][] = $e;
            }

            $region = $str('region');
            if (($e = StorageRules::region($region)) !== null) {
                $errors['region'][] = $e;
            }

            $prefix = is_string($data['prefix'] ?? null) ? (string) $data['prefix'] : '';
            if (($e = StorageRules::prefix($prefix)) !== null) {
                $errors['prefix'][] = $e;
            }

            $endpoint = $str('endpoint');
            if ($endpoint !== '' && ($e = StorageRules::customEndpoint($endpoint)) !== null) {
                $errors['endpoint'][] = $e;
            }

            $accessKey = $str('access_key_id');
            if (($e = StorageRules::accessKeyId($accessKey)) !== null) {
                $errors['access_key_id'][] = $e;
            }

            $secret = is_string($data['secret_access_key'] ?? null) ? (string) $data['secret_access_key'] : '';
            if ($secret === '' && empty($existing['secret_encrypted'])) {
                $errors['secret_access_key'][] = 'Enter the Secret Access Key.';
            } elseif ($secret !== '' && ($e = StorageRules::secretAccessKey($secret)) !== null) {
                $errors['secret_access_key'][] = $e;
            }

            $out += [
                'bucket' => $bucket,
                'region' => $region,
                'prefix' => trim($prefix, '/'),
                'endpoint' => $endpoint,
                'access_key_id' => $accessKey,
                'secret_access_key' => $secret,
            ];
        } elseif ($service === 'localfs') {
            $root = $str('root');
            $allowedNames = array_column($this->service->roots(), 'name');

            if ($root === '' || ! in_array($root, $allowedNames, true)) {
                $errors['root'][] = 'Choose an allowed root directory from the server allow-list.';
            }

            // Reject raw string before trimming so null bytes / control chars / backslashes are never masked.
            $rawSub = is_string($data['subpath'] ?? null) ? $data['subpath'] : '';
            if (($e = StorageRules::subpath($rawSub)) !== null) {
                $errors['subpath'][] = $e;
            }

            $out += [
                'root' => $root,
                'subpath' => trim($rawSub, '/'),
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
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
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(),
                'tenant_id' => $this->tenantId($request),
                'entity_type' => 'storage_connection',
                'entity_id' => substr($entityId ?? '-', 0, 36),
                'action' => 'storage_connector.'.$action,
                'actor_id' => substr($this->actorId($request), 0, 36),
                'actor_name' => substr($this->actorId($request), 0, 36),
                'changes' => json_encode(array_diff_key($changes, array_flip(['secret_access_key', 'secret', 'password']))),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('storage_connector.audit_failed', ['exception' => $e::class]);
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
            Log::error('storage_connector.unexpected', ['exception' => $e::class]);

            return response()->json([
                'error' => 'connector_error',
                'message' => 'The request could not be completed. It was logged for the administrator.',
            ], 500);
        }
    }
}
