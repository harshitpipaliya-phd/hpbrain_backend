<?php

declare(strict_types=1);

namespace App\Domain\HrIdentity;

use App\Domain\Microsoft\TextExcerpt;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Independent Microsoft Entra ID (Graph) client for HR & Identity directory sync.
 *
 * - Fixed hosts ONLY: login.microsoftonline.com and graph.microsoft.com.
 * - Delegated read scopes: offline_access User.Read.All Group.Read.All Directory.Read.All.
 * - Requests ONLY /v1.0/users?$select=id,displayName,department,jobTitle,accountEnabled
 *   and /v1.0/groups?$select=id,displayName. NEVER requests mail, mobilePhone,
 *   businessPhones, or userPrincipalName.
 * - @odata.nextLink pagination is strictly validated to host === graph.microsoft.com.
 * - Retries 429 / 503 honouring Retry-After using an injectable sleeper.
 */
class EntraClient
{
    public const LOGIN_HOST = 'login.microsoftonline.com';
    public const GRAPH_HOST = 'graph.microsoft.com';
    public const SCOPES = 'offline_access User.Read.All Group.Read.All Directory.Read.All';
    public const MAX_RETRIES = 3;
    public const MAX_WAIT_EACH = 30;
    public const MAX_WAIT_TOTAL = 60;

    private ?string $clientId = null;
    private ?string $clientSecret = null;
    private string $directory = 'organizations';
    private ?string $refreshToken = null;
    private ?string $accessToken = null;
    private ?\Closure $onRotate = null;
    private ?\Closure $sleeper = null;

    public ?int $lastStatus = null;

    public function withCredentials(?string $clientId, ?string $clientSecret, ?string $directory = null): static
    {
        $c = clone $this;
        $c->clientId = $clientId;
        $c->clientSecret = $clientSecret;
        $c->directory = $directory && HrIdentityRules::validDirectory($directory) ? $directory : 'organizations';

        return $c;
    }

    public function withSleeper(\Closure $sleeper): static
    {
        $c = clone $this;
        $c->sleeper = $sleeper;

        return $c;
    }

    /** @param (\Closure(string): void)|null $onRotate */
    public function withSession(string $refreshToken, ?\Closure $onRotate = null): static
    {
        $c = clone $this;
        $c->refreshToken = $refreshToken;
        $c->accessToken = null;
        $c->onRotate = $onRotate;

        return $c;
    }

    public function withAccessToken(string $accessToken): static
    {
        $c = clone $this;
        $c->refreshToken = null;
        $c->accessToken = $accessToken;
        $c->onRotate = null;

        return $c;
    }

    public function configured(): bool
    {
        return (string) $this->clientId !== '' && (string) $this->clientSecret !== '';
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public static function redirectUri(): string
    {
        return (string) (config('brain.hr_identity.entra_redirect_uri') ?: url('/api/v1/hr-identity/entra/callback'));
    }

    public function authUrl(string $state): string
    {
        $this->requireConfigured();

        return 'https://'.self::LOGIN_HOST.'/'.rawurlencode($this->directory).'/oauth2/v2.0/authorize?'.http_build_query([
            'client_id' => $this->clientId,
            'response_type' => 'code',
            'redirect_uri' => self::redirectUri(),
            'response_mode' => 'query',
            'scope' => self::SCOPES,
            'state' => $state,
            'prompt' => 'select_account',
        ]);
    }

    /**
     * @return array{access_token: string, refresh_token: string, expires_in: int}
     */
    public function exchangeCode(string $code): array
    {
        $this->requireConfigured();

        return $this->tokenRequest([
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::redirectUri(),
            'scope' => self::SCOPES,
        ]);
    }

    public function organizationName(): ?string
    {
        $res = $this->graphGet('https://'.self::GRAPH_HOST.'/v1.0/organization?'.http_build_query(['$select' => 'id,displayName']));
        $org = $res['value'][0] ?? null;

        if (! is_array($org) || ! is_string($org['displayName'] ?? null)) {
            return null;
        }

        return TextExcerpt::clip($org['displayName'], 255);
    }

    /**
     * Fetches Entra users requesting ONLY id, displayName, department, jobTitle, accountEnabled.
     *
     * @return array{records: array<int, array<string, string>>, truncated: bool}
     */
    public function fetchUsers(?int $previewLimit = null, int $maxPages = 50, int $maxRecords = 10000): array
    {
        $query = ['$select' => 'id,displayName,department,jobTitle,accountEnabled'];

        if ($previewLimit !== null) {
            $query['$top'] = (string) $previewLimit;
        }

        $url = 'https://'.self::GRAPH_HOST.'/v1.0/users?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return $this->paginate($url, fn (array $raw) => $this->projectUser($raw), $previewLimit !== null ? 1 : $maxPages, $previewLimit ?? $maxRecords);
    }

    /**
     * Fetches Entra groups requesting ONLY id and displayName.
     *
     * @return array{records: array<int, array<string, string>>, truncated: bool}
     */
    public function fetchGroups(?int $previewLimit = null, int $maxPages = 50, int $maxRecords = 10000): array
    {
        $query = ['$select' => 'id,displayName'];

        if ($previewLimit !== null) {
            $query['$top'] = (string) $previewLimit;
        }

        $url = 'https://'.self::GRAPH_HOST.'/v1.0/groups?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return $this->paginate($url, fn (array $raw) => $this->projectGroup($raw), $previewLimit !== null ? 1 : $maxPages, $previewLimit ?? $maxRecords);
    }

    /**
     * @param  callable(array<string, mixed>): (?array<string, string>)  $mapper
     * @return array{records: array<int, array<string, string>>, truncated: bool}
     */
    private function paginate(string $startUrl, callable $mapper, int $maxPages, int $maxRecords): array
    {
        $url = $startUrl;
        $out = [];
        $pages = 0;
        $truncated = false;

        while ($url !== null) {
            if ($pages >= $maxPages || count($out) >= $maxRecords) {
                $truncated = true;
                break;
            }

            $pages++;
            $data = $this->graphGet($url);
            $items = is_array($data['value'] ?? null) ? $data['value'] : [];

            foreach ($items as $raw) {
                if (! is_array($raw)) {
                    continue;
                }

                $projected = $mapper($raw);

                if ($projected !== null) {
                    $out[] = $projected;
                }

                if (count($out) >= $maxRecords) {
                    $truncated = true;
                    break 2;
                }
            }

            $next = $data['@odata.nextLink'] ?? null;

            if (is_string($next) && $next !== '') {
                $url = HrIdentityRules::validatePaginationUrl($next, self::GRAPH_HOST);
            } else {
                $url = null;
            }
        }

        return ['records' => $out, 'truncated' => $truncated];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, string>|null
     */
    private function projectUser(array $raw): ?array
    {
        $id = trim((string) ($raw['id'] ?? ''));

        if ($id === '') {
            return null;
        }

        $enabled = $raw['accountEnabled'] ?? null;
        $status = $enabled === true ? 'enabled' : ($enabled === false ? 'disabled' : 'unknown');

        return [
            'id' => TextExcerpt::clip($id, 128),
            'displayName' => TextExcerpt::clip((string) ($raw['displayName'] ?? ''), 200),
            'department' => TextExcerpt::clip((string) ($raw['department'] ?? ''), 191),
            'jobTitle' => TextExcerpt::clip((string) ($raw['jobTitle'] ?? ''), 191),
            'accountEnabled' => $status,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, string>|null
     */
    private function projectGroup(array $raw): ?array
    {
        $id = trim((string) ($raw['id'] ?? ''));

        if ($id === '') {
            return null;
        }

        return [
            'id' => TextExcerpt::clip($id, 128),
            'displayName' => TextExcerpt::clip((string) ($raw['displayName'] ?? ''), 200),
        ];
    }

    /** @return array<string, mixed> */
    private function graphGet(string $url): array
    {
        HrIdentityRules::validatePaginationUrl($url, self::GRAPH_HOST);

        if ($this->accessToken === null) {
            $this->refreshToken();
        }

        $retriedAuth = false;
        $waited = 0;

        for ($attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++) {
            try {
                /** @var Response $response */
                $response = Http::withToken((string) $this->accessToken)
                    ->withHeaders(['Accept' => 'application/json'])
                    ->timeout((int) config('brain.hr_identity.timeout_seconds', 15))
                    ->connectTimeout(8)
                    ->withoutRedirecting()
                    ->get($url);
            } catch (ConnectionException) {
                throw new HrIdentityException('microsoft_unavailable', 'Microsoft Graph could not be reached.', 502);
            }

            $status = $response->status();
            $this->lastStatus = $status;

            if ($status === 401 && ! $retriedAuth && $this->refreshToken !== null) {
                $retriedAuth = true;
                $this->refreshToken();

                continue;
            }

            if ($status === 429 || $status === 503) {
                $wait = $this->retryAfterSeconds($response);

                if ($attempt < self::MAX_RETRIES && ($waited + $wait) <= self::MAX_WAIT_TOTAL) {
                    $waited += $wait;
                    $this->sleep($wait);

                    continue;
                }

                throw new HrIdentityException('rate_limited', 'Microsoft Graph is throttling requests. Try again shortly.', 429);
            }

            if ($status === 401 || $status === 403) {
                throw new HrIdentityException(
                    $status === 401 ? 'reauthorize' : 'forbidden',
                    $status === 401
                        ? 'Microsoft Entra ID authorization expired. Reconnect Entra ID.'
                        : 'Microsoft Entra ID denied permission (ensure User.Read.All, Group.Read.All, Directory.Read.All admin consent is granted).',
                    $status,
                );
            }

            if ($status >= 400) {
                throw new HrIdentityException('microsoft_error', 'Microsoft Graph returned HTTP '.$status.'.', 502);
            }

            $data = $response->json();

            if (! is_array($data)) {
                throw new HrIdentityException('invalid_json', 'Microsoft Graph returned an unexpected response.', 502);
            }

            return $data;
        }

        throw new HrIdentityException('microsoft_unavailable', 'Microsoft Graph could not be reached.', 502);
    }

    private function refreshToken(): void
    {
        if ($this->refreshToken === null || $this->refreshToken === '') {
            throw new HrIdentityException('reauthorize', 'Microsoft Entra ID is not connected. Sign in with Microsoft.', 401);
        }

        $this->requireConfigured();

        $tokens = $this->tokenRequest([
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type' => 'refresh_token',
            'refresh_token' => $this->refreshToken,
            'scope' => self::SCOPES,
        ]);

        $this->accessToken = $tokens['access_token'];

        if ($tokens['refresh_token'] !== '' && $tokens['refresh_token'] !== $this->refreshToken) {
            $this->refreshToken = $tokens['refresh_token'];

            if ($this->onRotate !== null) {
                ($this->onRotate)($tokens['refresh_token']);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array{access_token: string, refresh_token: string, expires_in: int}
     */
    private function tokenRequest(array $form): array
    {
        $url = 'https://'.self::LOGIN_HOST.'/'.rawurlencode($this->directory).'/oauth2/v2.0/token';

        try {
            /** @var Response $response */
            $response = Http::asForm()
                ->timeout((int) config('brain.hr_identity.timeout_seconds', 15))
                ->connectTimeout(8)
                ->withoutRedirecting()
                ->post($url, $form);
        } catch (ConnectionException) {
            throw new HrIdentityException('microsoft_unavailable', 'Could not reach Microsoft identity platform.', 502);
        }

        $body = $response->json();

        if ($response->failed() || ! is_array($body) || empty($body['access_token'])) {
            $err = is_array($body) ? (string) ($body['error'] ?? '') : '';

            if (in_array($err, ['invalid_grant', 'interaction_required', 'consent_required'], true)) {
                throw new HrIdentityException('reauthorize', 'Microsoft Entra ID authorization expired or needs admin consent.', 401);
            }

            if ($err === 'invalid_client' || $err === 'unauthorized_client') {
                throw new HrIdentityException('credentials_rejected', 'Microsoft rejected the Entra app Client ID or secret.', 422);
            }

            throw new HrIdentityException('authorization_failed', 'Microsoft Entra ID sign-in could not be completed.', 422);
        }

        return [
            'access_token' => (string) $body['access_token'],
            'refresh_token' => (string) ($body['refresh_token'] ?? ''),
            'expires_in' => (int) ($body['expires_in'] ?? 3600),
        ];
    }

    private function requireConfigured(): void
    {
        if (! $this->configured()) {
            throw new HrIdentityException(
                'not_configured',
                'Configure Microsoft Entra ID app credentials (or Microsoft 365 settings) before connecting.',
                409,
            );
        }
    }

    private function retryAfterSeconds(Response $response): int
    {
        $raw = trim((string) $response->header('Retry-After'));

        if ($raw === '' || ! ctype_digit($raw)) {
            return 2;
        }

        return max(1, min(self::MAX_WAIT_EACH, (int) $raw));
    }

    private function sleep(int $seconds): void
    {
        if ($this->sleeper !== null) {
            ($this->sleeper)($seconds);

            return;
        }

        sleep($seconds);
    }
}
