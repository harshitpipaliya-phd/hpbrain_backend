<?php

declare(strict_types=1);

namespace App\Domain\CatalogLineageGithub;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * Guarded, read-only HTTP client for Group 7 connectors (Atlan, OpenMetadata, dbt Cloud, GitHub).
 *
 * - HTTPS only, no userinfo. Every destination host is resolved and checked via NetworkGuard
 *   and pinned via CURLOPT_RESOLVE to defeat DNS rebinding.
 * - Redirects are disabled (allow_redirects => false): any 3xx throws ConnectorException.
 * - Response size is capped (default 5 MB).
 * - Rate limits (429, 503, or GitHub 403 with X-RateLimit-Remaining: 0) retry with bounded backoff
 *   via an injectable sleeper so tests never sleep.
 */
class ClgHttpClient
{
    public const MAX_RETRIES = 3;
    public const MAX_WAIT_EACH = 60;
    public const MAX_WAIT_TOTAL = 120;

    public ?int $lastStatus = null;

    /** @var (\Closure(int): void)|null */
    private ?\Closure $sleeper = null;

    public function __construct(private readonly NetworkGuard $guard)
    {
    }

    /** @param \Closure(int): void $sleeper */
    public function withSleeper(\Closure $sleeper): static
    {
        $c = clone $this;
        $c->sleeper = $sleeper;

        return $c;
    }

    /**
     * Execute a guarded read-only request (GET, or POST strictly for search/GraphQL read APIs).
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $jsonBody
     * @param  array<string, scalar|null>  $query
     * @return array{status: int, headers: array<string, array<int, string>>, data: mixed, body: string}
     *
     * @throws ConnectorException
     */
    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?array $jsonBody = null,
        array $query = [],
        bool $expectJson = true,
    ): array {
        $method = strtoupper($method);

        if (! in_array($method, ['GET', 'POST'], true)) {
            throw new ConnectorException('clg_bad_method', 'Only read-only GET or search POST requests are allowed.');
        }

        $parsed = $this->parseAndGuardUrl($url);
        $fullUrl = $this->buildUrl($parsed, $query);

        $cap = (int) config('brain.clg_connectors.max_response_bytes', 5 * 1024 * 1024);
        $timeout = (int) config('brain.clg_connectors.timeout_seconds', 15);
        $waited = 0;

        for ($attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++) {
            $this->lastStatus = null;
            $options = [
                'allow_redirects' => false,
                'on_headers' => function (ResponseInterface $r) use ($cap): void {
                    if ((int) $r->getHeaderLine('Content-Length') > $cap) {
                        throw new \OverflowException('response_too_large');
                    }
                },
                'progress' => function ($total, $downloaded) use ($cap): void {
                    if ($downloaded > $cap) {
                        throw new \OverflowException('response_too_large');
                    }
                },
            ];

            if (defined('CURLOPT_RESOLVE')) {
                $ip = $parsed['ip'];
                $options['curl'] = [
                    CURLOPT_RESOLVE => [$parsed['host'].':'.$parsed['port'].':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)],
                ];
            }

            $reqHeaders = array_merge([
                'Accept' => 'application/json',
                'User-Agent' => 'EnterpriseBrain-CLGConnector/1.0',
            ], $headers);

            try {
                $pending = Http::withOptions($options)
                    ->withHeaders($reqHeaders)
                    ->timeout($timeout)
                    ->connectTimeout(8)
                    ->withoutRedirecting();

                $response = $method === 'POST'
                    ? $pending->post($fullUrl, $jsonBody ?? [])
                    : $pending->get($fullUrl);
            } catch (\Throwable $e) {
                for ($p = $e; $p !== null; $p = $p->getPrevious()) {
                    if ($p instanceof \OverflowException && $p->getMessage() === 'response_too_large') {
                        throw new ConnectorException('clg_too_large', 'The upstream response exceeded the size limit.', 502);
                    }
                }

                throw new ConnectorException('clg_unreachable', 'The service could not be reached or timed out.', 502);
            }

            $status = $response->status();
            $this->lastStatus = $status;

            if ($status >= 300 && $status < 400) {
                throw new ConnectorException('clg_redirect', 'The API answered with a redirect (HTTP '.$status.'). Redirects are not followed.', 502);
            }

            $wait = $this->rateLimitWait($status, $response->headers());

            if ($wait !== null && $attempt < self::MAX_RETRIES && ($waited + $wait) <= self::MAX_WAIT_TOTAL) {
                $this->doSleep($wait);
                $waited += $wait;
                continue;
            }

            if ($status === 429 || $wait !== null) {
                throw new ConnectorException('clg_rate_limited', 'The upstream API rate limit was reached. Try syncing again shortly.', 429);
            }

            if ($status === 401 || $status === 403) {
                throw new ConnectorException('clg_auth_failed', 'The API rejected the credentials (HTTP '.$status.'). Check the token and permissions.', 502);
            }

            if ($status === 404) {
                throw new ConnectorException('clg_not_found', 'The requested resource was not found (HTTP 404).', 502);
            }

            if ($status >= 400) {
                throw new ConnectorException('clg_http_error', 'The API returned HTTP '.$status.'.', 502);
            }

            $body = $response->body();

            if (strlen($body) > $cap) {
                throw new ConnectorException('clg_too_large', 'The upstream response exceeded the size limit.', 502);
            }

            $data = null;

            if ($expectJson) {
                $data = json_decode($body, true, 64);

                if (json_last_error() !== JSON_ERROR_NONE || ! is_array($data)) {
                    throw new ConnectorException('clg_not_json', 'The API did not return valid JSON.', 502);
                }
            }

            return [
                'status' => $status,
                'headers' => $response->headers(),
                'data' => $data,
                'body' => $body,
            ];
        }

        throw new ConnectorException('clg_rate_limited', 'The upstream API rate limit was reached.', 429);
    }

    /**
     * Validate a Link header `next` URL strictly against the expected API host & port.
     * Prevents SSRF via hostile Link headers.
     */
    public static function parseNextLink(?string $linkHeader, string $expectedHost, int $expectedPort = 443): ?string
    {
        if ($linkHeader === null || trim($linkHeader) === '') {
            return null;
        }

        foreach (explode(',', $linkHeader) as $part) {
            if (! preg_match('/<([^>]+)>\s*;\s*([^,]*)/', trim($part), $m)) {
                continue;
            }

            if (! preg_match('/\brel\s*=\s*"?next"?\b/i', $m[2])) {
                continue;
            }

            $nextUrl = trim($m[1]);
            $p = parse_url($nextUrl);

            if ($p === false || ! isset($p['scheme'], $p['host']) || strtolower($p['scheme']) !== 'https') {
                throw new ConnectorException('clg_bad_redirect', 'Pagination Link header used a non-HTTPS or invalid URL.', 502);
            }

            if (isset($p['user']) || isset($p['pass'])) {
                throw new ConnectorException('clg_bad_redirect', 'Pagination Link header contained credentials.', 502);
            }

            $host = strtolower((string) $p['host']);
            $port = (int) ($p['port'] ?? 443);

            if ($host !== strtolower($expectedHost) || $port !== $expectedPort) {
                throw new ConnectorException('clg_bad_redirect', 'Pagination Link header pointed to an unexpected host.', 502);
            }

            return $nextUrl;
        }

        return null;
    }

    /** @return array{host: string, port: int, path: string, query: string, ip: string} */
    private function parseAndGuardUrl(string $url): array
    {
        $url = trim($url);

        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw new ConnectorException('clg_bad_url', 'Enter a valid https URL.');
        }

        $p = parse_url($url);

        if ($p === false || ! isset($p['scheme'], $p['host']) || strtolower($p['scheme']) !== 'https') {
            throw new ConnectorException('clg_bad_url', 'Only https:// URLs are allowed.');
        }

        if (isset($p['user']) || isset($p['pass'])) {
            throw new ConnectorException('clg_bad_url', 'The URL must not contain a username or password.');
        }

        $host = strtolower((string) $p['host']);
        $port = (int) ($p['port'] ?? 443);

        if ($port < 1 || $port > 65535) {
            throw new ConnectorException('clg_bad_url', 'The port is not valid.');
        }

        $path = (string) ($p['path'] ?? '');

        if (preg_match('#(^|/)\.\.?(/|$)#', $path)) {
            throw new ConnectorException('clg_bad_url', 'The URL path must not contain . or .. segments.');
        }

        $ip = $this->guard->assertAllowed($host, $port);

        return [
            'host' => $host,
            'port' => $port,
            'path' => $path,
            'query' => (string) ($p['query'] ?? ''),
            'ip' => $ip,
        ];
    }

    /**
     * @param  array{host: string, port: int, path: string, query: string, ip: string}  $parsed
     * @param  array<string, scalar|null>  $extraQuery
     */
    private function buildUrl(array $parsed, array $extraQuery): string
    {
        $existing = [];

        if ($parsed['query'] !== '') {
            parse_str($parsed['query'], $existing);
        }

        $merged = array_filter(array_merge($existing, $extraQuery), fn ($v) => $v !== null && $v !== '');
        $base = 'https://'.$parsed['host'].($parsed['port'] !== 443 ? ':'.$parsed['port'] : '').$parsed['path'];

        return $merged === [] ? $base : $base.'?'.http_build_query($merged, '', '&', PHP_QUERY_RFC3986);
    }

    /** @param array<string, array<int, string>> $headers */
    private function rateLimitWait(int $status, array $headers): ?int
    {
        $norm = array_change_key_case($headers, CASE_LOWER);
        $remaining = $norm['x-ratelimit-remaining'][0] ?? null;
        $isRateLimited = $status === 429 || $status === 503 || ($status === 403 && $remaining !== null && (string) $remaining === '0');

        if (! $isRateLimited) {
            return null;
        }

        $retryAfter = $norm['retry-after'][0] ?? null;

        if ($retryAfter !== null && is_numeric($retryAfter)) {
            return max(1, min(self::MAX_WAIT_EACH, (int) ceil((float) $retryAfter)));
        }

        $reset = $norm['x-ratelimit-reset'][0] ?? null;

        if ($reset !== null && is_numeric($reset)) {
            $delta = (int) $reset - time();

            return max(1, min(self::MAX_WAIT_EACH, $delta));
        }

        return 1;
    }

    private function doSleep(int $seconds): void
    {
        $seconds = max(0, min(self::MAX_WAIT_EACH, $seconds));

        if ($seconds === 0) {
            return;
        }

        if ($this->sleeper !== null) {
            ($this->sleeper)($seconds);

            return;
        }

        sleep($seconds);
    }
}
