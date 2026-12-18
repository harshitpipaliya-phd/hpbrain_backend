<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\ExternalIntelligence\ExternalIntelRules;
use App\Domain\ExternalIntelligence\ExternalIntelService;
use App\Http\Controllers\Controller;
use App\Jobs\RunExternalIntelSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/**
 * External Intelligence Connectors API:
 * gsearch, gnews, worldbank, datagovin, mca (via data.gov.in), rbi, sebi.
 *
 * Tenant ALWAYS comes from the verified JWT ($this->tenantId($request)).
 * API keys are write-only, encrypted at rest, never returned, and never logged.
 */
final class ExternalIntelligenceController extends Controller
{
    public function __construct(private readonly ExternalIntelService $service)
    {
    }

    /** GET external-intel/worldbank/indicators?search= */
    public function indicators(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $search = is_string($request->query('search')) ? $request->query('search') : null;

            return response()->json([
                'indicators' => $this->service->worldBankIndicators($search),
            ]);
        });
    }

    /** GET external-intel/{service} */
    public function show(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $svc = ExternalIntelRules::assertService($service);

            return response()->json($this->service->state($this->tenantId($request), $svc));
        });
    }

    /** PUT external-intel/{service} — save config and/or write-only API key */
    public function upsert(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $svc = ExternalIntelRules::assertService($service);
            $tenant = $this->tenantId($request);
            $this->service->assertReady();

            $currentState = $this->service->state($tenant, $svc);
            $hasExistingKey = (bool) ($currentState['has_api_key'] ?? false);
            $validated = $this->validatePayload($svc, $request->all(), $hasExistingKey);

            $state = $this->service->save($tenant, $svc, $this->actorId($request), $validated);
            $this->audit($request, $svc, 'configured', (string) ($state['connection']['id'] ?? '-'), [
                'has_api_key' => $state['has_api_key'],
            ]);

            return response()->json($state);
        });
    }

    /** DELETE external-intel/{service}/credentials — clear stored API key */
    public function clearCredentials(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $svc = ExternalIntelRules::assertService($service);
            $tenant = $this->tenantId($request);
            $state = $this->service->clearCredentials($tenant, $svc);
            $this->audit($request, $svc, 'credentials_cleared', (string) ($state['connection']['id'] ?? '-'));

            return response()->json($state);
        });
    }

    /** POST external-intel/{service}/sync — manual sync trigger (202) */
    public function sync(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $svc = ExternalIntelRules::assertService($service);
            $tenant = $this->tenantId($request);
            $state = $this->service->queueSync($tenant, $svc);
            $this->audit($request, $svc, 'sync_queued', (string) ($state['connection']['id'] ?? '-'));
            RunExternalIntelSyncJob::dispatch($tenant, $svc, $this->actorId($request));

            return response()->json($this->service->state($tenant, $svc), 202);
        });
    }

    /** DELETE external-intel/{service} — remove connection and credentials */
    public function destroy(Request $request, string $service): JsonResponse
    {
        return $this->guard(function () use ($request, $service) {
            $svc = ExternalIntelRules::assertService($service);
            $tenant = $this->tenantId($request);
            $this->service->delete($tenant, $svc);
            $this->audit($request, $svc, 'deleted', '-');

            return response()->json(['deleted' => true]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{api_key?: string, config: array<string, mixed>}
     *
     * @throws ValidationException
     */
    private function validatePayload(string $svc, array $data, bool $hasExistingKey): array
    {
        $errors = [];
        $rawCfg = is_array($data['config'] ?? null) ? $data['config'] : $data;
        $apiKey = is_string($data['api_key'] ?? null) ? trim($data['api_key']) : '';

        if ($apiKey !== '') {
            if (strlen($apiKey) > 512 || preg_match('/[\r\n\x00]/', $apiKey) === 1) {
                $errors['api_key'][] = 'API key must be a single line of at most 512 characters.';
            }
        } elseif (ExternalIntelRules::requiresApiKey($svc) && ! $hasExistingKey) {
            $errors['api_key'][] = 'Enter the API key for this connector.';
        }

        $config = match ($svc) {
            'gsearch' => $this->validateGsearch($rawCfg, $errors),
            'gnews' => $this->validateGnews($rawCfg, $errors),
            'worldbank' => $this->validateWorldBank($rawCfg, $errors),
            'datagovin', 'mca' => $this->validateDataGovIn($rawCfg, $errors),
            'rbi' => $this->validateRssService($rawCfg, ExternalIntelRules::rbiFeeds(), $errors),
            'sebi' => $this->validateRssService($rawCfg, ExternalIntelRules::sebiFeeds(), $errors),
        };

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $out = ['config' => $config];

        if ($apiKey !== '') {
            $out['api_key'] = $apiKey;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, mixed>
     */
    private function validateGsearch(array $cfg, array &$errors): array
    {
        $cx = is_string($cfg['cx'] ?? null) ? trim($cfg['cx']) : '';

        if (! ExternalIntelRules::validateCxId($cx)) {
            $errors['cx'][] = 'Enter a valid Programmable Search Engine ID (cx).';
        }

        $topics = $this->parseTopics($cfg['topics'] ?? [], true, $errors);

        return ['cx' => $cx, 'topics' => $topics];
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, mixed>
     */
    private function validateGnews(array $cfg, array &$errors): array
    {
        $topics = $this->parseTopics($cfg['topics'] ?? [], true, $errors);
        $hl = is_string($cfg['hl'] ?? null) && preg_match('/^[A-Za-z-]{2,12}$/', trim($cfg['hl'])) === 1 ? trim($cfg['hl']) : 'en-IN';
        $gl = is_string($cfg['gl'] ?? null) && preg_match('/^[A-Z]{2}$/', trim($cfg['gl'])) === 1 ? trim($cfg['gl']) : 'IN';

        return ['topics' => $topics, 'hl' => $hl, 'gl' => $gl];
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, mixed>
     */
    private function validateWorldBank(array $cfg, array &$errors): array
    {
        $rawInd = is_array($cfg['indicators'] ?? null) ? $cfg['indicators'] : [];
        $indicators = [];

        foreach ($rawInd as $ind) {
            if (! is_scalar($ind)) {
                continue;
            }
            $code = trim((string) $ind);
            if ($code === '') {
                continue;
            }
            if (! ExternalIntelRules::validateIndicatorCode($code)) {
                $errors['indicators'][] = 'Indicator code "'.$code.'" is not valid.';
                break;
            }
            $indicators[$code] = $code;
        }

        if ($indicators === [] && ! isset($errors['indicators'])) {
            $errors['indicators'][] = 'Select at least one World Bank indicator.';
        }

        if (count($indicators) > 20) {
            $errors['indicators'][] = 'Select at most 20 indicators.';
        }

        $rawCountries = is_array($cfg['countries'] ?? null) ? $cfg['countries'] : ['IND'];
        $countries = [];

        foreach ($rawCountries as $c) {
            if (! is_scalar($c)) {
                continue;
            }
            $code = strtoupper(trim((string) $c));
            if ($code === '') {
                continue;
            }
            if (! ExternalIntelRules::validateCountryCode($code)) {
                $errors['countries'][] = 'Country code "'.$code.'" is not valid.';
                break;
            }
            $countries[$code] = $code;
        }

        if ($countries === []) {
            $countries = ['IND' => 'IND'];
        }

        $perPage = max(1, min(100, (int) ($cfg['per_page'] ?? 50)));
        $latestYears = max(1, min(20, (int) ($cfg['latest_years'] ?? 5)));
        $maxPages = max(1, min(5, (int) ($cfg['max_pages'] ?? 2)));

        return [
            'indicators' => array_values($indicators),
            'countries' => array_values($countries),
            'per_page' => $perPage,
            'latest_years' => $latestYears,
            'max_pages' => $maxPages,
        ];
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, mixed>
     */
    private function validateDataGovIn(array $cfg, array &$errors): array
    {
        $resourceId = is_string($cfg['resource_id'] ?? null) ? trim($cfg['resource_id']) : '';

        if (! ExternalIntelRules::validateResourceId($resourceId)) {
            $errors['resource_id'][] = 'Enter a valid data.gov.in resource ID (letters, numbers, and hyphens only).';
        }

        $rawFilters = is_array($cfg['filters'] ?? null) ? $cfg['filters'] : [];
        $filters = [];

        foreach ($rawFilters as $k => $v) {
            if (! is_string($k) || ! is_scalar($v)) {
                continue;
            }
            $fk = trim($k);
            $fv = trim((string) $v);
            if ($fk === '' || $fv === '') {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $fk) !== 1 || preg_match('/[\r\n\x00]/', $fv) === 1 || mb_strlen($fv) > 120) {
                $errors['filters'][] = 'Filter keys must be alphanumeric/underscore and values under 120 characters.';
                break;
            }
            $filters[$fk] = $fv;
        }

        if (count($filters) > 10) {
            $errors['filters'][] = 'At most 10 filters may be configured.';
        }

        $topics = $this->parseTopics($cfg['topics'] ?? [], false, $errors);
        $limit = max(1, min(100, (int) ($cfg['limit'] ?? 50)));
        $maxPages = max(1, min(5, (int) ($cfg['max_pages'] ?? 4)));

        return [
            'resource_id' => $resourceId,
            'filters' => $filters,
            'topics' => $topics,
            'limit' => $limit,
            'max_pages' => $maxPages,
        ];
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<string, array{key: string, label: string, url: string}>  $allowedFeeds
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, mixed>
     */
    private function validateRssService(array $cfg, array $allowedFeeds, array &$errors): array
    {
        $rawFeeds = is_array($cfg['feeds'] ?? null) ? $cfg['feeds'] : [];
        $feeds = [];

        foreach ($rawFeeds as $k) {
            if (! is_scalar($k)) {
                continue;
            }
            $key = trim((string) $k);
            if ($key === '') {
                continue;
            }
            if (! isset($allowedFeeds[$key])) {
                $errors['feeds'][] = 'Feed "'.$key.'" is not on the official allowlist.';
                break;
            }
            $feeds[$key] = $key;
        }

        if ($feeds === [] && ! isset($errors['feeds'])) {
            $errors['feeds'][] = 'Select at least one official RSS feed.';
        }

        $topics = $this->parseTopics($cfg['topics'] ?? [], false, $errors);

        return ['feeds' => array_values($feeds), 'topics' => $topics];
    }

    /**
     * @param  mixed  $raw
     * @param  array<string, array<int, string>>  $errors
     * @return array<int, string>
     */
    private function parseTopics(mixed $raw, bool $required, array &$errors): array
    {
        try {
            $topics = ExternalIntelRules::normalizeTopics($raw);
        } catch (ConnectorException $e) {
            $errors['topics'][] = $e->getMessage();

            return [];
        }

        if ($required && $topics === []) {
            $errors['topics'][] = 'Add at least one watch topic (max 20).';
        }

        return $topics;
    }

    /** @param array<string, mixed> $changes */
    private function audit(Request $request, string $service, string $action, string $entityId, array $changes = []): void
    {
        try {
            if (! Schema::hasTable('hpbrain_audit_logs')) {
                return;
            }

            DB::table('hpbrain_audit_logs')->insert([
                'id' => Uuid::uuid4()->toString(),
                'tenant_id' => $this->tenantId($request),
                'entity_type' => 'ext_connection',
                'entity_id' => substr($entityId, 0, 36),
                'action' => 'external_intel.'.$service.'.'.$action,
                'actor_id' => substr($this->actorId($request), 0, 36),
                'actor_name' => substr($this->actorId($request), 0, 36),
                'changes' => json_encode(array_diff_key($changes, array_flip(['api_key', 'secret', 'password']))),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('external_intel.audit_failed', ['exception' => $e::class]);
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
            Log::error('external_intel.unexpected', ['exception' => $e::class]);

            return response()->json([
                'error' => 'connector_error',
                'message' => 'The request could not be completed. It was logged for the administrator.',
            ], 500);
        }
    }
}
