<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\CatalogLineageGithub\CatalogLineageGithubService;
use App\Domain\CatalogLineageGithub\ClgRules;
use App\Domain\CatalogLineageGithub\OpenLineageReceiver;
use App\Domain\DatabaseConnector\ConnectorException;
use App\Http\Controllers\Controller;
use App\Jobs\RunClgSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Catalog, Lineage & GitHub connectors API.
 *
 * Every authenticated route takes the tenant strictly from the verified JWT ($this->tenantId).
 * Secrets are write-only; webhook secrets for OpenLineage are shown once on create / enable / rotate.
 * The public OpenLineage webhook route trusts only the HMAC signature in X-EB-Signature.
 */
final class CatalogLineageGithubController extends Controller
{
    public function __construct(private readonly CatalogLineageGithubService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $service = $request->query('service');
            $group = $request->query('group');

            $filterService = is_string($service) && in_array($service, ClgRules::SERVICES, true) ? $service : null;
            $filterServices = is_string($group) && isset(ClgRules::GROUPS[$group]) ? ClgRules::GROUPS[$group] : null;

            return response()->json([
                'connections' => $this->service->list($this->tenantId($request), $filterService, $filterServices),
            ]);
        });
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
            $res = $this->service->create($tenant, $this->actorId($request), $in);
            $this->audit($request, 'create', (string) $res['row']['id'], ['service' => $in['service'], 'name' => $in['name']]);

            return response()->json($this->envelope($res), 201);
        });
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $tenant = $this->tenantId($request);
            $existing = $this->service->require($tenant, $id);
            $merged = $this->merged($existing, $request->all());
            $in = $this->validated($merged, $tenant, $id, $existing);
            $res = $this->service->update($tenant, $id, $in);
            $this->audit($request, 'update', $id, ['fields' => array_values(array_diff(array_keys($request->all()), ['secret']))]);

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

    public function discover(Request $request, string $id): JsonResponse
    {
        return $this->guard(fn () => response()->json($this->service->discover($this->tenantId($request), $id)));
    }

    public function repos(Request $request, string $id): JsonResponse
    {
        return $this->guard(fn () => response()->json($this->service->discover($this->tenantId($request), $id)));
    }

    public function sync(Request $request, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $tenant = $this->tenantId($request);
            $conn = $this->service->queueSync($tenant, $id);
            $this->audit($request, 'sync', $id);
            RunClgSyncJob::dispatch($tenant, $id, $this->actorId($request));

            return response()->json([
                'connection' => $this->service->view($conn),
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

    /** POST webhooks/openlineage/{connectionId} — PUBLIC; authenticated ONLY by HMAC signature. */
    public function webhook(Request $request, string $connectionId, OpenLineageReceiver $receiver): JsonResponse
    {
        [$status, $body] = $receiver->handle(
            $connectionId,
            (string) $request->getContent(),
            $request->header('X-EB-Signature'),
            $request->header('X-EB-Timestamp'),
        );

        return response()->json($body, $status);
    }

    /**
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function merged(array $existing, array $input): array
    {
        $base = [
            'service' => $existing['service'],
            'name' => $existing['name'],
            'base_url' => $existing['base_url'],
            'config' => is_array($existing['config_json'] ?? null) ? $existing['config_json'] : [],
            'webhook_enabled' => (bool) ($existing['webhook_enabled'] ?? false),
        ];

        return array_replace($base, $input);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $existing
     * @return array<string, mixed>
     */
    private function validated(array $data, string $tenant, ?string $exceptId, ?array $existing): array
    {
        $str = fn (string $k) => isset($data[$k]) && is_string($data[$k]) ? trim($data[$k]) : (isset($data[$k]) && is_scalar($data[$k]) ? trim((string) $data[$k]) : '');
        $errors = [];

        $service = $existing !== null ? (string) $existing['service'] : $str('service');
        if (! in_array($service, ClgRules::SERVICES, true)) {
            $errors['service'][] = 'Choose atlan, openmetadata, dbt, openlineage, or github.';
        }

        $name = $str('name');
        if ($name === '' || mb_strlen($name) > 150) {
            $errors['name'][] = 'Enter a name (max 150 characters).';
        } elseif (in_array($service, ClgRules::SERVICES, true) && $this->service->nameTaken($tenant, $service, $name, $exceptId)) {
            $errors['name'][] = 'A connection with this name already exists for this service.';
        }

        $baseUrl = $str('base_url');
        if (in_array($service, ClgRules::SERVICES, true)) {
            if ($service === ClgRules::SERVICE_ATLAN || $service === ClgRules::SERVICE_OPENMETADATA || $service === ClgRules::SERVICE_DBT) {
                if ($baseUrl === '') {
                    $errors['base_url'][] = 'Enter the HTTPS URL for this service.';
                } elseif (($urlErr = ClgRules::validateBaseUrl($service, $baseUrl)) !== null) {
                    $errors['base_url'][] = $urlErr;
                }
            } elseif ($service === ClgRules::SERVICE_GITHUB && $baseUrl !== '') {
                if (($urlErr = ClgRules::validateBaseUrl($service, $baseUrl)) !== null) {
                    $errors['base_url'][] = $urlErr;
                }
            }
        }

        $secret = is_string($data['secret'] ?? null) ? $data['secret'] : '';
        if ($service !== ClgRules::SERVICE_OPENLINEAGE) {
            if ($secret === '' && empty($existing['secret_encrypted'])) {
                $errors['secret'][] = 'Enter the API token or secret.';
            } elseif ($secret !== '' && ($secErr = ClgRules::validateSecret($secret)) !== null) {
                $errors['secret'][] = $secErr;
            }
        }

        $config = is_array($data['config'] ?? null) ? $data['config'] : [];

        if ($service === ClgRules::SERVICE_GITHUB && isset($config['repos'])) {
            if (! is_array($config['repos'])) {
                $errors['config'][] = 'Repositories must be a list.';
            } else {
                $maxRepos = (int) config('brain.clg_connectors.max_repos', 20);
                if (count($config['repos']) > $maxRepos) {
                    $errors['config'][] = 'Select at most '.$maxRepos.' repositories.';
                }
                foreach ($config['repos'] as $repo) {
                    if (! is_string($repo) || ! ClgRules::validateRepoFullName($repo)) {
                        $errors['config'][] = 'Each repository must be in owner/repo format.';
                        break;
                    }
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'service' => $service,
            'name' => $name,
            'base_url' => $baseUrl === '' ? null : $baseUrl,
            'secret' => $secret,
            'config' => $config,
            'webhook_enabled' => array_key_exists('webhook_enabled', $data) ? ! empty($data['webhook_enabled']) : ($existing === null),
        ];
    }

    /**
     * @param  array{row: array<string, mixed>, webhook_secret: ?string}  $res
     * @return array<string, mixed>
     */
    private function envelope(array $res): array
    {
        $out = ['connection' => $this->service->view($res['row'])];

        if ($res['webhook_secret'] !== null) {
            $out['webhook'] = [
                'url' => CatalogLineageGithubService::webhookUrl((string) $res['row']['id']),
                'secret' => $res['webhook_secret'],
                'shown_once' => true,
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $changes */
    private function audit(Request $request, string $action, string $entityId, array $changes = []): void
    {
        try {
            if (! Schema::hasTable('hpbrain_audit_logs')) {
                return;
            }

            DB::table('hpbrain_audit_logs')->insert([
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(),
                'tenant_id' => $this->tenantId($request),
                'entity_type' => 'clg_connection',
                'entity_id' => substr($entityId, 0, 36),
                'action' => 'clg.'.$action,
                'actor_id' => substr($this->actorId($request), 0, 36),
                'actor_name' => substr($this->actorId($request), 0, 36),
                'changes' => json_encode($changes) ?: '{}',
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('clg.audit_failed', ['exception' => $e::class]);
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
            Log::error('clg.unexpected', ['exception' => $e::class]);

            return response()->json([
                'error' => 'clg_error',
                'message' => 'The request could not be completed. It was logged for the administrator.',
            ], 500);
        }
    }
}
