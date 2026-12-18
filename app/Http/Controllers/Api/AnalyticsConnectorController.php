<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\AnalyticsConnectors\AnalyticsRules;
use App\Domain\AnalyticsConnectors\AnalyticsService;
use App\Domain\AnalyticsConnectors\PowerBiClient;
use App\Domain\DatabaseConnector\ConnectorException;
use App\Http\Controllers\Controller;
use App\Jobs\RunAnalyticsSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/**
 * Group 6: Analytics Connectors API (Snowflake, Google BigQuery, Power BI, Tableau).
 *
 * Tenant ALWAYS comes from the verified JWT ($this->tenantId($request)).
 * The single public route is `GET analytics-connectors/powerbi/callback`, which trusts only
 * the encrypted, expiring state minted by `powerbiConnect()` and never returns secrets or data.
 */
final class AnalyticsConnectorController extends Controller
{
    public function __construct(private readonly AnalyticsService $service)
    {
    }

    /** GET analytics-connectors/summary — ConnectorHub summary across all 4 analytics services. */
    public function summary(Request $request): JsonResponse
    {
        return $this->guard(fn () => response()->json($this->service->hubSummary($this->tenantId($request))));
    }

    /** GET analytics-connectors/{service} */
    public function index(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $svc = AnalyticsRules::assertService($service);
            $tenant = $this->tenantId($request);
            $payload = ['connections' => $this->service->list($tenant, $svc)];

            if ($svc === 'powerbi') {
                $payload['redirect_uri'] = PowerBiClient::redirectUri();
                $payload['has_ms_settings'] = app(PowerBiClient::class)->hasMsSettings($tenant);
            }

            return response()->json($payload);
        });
    }

    /** POST analytics-connectors/{service} */
    public function store(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $svc = AnalyticsRules::assertService($service);
            $tenant = $this->tenantId($request);
            $this->service->assertReady();
            $in = $this->validated($svc, $request->all(), $tenant, null, null);
            $row = $this->service->create($tenant, $svc, $this->actorId($request), $in);
            $this->audit($request, $svc, 'create', (string) $row['id'], ['name' => $in['name']]);

            return response()->json(['connection' => $this->service->view($row)], 201);
        });
    }

    /** PUT analytics-connectors/{service}/{id} */
    public function update(Request $request, string $service, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $service, $id) {
            $svc = AnalyticsRules::assertService($service);
            $tenant = $this->tenantId($request);
            $existing = $this->service->require($tenant, $svc, $id);
            $in = $this->validated($svc, $this->merged($existing, $request->all()), $tenant, $id, $existing);
            $row = $this->service->update($tenant, $svc, $id, $in);
            $this->audit($request, $svc, 'update', $id, [
                'fields' => array_values(array_diff(array_keys($request->all()), ['secret', 'service_account_json', 'client_secret', 'token_secret'])),
            ]);

            return response()->json(['connection' => $this->service->view($row)]);
        });
    }

    /** DELETE analytics-connectors/{service}/{id} */
    public function destroy(Request $request, string $service, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $service, $id) {
            $svc = AnalyticsRules::assertService($service);
            $this->service->delete($this->tenantId($request), $svc, $id);
            $this->audit($request, $svc, 'delete', $id);

            return response()->json(['deleted' => true]);
        });
    }

    /** POST analytics-connectors/{service}/{id}/test */
    public function test(Request $request, string $service, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $service, $id) {
            $svc = AnalyticsRules::assertService($service);
            $result = $this->service->test($this->tenantId($request), $svc, $id);
            $this->audit($request, $svc, 'test', $id, ['ok' => $result['ok']]);

            return response()->json($result);
        });
    }

    /** GET analytics-connectors/{service}/{id}/discover */
    public function discover(Request $request, string $service, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $service, $id) {
            $svc = AnalyticsRules::assertService($service);
            $filters = [
                'schema' => is_string($request->query('schema')) ? trim((string) $request->query('schema')) : null,
                'dataset' => is_string($request->query('dataset')) ? trim((string) $request->query('dataset')) : null,
                'table' => is_string($request->query('table')) ? trim((string) $request->query('table')) : null,
            ];
            $result = $this->service->discover($this->tenantId($request), $svc, $id, $filters);
            $this->audit($request, $svc, 'discover', $id);

            return response()->json($result);
        });
    }

    /** POST analytics-connectors/{service}/{id}/sync */
    public function sync(Request $request, string $service, string $id): JsonResponse
    {
        return $this->guard(function () use ($request, $service, $id) {
            $svc = AnalyticsRules::assertService($service);
            $tenant = $this->tenantId($request);
            $conn = $this->service->queueSync($tenant, $svc, $id);
            $this->audit($request, $svc, 'sync', $id);
            RunAnalyticsSyncJob::dispatch($tenant, $svc, $id, $this->actorId($request));

            return response()->json(['connection' => $this->service->view($conn)], 202);
        });
    }

    /** POST analytics-connectors/powerbi/connect — start Power BI OAuth flow. */
    public function powerbiConnect(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $res = $this->service->beginPowerBiOAuth(
                $this->tenantId($request),
                $this->actorId($request),
                $request->all(),
            );

            return response()->json($res);
        });
    }

    /** GET analytics-connectors/powerbi/callback — PUBLIC; trusts encrypted expiring state only. */
    public function powerbiCallback(Request $request): RedirectResponse
    {
        $back = rtrim((string) config('brain.analytics.frontend_url'), '/');
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');
        $to = static fn (string $result, string $extra = ''): RedirectResponse => redirect()->away(
            $back.'/?analytics='.$result.'&service=powerbi'.$extra,
        );

        if ($request->query('error') !== null || $code === '' || $state === '') {
            return $to('denied');
        }

        try {
            $verified = $this->service->verifyPowerBiState($state);
            $conn = $this->service->completePowerBiOAuth($code, $state);
            $this->audit($request, 'powerbi', 'connected', (string) $conn['id'], [], $verified['tenant'], $verified['user']);

            return $to('connected');
        } catch (ConnectorException $e) {
            return $to('error', '&reason='.rawurlencode($e->errorCode));
        } catch (\Throwable $e) {
            Log::error('analytics.powerbi_callback_error', ['exception' => $e::class]);

            return $to('error', '&reason=unexpected');
        }
    }

    // ---- Validation ---------------------------------------------------------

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
            'account_or_url' => $existing['account_or_url'],
            'auth_type' => $view['auth_type'],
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

        $secret = $this->extractSecret($data);
        if (preg_match('/[\x00]/', $secret) === 1 || strlen($secret) > 32768) {
            $errors['secret'][] = 'The credential payload is invalid or too large.';
        }

        $cfg = is_array($data['config'] ?? null) ? $data['config'] : [];
        $hasExistingSecret = ! empty($existing['secret_encrypted']);
        $accountOrUrl = $str('account_or_url');
        $authType = $str('auth_type');

        if ($service === 'snowflake') {
            if ($accountOrUrl === '' || preg_match(AnalyticsRules::SNOWFLAKE_ACCOUNT_REGEX, $accountOrUrl) !== 1) {
                $errors['account_or_url'][] = 'Enter a valid Snowflake account identifier (e.g. xy12345.us-east-1 or orgname-acct).';
            }

            $authType = $authType !== '' ? $authType : 'pat';
            if (! in_array($authType, ['pat', 'key_pair'], true)) {
                $errors['auth_type'][] = 'Snowflake auth_type must be pat or key_pair.';
            }

            if ($secret === '' && ! $hasExistingSecret) {
                $errors['secret'][] = 'Enter the Snowflake token or key-pair JSON.';
            } elseif ($secret !== '' && $authType === 'key_pair') {
                $kp = json_decode($secret, true);
                if (! is_array($kp) || empty($kp['user']) || empty($kp['private_key'])) {
                    $errors['secret'][] = 'Key-pair secret must be JSON with user and private_key.';
                }
            }

            foreach (['role' => 'Snowflake read-only role is required.', 'warehouse' => 'Snowflake warehouse is required.'] as $reqKey => $msg) {
                $val = trim((string) ($cfg[$reqKey] ?? ''));
                if ($val === '' || ! AnalyticsRules::validSqlIdentifier($val)) {
                    $errors['config.'.$reqKey][] = $msg;
                } else {
                    $cfg[$reqKey] = $val;
                }
            }

            foreach (['database', 'schema', 'table'] as $optKey) {
                $val = trim((string) ($cfg[$optKey] ?? ''));
                if ($val !== '' && ! AnalyticsRules::validSqlIdentifier($val)) {
                    $errors['config.'.$optKey][] = 'Identifier contains unsupported characters.';
                } elseif ($val !== '') {
                    $cfg[$optKey] = $val;
                }
            }
        } elseif ($service === 'bigquery') {
            $authType = 'service_account';
            if ($secret === '' && ! $hasExistingSecret) {
                $errors['secret'][] = 'Paste the Google Cloud service-account JSON key.';
            } elseif ($secret !== '') {
                try {
                    $sa = AnalyticsRules::parseServiceAccountJson($secret);
                    if ($accountOrUrl === '') {
                        $accountOrUrl = $sa['project_id'];
                    }
                } catch (ConnectorException $e) {
                    $errors['secret'][] = $e->getMessage();
                }
            }

            if ($accountOrUrl === '' || preg_match('/^[a-z0-9][a-z0-9:.-]{1,62}$/i', $accountOrUrl) !== 1) {
                $errors['account_or_url'][] = 'Enter a valid Google Cloud Project ID.';
            }

            foreach (['dataset', 'table'] as $optKey) {
                $val = trim((string) ($cfg[$optKey] ?? ''));
                if ($val !== '' && ! AnalyticsRules::validBigQueryId($val)) {
                    $errors['config.'.$optKey][] = 'Identifier contains unsupported characters.';
                } elseif ($val !== '') {
                    $cfg[$optKey] = $val;
                }
            }
        } elseif ($service === 'powerbi') {
            $authType = 'oauth';
            if ($accountOrUrl === '') {
                $accountOrUrl = AnalyticsRules::POWERBI_API_BASE;
            }
            $dir = trim((string) ($cfg['directory'] ?? ''));
            if ($dir !== '' && ! AnalyticsRules::validDirectory($dir)) {
                $errors['config.directory'][] = 'Directory must be a tenant GUID, domain name, or common/organizations.';
            }
            if (isset($cfg['workspace_ids']) && is_array($cfg['workspace_ids'])) {
                $cfg['workspace_ids'] = array_values(array_slice(array_filter(array_map('strval', $cfg['workspace_ids'])), 0, 20));
            }
        } elseif ($service === 'tableau') {
            $authType = 'pat';
            $parsed = AnalyticsRules::parseTableauServerUrl($accountOrUrl);
            if (is_string($parsed)) {
                $errors['account_or_url'][] = $parsed;
            } else {
                $accountOrUrl = AnalyticsRules::normaliseTableauUrl($accountOrUrl);
            }

            $tokenName = trim((string) ($cfg['token_name'] ?? ''));
            if ($tokenName === '' || mb_strlen($tokenName) > 200) {
                $errors['config.token_name'][] = 'Enter the Tableau Personal Access Token name.';
            } else {
                $cfg['token_name'] = $tokenName;
            }

            $version = trim((string) ($cfg['api_version'] ?? ''));
            if ($version !== '' && ! AnalyticsRules::validTableauApiVersion($version)) {
                $errors['config.api_version'][] = 'API version must look like 3.22.';
            }

            if ($secret === '' && ! $hasExistingSecret) {
                $errors['secret'][] = 'Enter the Tableau Personal Access Token secret.';
            }
        }

        if (($service === 'snowflake' || $service === 'bigquery')) {
            $wm = trim((string) ($cfg['watermark_column'] ?? ''));
            if ($wm !== '' && ! AnalyticsRules::validColumnName($wm)) {
                $errors['config.watermark_column'][] = 'Watermark column name is not valid.';
            }
            if (! empty($cfg['column_map']) && is_array($cfg['column_map'])) {
                if (($mapErr = AnalyticsRules::validateColumnMap($cfg['column_map'])) !== null) {
                    $errors['config.column_map'][] = $mapErr;
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'name' => $name,
            'account_or_url' => $accountOrUrl,
            'auth_type' => $authType,
            'secret' => $secret,
            'config' => $cfg,
        ];
    }

    /** @param array<string, mixed> $data */
    private function extractSecret(array $data): string
    {
        foreach (['secret', 'service_account_json', 'client_secret', 'token_secret'] as $k) {
            if (isset($data[$k]) && is_string($data[$k]) && trim($data[$k]) !== '') {
                return trim($data[$k]);
            }
        }

        return '';
    }

    /** @param array<string, mixed> $changes */
    private function audit(Request $request, string $service, string $action, string $entityId, array $changes = [], ?string $tenantOverride = null, ?string $actorOverride = null): void
    {
        try {
            if (! Schema::hasTable('hpbrain_audit_logs')) {
                return;
            }

            $tenant = $tenantOverride ?? $this->tenantId($request);
            $actor = $actorOverride ?? $this->actorId($request);

            DB::table('hpbrain_audit_logs')->insert([
                'id' => Uuid::uuid4()->toString(),
                'tenant_id' => $tenant,
                'entity_type' => 'analytics_connection',
                'entity_id' => substr($entityId, 0, 36),
                'action' => 'analytics.'.$service.'.'.$action,
                'actor_id' => substr($actor, 0, 36),
                'actor_name' => substr($actor, 0, 36),
                'changes' => json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('analytics.audit_failed', ['exception' => $e::class]);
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
            Log::error('analytics.unexpected', ['exception' => $e::class]);

            return response()->json([
                'error' => 'analytics_error',
                'message' => 'The request could not be completed. It was logged for the administrator.',
            ], 500);
        }
    }
}
