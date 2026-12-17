<?php

declare(strict_types=1);

namespace App\Domain\Crm;

use App\Domain\DatabaseConnector\NetworkGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * SSRF-hardened, read-only OAuth2 + API client for Salesforce, HubSpot, and Zoho CRM.
 *
 * Security invariants:
 *  - HTTPS only, no userinfo, no redirects followed (3xx rejected).
 *  - Auth/token hosts are strictly derived from validated enum options (Salesforce login|test,
 *    HubSpot fixed constants, Zoho DC com|in|eu|com.au|jp|ca|sa).
 *  - API hosts (Salesforce `instance_url`, Zoho `api_domain`, HubSpot `api.hubapi.com`) are
 *    validated against strict vendor domain rules AND resolved/pinned via NetworkGuard (CURLOPT_RESOLVE).
 *  - Tokens travel in Authorization headers only (never in URLs, logs, or exceptions).
 *  - 429/503 responses retry up to MAX_RETRIES using an injectable sleeper.
 */
class CrmClient
{
    public const MAX_RETRIES = 3;

    public const MAX_WAIT_EACH = 60;

    public const MAX_WAIT_TOTAL = 120;

    public const MAX_RESPONSE_BYTES = 5 * 1024 * 1024;

    private string $service = 'salesforce';

    private ?string $clientId = null;

    private ?string $clientSecret = null;

    /** @var array<string, mixed> */
    private array $options = [];

    private ?\Closure $sleeper = null;

    // Session (per run)
    private ?string $access = null;

    private ?string $refresh = null;

    private ?int $expiresAt = null;

    private ?string $instanceUrl = null;

    private ?\Closure $onRotate = null;

    public function __construct(private readonly NetworkGuard $guard)
    {
    }

    /** @param array<string, mixed> $options */
    public function withConfig(string $service, ?string $clientId, ?string $clientSecret, array $options = []): static
    {
        CrmRules::assertService($service);
        $c = clone $this;
        $c->service = $service;
        $c->clientId = $clientId;
        $c->clientSecret = $clientSecret;
        $c->options = $options;

        return $c;
    }

    /** @param \Closure(int): void $sleeper */
    public function withSleeper(\Closure $sleeper): static
    {
        $c = clone $this;
        $c->sleeper = $sleeper;

        return $c;
    }

    /** @param (\Closure(string, ?string, ?int): void)|null $onRotate */
    public function withSession(string $access, ?string $refresh, ?int $expiresAt, ?string $instanceUrl, ?\Closure $onRotate = null): static
    {
        $c = clone $this;
        $c->access = $access;
        $c->refresh = $refresh !== null && $refresh !== '' ? $refresh : null;
        $c->expiresAt = $expiresAt;
        $c->instanceUrl = $instanceUrl !== null && $instanceUrl !== '' ? rtrim($instanceUrl, '/') : null;
        $c->onRotate = $onRotate;

        return $c;
    }

    public function configured(): bool
    {
        return (string) $this->clientId !== '' && (string) $this->clientSecret !== '';
    }

    /** Must match byte-for-byte between authorize and token exchange. */
    public static function redirectUri(): string
    {
        return (string) (config('brain.crm.redirect_uri') ?: url('/api/v1/crm/callback'));
    }

    public function authUrl(string $state): string
    {
        $this->requireConfigured();

        return match ($this->service) {
            'salesforce' => 'https://'.CrmRules::salesforceAuthHost($this->sfEnv()).'/services/oauth2/authorize?'.http_build_query([
                'response_type' => 'code',
                'client_id' => $this->clientId,
                'redirect_uri' => self::redirectUri(),
                'scope' => 'api refresh_token',
                'state' => $state,
            ]),
            'hubspot' => 'https://app.hubspot.com/oauth/authorize?'.http_build_query([
                'client_id' => $this->clientId,
                'redirect_uri' => self::redirectUri(),
                'scope' => 'crm.objects.companies.read crm.objects.contacts.read crm.objects.deals.read tickets',
                'state' => $state,
            ]),
            'zohocrm' => 'https://'.CrmRules::zohoAuthHost($this->zohoDc()).'/oauth/v2/auth?'.http_build_query([
                'response_type' => 'code',
                'client_id' => $this->clientId,
                'redirect_uri' => self::redirectUri(),
                'scope' => 'ZohoCRM.modules.READ',
                'access_type' => 'offline',
                'prompt' => 'consent',
                'state' => $state,
            ]),
        };
    }

    /**
     * Exchanges an authorization code for tokens and validates the returned API instance URL.
     *
     * @return array{access_token: string, refresh_token: ?string, expires_in: ?int, instance_url: string, account_name: string}
     */
    public function exchangeCode(string $code): array
    {
        $this->requireConfigured();

        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => (string) $this->clientId,
            'client_secret' => (string) $this->clientSecret,
            'redirect_uri' => self::redirectUri(),
        ];

        $body = $this->tokenRequest($form, true);

        $instanceRaw = match ($this->service) {
            'salesforce' => (string) ($body['instance_url'] ?? ''),
            'hubspot' => 'https://api.hubapi.com',
            'zohocrm' => is_string($body['api_domain'] ?? null) && $body['api_domain'] !== ''
                ? (string) $body['api_domain']
                : 'https://'.CrmRules::zohoApiHost($this->zohoDc()),
        };

        if ($instanceRaw === '') {
            throw new CrmException('invalid_instance_url', 'The CRM did not return a valid instance URL.', 502);
        }

        $validated = CrmRules::validateInstanceUrl($this->service, $instanceRaw, $this->guard);

        $accountName = match ($this->service) {
            'salesforce' => $validated['host'],
            'hubspot' => 'HubSpot',
            'zohocrm' => 'Zoho CRM ('.strtoupper($this->zohoDc()).')',
        };

        return [
            'access_token' => (string) $body['access_token'],
            'refresh_token' => is_string($body['refresh_token'] ?? null) && $body['refresh_token'] !== '' ? $body['refresh_token'] : null,
            'expires_in' => isset($body['expires_in']) ? (int) $body['expires_in'] : null,
            'instance_url' => $validated['url'],
            'account_name' => $accountName,
        ];
    }

    /** Best-effort token revocation on disconnect; never throws. */
    public function revoke(string $token): void
    {
        if ($token === '' || ! $this->configured() || $this->service === 'hubspot') {
            return;
        }

        $url = match ($this->service) {
            'salesforce' => 'https://'.CrmRules::salesforceAuthHost($this->sfEnv()).'/services/oauth2/revoke',
            'zohocrm' => 'https://'.CrmRules::zohoAuthHost($this->zohoDc()).'/oauth/v2/token/revoke',
            default => '',
        };

        if ($url === '') {
            return;
        }

        try {
            $host = (string) parse_url($url, PHP_URL_HOST);
            $ip = $this->guard->assertAllowed($host, 443);
            Http::withOptions($this->httpOptions($host, $ip))
                ->timeout(10)->connectTimeout(5)->withoutRedirecting()
                ->asForm()->post($url, ['token' => $token]);
        } catch (\Throwable) {
            // best effort only
        }
    }

    // ---- Read-only CRM API queries ------------------------------------------

    /**
     * Salesforce SOQL query (first page via $soql, subsequent pages via validated $nextUrl).
     *
     * @return array{records: array<int, array<string, mixed>>, next_url: ?string}
     */
    public function salesforceQuery(string $soql, ?string $nextUrl = null): array
    {
        $base = $this->requireInstanceUrl();
        $version = (string) config('brain.crm.salesforce_api_version', 'v60.0');

        if ($nextUrl !== null) {
            $target = CrmRules::validateSalesforceNextUrl($nextUrl, $base);
            $res = $this->apiCall('GET', $target);
        } else {
            $target = $base.'/services/data/'.$version.'/query?'.http_build_query(['q' => $soql], '', '&', PHP_QUERY_RFC3986);
            $res = $this->apiCall('GET', $target);
        }

        $body = $res['data'];
        $records = array_values(array_filter((array) ($body['records'] ?? []), 'is_array'));
        $next = ! empty($body['done']) ? null : (is_string($body['nextRecordsUrl'] ?? null) && $body['nextRecordsUrl'] !== '' ? $body['nextRecordsUrl'] : null);

        if ($next !== null) {
            CrmRules::validateSalesforceNextUrl($next, $base);
        }

        return ['records' => $records, 'next_url' => $next];
    }

    /**
     * HubSpot CRM v3 object search ordered by hs_lastmodifieddate ascending.
     *
     * @param  array<int, string>  $properties
     * @return array{results: array<int, array<string, mixed>>, after: ?string}
     */
    public function hubspotSearch(string $objectType, array $properties, string $sinceEpochMs, ?string $after = null): array
    {
        if (! in_array($objectType, CrmRules::OBJECTS['hubspot'], true)) {
            throw new CrmException('bad_scope', 'Unsupported HubSpot object.', 422);
        }

        $payload = [
            'filterGroups' => [[
                'filters' => [[
                    'propertyName' => 'hs_lastmodifieddate',
                    'operator' => 'GTE',
                    'value' => $sinceEpochMs,
                ]],
            ]],
            'sorts' => [['propertyName' => 'hs_lastmodifieddate', 'direction' => 'ASCENDING']],
            'properties' => $properties,
            'limit' => 100,
        ];

        if ($after !== null && $after !== '') {
            $payload['after'] = $after;
        }

        $res = $this->apiCall('POST', 'https://api.hubapi.com/crm/v3/objects/'.$objectType.'/search', $payload);
        $body = $res['data'];
        $next = $body['paging']['next']['after'] ?? null;

        return [
            'results' => array_values(array_filter((array) ($body['results'] ?? []), 'is_array')),
            'after' => is_scalar($next) && (string) $next !== '' ? (string) $next : null,
        ];
    }

    /**
     * Zoho CRM v6 records read with If-Modified-Since and page_token pagination.
     *
     * @param  array<int, string>  $fields
     * @return array{data: array<int, array<string, mixed>>, next_page_token: ?string}
     */
    public function zohoListRecords(string $module, array $fields, string $ifModifiedSinceIso, ?string $pageToken = null): array
    {
        if (! in_array($module, CrmRules::OBJECTS['zohocrm'], true)) {
            throw new CrmException('bad_scope', 'Unsupported Zoho CRM module.', 422);
        }

        $base = $this->requireInstanceUrl();
        $query = ['fields' => implode(',', $fields), 'per_page' => 200];

        if ($pageToken !== null && $pageToken !== '') {
            $query['page_token'] = $pageToken;
        }

        $url = $base.'/crm/v6/'.$module.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $res = $this->apiCall('GET', $url, null, ['If-Modified-Since' => $ifModifiedSinceIso]);

        if ($res['status'] === 204) {
            return ['data' => [], 'next_page_token' => null];
        }

        $body = $res['data'];
        $info = is_array($body['info'] ?? null) ? $body['info'] : [];
        $more = ! empty($info['more_records']);
        $nextToken = $more && is_string($info['next_page_token'] ?? null) && $info['next_page_token'] !== '' ? $info['next_page_token'] : null;

        return [
            'data' => array_values(array_filter((array) ($body['data'] ?? []), 'is_array')),
            'next_page_token' => $nextToken,
        ];
    }

    // ---- OAuth & HTTP transport ----------------------------------------------

    private function tokenUrl(): string
    {
        return match ($this->service) {
            'salesforce' => 'https://'.CrmRules::salesforceAuthHost($this->sfEnv()).'/services/oauth2/token',
            'hubspot' => 'https://api.hubapi.com/oauth/v1/token',
            'zohocrm' => 'https://'.CrmRules::zohoAuthHost($this->zohoDc()).'/oauth/v2/token',
        };
    }

    /**
     * @param  array<string, string>  $form
     * @return array<string, mixed>
     */
    private function tokenRequest(array $form, bool $initial): array
    {
        $url = $this->tokenUrl();
        $host = (string) parse_url($url, PHP_URL_HOST);

        try {
            $ip = $this->guard->assertAllowed($host, 443);
            $res = Http::withOptions($this->httpOptions($host, $ip))
                ->timeout(20)->connectTimeout(8)->withoutRedirecting()
                ->asForm()->post($url, $form);
        } catch (CrmException $e) {
            throw $e;
        } catch (ConnectionException) {
            throw new CrmException('crm_unavailable', 'The CRM service could not be reached. Try again shortly.', 502);
        } catch (\Throwable) {
            throw new CrmException('crm_unavailable', 'The CRM service could not be reached. Try again shortly.', 502);
        }

        if ($res->status() >= 300 && $res->status() < 400) {
            throw new CrmException('crm_unavailable', 'The CRM token endpoint returned an unexpected redirect.', 502);
        }

        if ($res->status() === 429) {
            throw new CrmException('rate_limited', 'The CRM is rate-limiting requests. Try again in a minute.', 429);
        }

        if ($res->status() >= 500) {
            throw new CrmException('crm_unavailable', 'The CRM service is temporarily unavailable.', 502);
        }

        $body = $res->json();

        if (is_array($body) && is_string($body['access_token'] ?? null) && $body['access_token'] !== '' && empty($body['error'])) {
            return $body;
        }

        $err = is_array($body) ? strtolower((string) ($body['error'] ?? '')) : '';

        if (in_array($err, ['invalid_client', 'invalid_client_id', 'invalid_client_secret'], true)) {
            throw new CrmException('credentials_rejected', 'The CRM rejected the app Client ID or secret. Check your credentials.', 422);
        }

        if ($initial) {
            throw new CrmException('authorization_failed', 'The CRM sign-in could not be completed. Please try connecting again.');
        }

        throw new CrmException('reauthorize', 'CRM access was revoked or expired. Reconnect the connector.', 401);
    }

    private function refreshAccessToken(): void
    {
        if ($this->refresh === null) {
            throw new CrmException('reauthorize', 'CRM access expired and no refresh token is stored. Reconnect.', 401);
        }

        $this->requireConfigured();
        $form = [
            'grant_type' => 'refresh_token',
            'refresh_token' => $this->refresh,
            'client_id' => (string) $this->clientId,
            'client_secret' => (string) $this->clientSecret,
        ];

        if ($this->service === 'hubspot') {
            $form['redirect_uri'] = self::redirectUri();
        }

        $body = $this->tokenRequest($form, false);
        $this->access = (string) $body['access_token'];
        $this->refresh = is_string($body['refresh_token'] ?? null) && $body['refresh_token'] !== '' ? $body['refresh_token'] : $this->refresh;
        $this->expiresAt = isset($body['expires_in']) ? time() + (int) $body['expires_in'] : null;

        if ($this->onRotate !== null) {
            ($this->onRotate)($this->access, $this->refresh, $this->expiresAt);
        }
    }

    /**
     * @param  array<string, mixed>|null  $jsonBody
     * @param  array<string, string>  $extraHeaders
     * @return array{status: int, data: array<string, mixed>}
     */
    private function apiCall(string $method, string $url, ?array $jsonBody = null, array $extraHeaders = []): array
    {
        if ($this->access === null || $this->access === '') {
            throw new CrmException('reauthorize', 'CRM access was revoked or expired. Reconnect.', 401);
        }

        if ($this->refresh !== null && $this->expiresAt !== null && $this->expiresAt - 60 < time()) {
            $this->refreshAccessToken();
        }

        $baseUrl = $this->service === 'hubspot' ? 'https://api.hubapi.com' : $this->requireInstanceUrl();
        $validated = CrmRules::validateInstanceUrl($this->service, $baseUrl, $this->guard);

        $retries = 0;
        $waited = 0;
        $refreshed = false;

        while (true) {
            $authHeader = $this->service === 'zohocrm' ? 'Zoho-oauthtoken '.$this->access : 'Bearer '.$this->access;
            $headers = array_merge($extraHeaders, [
                'Authorization' => $authHeader,
                'Accept' => 'application/json',
            ]);

            $req = Http::withOptions($this->httpOptions($validated['host'], $validated['ip']))
                ->withHeaders($headers)
                ->timeout(20)->connectTimeout(8)->withoutRedirecting();

            try {
                $res = $method === 'POST'
                    ? $req->asJson()->post($url, $jsonBody ?? [])
                    : $req->get($url);
            } catch (ConnectionException) {
                throw new CrmException('crm_unavailable', 'The CRM API could not be reached. Try again shortly.', 502);
            } catch (\Throwable $e) {
                for ($p = $e; $p !== null; $p = $p->getPrevious()) {
                    if ($p instanceof CrmResponseTooLarge) {
                        throw new CrmException('response_too_large', 'The CRM response exceeded the 5 MB limit.', 502);
                    }
                }

                throw new CrmException('crm_unavailable', 'The CRM API could not be reached. Try again shortly.', 502);
            }

            $status = $res->status();

            if ($status >= 300 && $status < 400) {
                throw new CrmException('crm_unavailable', 'The CRM API returned a redirect, which is not followed.', 502);
            }

            if (in_array($status, [429, 503], true)) {
                if ($retries >= self::MAX_RETRIES) {
                    throw $this->throttled($status);
                }

                $wait = $this->retryAfter($res, $retries + 1);

                if ($waited + $wait > self::MAX_WAIT_TOTAL) {
                    throw $this->throttled($status);
                }

                ($this->sleeper ?? static function (int $s): void {
                    sleep($s);
                })($wait);
                $waited += $wait;
                $retries++;

                continue;
            }

            if ($status === 401 && ! $refreshed && $this->refresh !== null) {
                $refreshed = true;
                $this->refreshAccessToken();

                continue;
            }

            if ($status === 401) {
                throw new CrmException('reauthorize', 'CRM access was revoked or expired. Reconnect.', 401);
            }

            if ($status === 403) {
                throw new CrmException('missing_scope', 'The CRM app lacks read permission for this object.', 403);
            }

            if ($status === 204) {
                return ['status' => 204, 'data' => []];
            }

            if ($status >= 500) {
                throw new CrmException('crm_unavailable', 'The CRM service returned an error. Try again shortly.', 502);
            }

            if ($status >= 400) {
                throw new CrmException('crm_http_error', 'The CRM API refused the request (HTTP '.$status.').', 502);
            }

            $rawBody = $res->body();

            if (strlen($rawBody) > self::MAX_RESPONSE_BYTES) {
                throw new CrmException('response_too_large', 'The CRM response exceeded the 5 MB limit.', 502);
            }

            $decoded = json_decode($rawBody, true, 64);

            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                throw new CrmException('crm_bad_response', 'The CRM API did not return valid JSON.', 502);
            }

            return ['status' => $status, 'data' => $decoded];
        }
    }

    /** @return array<string, mixed> */
    private function httpOptions(string $host, string $ip): array
    {
        $cap = self::MAX_RESPONSE_BYTES;
        $options = [
            'allow_redirects' => false,
            'on_headers' => function (ResponseInterface $r) use ($cap): void {
                if ((int) $r->getHeaderLine('Content-Length') > $cap) {
                    throw new CrmResponseTooLarge();
                }
            },
            'progress' => function ($total, $downloaded) use ($cap): void {
                if ($downloaded > $cap) {
                    throw new CrmResponseTooLarge();
                }
            },
        ];

        if (defined('CURLOPT_RESOLVE')) {
            $options['curl'] = [CURLOPT_RESOLVE => [$host.':443:'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)]];
        }

        return $options;
    }

    private function throttled(int $status): CrmException
    {
        return $status === 503
            ? new CrmException('crm_unavailable', 'The CRM service is temporarily busy. Try again shortly.', 502)
            : new CrmException('rate_limited', 'The CRM is rate-limiting requests. Try again in a minute.', 429);
    }

    private function retryAfter(Response $res, int $attempt): int
    {
        $h = trim((string) $res->header('Retry-After'));

        if ($h !== '' && ctype_digit($h)) {
            return min(max(1, (int) $h), self::MAX_WAIT_EACH);
        }

        return min(2 * $attempt, self::MAX_WAIT_EACH);
    }

    private function requireConfigured(): void
    {
        if (! $this->configured()) {
            throw new CrmException('not_configured', 'This CRM connector is not configured yet.', 409);
        }
    }

    private function requireInstanceUrl(): string
    {
        if ($this->instanceUrl === null || $this->instanceUrl === '') {
            throw new CrmException('reauthorize', 'CRM instance URL is missing. Reconnect.', 401);
        }

        return $this->instanceUrl;
    }

    private function sfEnv(): string
    {
        return CrmRules::validateSalesforceEnv(is_string($this->options['env'] ?? null) ? $this->options['env'] : null);
    }

    private function zohoDc(): string
    {
        return CrmRules::validateZohoDc(is_string($this->options['dc'] ?? null) ? $this->options['dc'] : null);
    }
}

/** @internal */
final class CrmResponseTooLarge extends \RuntimeException
{
}
