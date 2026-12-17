<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\EnterpriseSystems\EnterpriseSystemRules;
use App\Domain\EnterpriseSystems\EnterpriseSystemService;
use App\Http\Controllers\Controller;
use App\Jobs\RunEnterpriseSystemSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Enterprise System Connectors API (SAP OData, Odoo JSON-RPC, ServiceNow Table API).
 *
 * Tenant ALWAYS comes from the verified JWT ($this->tenantId($request)). Secrets are
 * write-only, encrypted per tenant, never returned, and never logged.
 */
final class EnterpriseSystemController extends Controller
{
    public function __construct(private readonly EnterpriseSystemService $service)
    {
    }

    /** GET enterprise-systems/{service} */
    public function index(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $svc = EnterpriseSystemRules::assertService($service);

            return response()->json([
                'connections' => $this->service->list($this->tenantId($request), $svc),
            ]);
        });
    }

    /** POST enterprise-systems/{service} */
    public function store(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $svc = EnterpriseSystemRules::assertService($service);
            $tenant = $this->tenantId($request);
            $this->service->assertReady();
            $in = $this->validated($svc, $request->all(), $tenant, null, null);
            $row = $this->service->create($tenant, $svc, $this->actorId($request), $in);
            $this->audit($request, $svc, 'create', (string) $row['id'], ['name' => $in['name'], 'auth_type' => $in['auth_type']]);

            return response()->json(['connection' => $this->service->view($row)], 201);
        });
    }

    /** PUT enterprise-systems/{service}/{id} */
    public function update(Request $request, string $service, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $service, $id) {
            $svc = EnterpriseSystemRules::assertService($service);
            $tenant = $this->tenantId($request);
            $existing = $this->service->require($tenant, $svc, $id);
            $in = $this->validated($svc, $this->merged($existing, $request->all()), $tenant, $id, $existing);
            $row = $this->service->update($tenant, $svc, $id, $in);
            $this->audit($request, $svc, 'update', $id, ['fields' => array_values(array_diff(array_keys($request->all()), ['secret', 'password', 'api_key']))]);

            return response()->json(['connection' => $this->service->view($row)]);
        });
    }

    /** DELETE enterprise-systems/{service}/{id} */
    public function destroy(Request $request, string $service, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $service, $id) {
            $svc = EnterpriseSystemRules::assertService($service);
            $this->service->delete($this->tenantId($request), $svc, $id);
            $this->audit($request, $svc, 'delete', $id);

            return response()->json(['deleted' => true]);
        });
    }

    /** POST enterprise-systems/{service}/{id}/test */
    public function test(Request $request, string $service, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $service, $id) {
            $svc = EnterpriseSystemRules::assertService($service);
            $result = $this->service->test($this->tenantId($request), $svc, $id);
            $this->audit($request, $svc, 'test', $id, ['ok' => $result['ok']]);

            return response()->json($result);
        });
    }

    /** GET enterprise-systems/{service}/{id}/discover */
    public function discover(Request $request, string $service, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $service, $id) {
            $svc = EnterpriseSystemRules::assertService($service);
            $result = $this->service->discover($this->tenantId($request), $svc, $id);
            $this->audit($request, $svc, 'discover', $id);

            return response()->json($result);
        });
    }

    /** POST enterprise-systems/{service}/{id}/sync */
    public function sync(Request $request, string $service, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $service, $id) {
            $svc = EnterpriseSystemRules::assertService($service);
            $tenant = $this->tenantId($request);
            $run = $this->service->queueSync($tenant, $svc, $id, $this->actorId($request));
            $this->audit($request, $svc, 'sync', $id);
            RunEnterpriseSystemSyncJob::dispatch($tenant, $svc, $id, (string) $run['id'], $this->actorId($request));

            return response()->json([
                'connection' => $this->service->view($this->service->require($tenant, $svc, $id)),
                'run' => ['id' => $run['id']],
            ], 202);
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
        $view = $this->service->view($existing);
        $base = [
            'name' => $view['name'],
            'base_url' => $existing['base_url'],
            'auth_type' => $view['auth_type'],
            'auth_header_name' => $view['auth_header_name'],
            'username' => $view['username'],
            'config' => (array) ($existing['config_json'] ?? []),
        ];

        if (isset($input['config']) && is_array($input['config'])) {
            $input['config'] = array_replace($base['config'], $input['config']);
        }

        return array_replace($base, $input);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $existing
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validated(string $service, array $data, string $tenant, ?string $exceptId, ?array $existing): array
    {
        $str = static fn (string $k): string => isset($data[$k]) && is_string($data[$k])
            ? trim($data[$k])
            : (isset($data[$k]) && is_scalar($data[$k]) ? trim((string) $data[$k]) : '');

        $errors = [];

        $name = $str('name');
        if ($name === '' || mb_strlen($name) > 150) {
            $errors['name'][] = 'Enter a name (max 150 characters).';
        } elseif ($this->service->nameTaken($tenant, $service, $name, $exceptId)) {
            $errors['name'][] = 'A connection with this name already exists for this service.';
        }

        $baseUrl = $str('base_url');
        $parsedUrl = EnterpriseSystemRules::parseBaseUrl($baseUrl);
        if (is_string($parsedUrl)) {
            $errors['base_url'][] = $parsedUrl;
        } elseif ($service === 'servicenow' && ($snIssue = EnterpriseSystemRules::serviceNowHostIssue($parsedUrl['host'])) !== null) {
            $errors['base_url'][] = $snIssue;
        }

        $authType = $str('auth_type') ?: match ($service) {
            'odoo' => 'api_key',
            default => 'basic',
        };

        $allowedAuth = match ($service) {
            'sap' => ['basic', 'api_key_header'],
            'odoo' => ['api_key'],
            'servicenow' => ['basic'],
        };

        if (! in_array($authType, $allowedAuth, true)) {
            $errors['auth_type'][] = 'Unsupported authentication type for '.$service.'.';
            $authType = $allowedAuth[0];
        }

        $headerName = $str('auth_header_name');
        if ($authType === 'api_key_header') {
            if ($headerName === '') {
                $errors['auth_header_name'][] = 'Enter the header name that carries the API key.';
            } elseif (($he = EnterpriseSystemRules::headerName($headerName)) !== null) {
                $errors['auth_header_name'][] = $he;
            }
        }

        $username = $str('username');
        if ($authType === 'basic' || $service === 'odoo') {
            if ($username === '' || mb_strlen($username) > 150 || preg_match('/[\r\n\x00]/', $username)) {
                $errors['username'][] = 'Enter a valid username or login.';
            }
        }

        $secret = is_string($data['secret'] ?? null) ? $data['secret'] : '';
        if ($secret === '' && empty($existing['secret_encrypted'])) {
            $errors['secret'][] = 'Enter the password or API key.';
        }
        if (strlen($secret) > 2000 || preg_match('/[\r\n\x00]/', $secret)) {
            $errors['secret'][] = 'The credential must be a single line of at most 2000 characters.';
        }

        $cfg = is_array($data['config'] ?? null) ? $data['config'] : [];
        $cleanCfg = $this->validateServiceConfig($service, $cfg, $errors);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'name' => $name,
            'base_url' => EnterpriseSystemRules::normaliseBaseUrl($baseUrl),
            'auth_type' => $authType,
            'auth_header_name' => $headerName,
            'username' => $username,
            'secret' => $secret,
            'config' => $cleanCfg,
        ];
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, mixed>
     */
    private function validateServiceConfig(string $service, array $cfg, array &$errors): array
    {
        $out = [];

        if ($service === 'sap') {
            $sets = array_values(array_unique(array_filter(array_map('strval', (array) ($cfg['entity_sets'] ?? [])))));
            if (count($sets) > EnterpriseSystemRules::MAX_SELECTIONS) {
                $errors['config.entity_sets'][] = 'Select at most '.EnterpriseSystemRules::MAX_SELECTIONS.' entity sets.';
            }
            foreach ($sets as $es) {
                if (! EnterpriseSystemRules::isValidSapIdentifier($es)) {
                    $errors['config.entity_sets'][] = 'Invalid SAP entity set name: "'.mb_substr($es, 0, 40).'".';
                    break;
                }
            }
            $out['entity_sets'] = $sets;

            $wm = isset($cfg['watermark']) && is_string($cfg['watermark']) ? trim($cfg['watermark']) : '';
            if ($wm !== '') {
                if (! EnterpriseSystemRules::isValidSapIdentifier($wm) || EnterpriseSystemRules::isSensitiveColumn($wm)) {
                    $errors['config.watermark'][] = 'The modified-date property name is not valid.';
                } else {
                    $out['watermark'] = $wm;
                }
            }

            if (isset($cfg['odata_version']) && in_array($cfg['odata_version'], ['v2', 'v4'], true)) {
                $out['odata_version'] = $cfg['odata_version'];
            }
            if (isset($cfg['entity_keys']) && is_array($cfg['entity_keys'])) {
                $out['entity_keys'] = $cfg['entity_keys'];
            }
        } elseif ($service === 'odoo') {
            $db = isset($cfg['database']) && is_string($cfg['database']) ? trim($cfg['database']) : '';
            if ($db === '' || ! preg_match('/^[A-Za-z0-9._\-]{1,128}$/', $db)) {
                $errors['config.database'][] = 'Enter a valid Odoo database name (letters, digits, ".", "_", "-").';
            }
            $out['database'] = $db;

            $models = array_values(array_unique(array_filter(array_map('strval', (array) ($cfg['models'] ?? [])))));
            if (count($models) > EnterpriseSystemRules::MAX_SELECTIONS) {
                $errors['config.models'][] = 'Select at most '.EnterpriseSystemRules::MAX_SELECTIONS.' models.';
            }
            foreach ($models as $m) {
                if (! array_key_exists($m, EnterpriseSystemRules::ODOO_MODELS)) {
                    $errors['config.models'][] = 'Odoo model "'.mb_substr($m, 0, 60).'" is not on the read-only allow-list.';
                    break;
                }
            }
            $out['models'] = $models;
        } elseif ($service === 'servicenow') {
            $tables = array_values(array_unique(array_filter(array_map('strval', (array) ($cfg['tables'] ?? [])))));
            if (count($tables) > EnterpriseSystemRules::MAX_SELECTIONS) {
                $errors['config.tables'][] = 'Select at most '.EnterpriseSystemRules::MAX_SELECTIONS.' tables.';
            }
            foreach ($tables as $t) {
                if (! array_key_exists($t, EnterpriseSystemRules::SERVICENOW_TABLES)) {
                    $errors['config.tables'][] = 'ServiceNow table "'.mb_substr($t, 0, 60).'" is not on the read-only allow-list.';
                    break;
                }
            }
            $out['tables'] = $tables;
        }

        return $out;
    }

    private function audit(Request $request, string $service, string $action, string $entityId, array $changes = []): void
    {
        try {
            if (! Schema::hasTable('hpbrain_audit_logs')) {
                return;
            }

            DB::table('hpbrain_audit_logs')->insert([
                'id' => (string) \Ramsey\Uuid\Uuid::uuid4(),
                'tenant_id' => $this->tenantId($request),
                'entity_type' => 'esys_connection',
                'entity_id' => substr($entityId, 0, 36),
                'action' => 'enterprise_systems.'.$service.'.'.$action,
                'actor_id' => substr($this->actorId($request), 0, 36),
                'actor_name' => substr($this->actorId($request), 0, 36),
                'changes' => json_encode(array_diff_key($changes, array_flip(['secret', 'password', 'api_key']))),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('enterprise_systems.audit_failed', ['exception' => $e::class]);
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
            Log::error('enterprise_systems.unexpected', ['exception' => $e::class]);

            return response()->json([
                'error' => 'connector_error',
                'message' => 'The request could not be completed. It was logged for the administrator.',
            ], 500);
        }
    }
}
