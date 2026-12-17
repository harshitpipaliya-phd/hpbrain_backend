<?php

declare(strict_types=1);

namespace App\Domain\ExternalIntelligence;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\RestConnector\ResponseTooLarge;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * Guarded, read-only HTTP transport for External Intelligence Connectors.
 *
 * Security invariants enforced on EVERY call:
 * - GET only; no arbitrary user-supplied host (validated against fixed allowlisted host).
 * - HTTPS only, no userinfo, no non-443 ports.
 * - allow_redirects => false + withoutRedirecting(): 3xx is rejected as an error.
 * - Identifying User-Agent: 'EnterpriseBrain/1.0' (no contact email or secrets).
 * - 5 MB response body cap (checked via Content-Length, stream progress, and body length).
 * - ETag / If-Modified-Since caching support (returns 304 not_modified cleanly).
 * - 429 / 503 Retry-After with injectable sleeper for fast tests.
 */
final class ExternalIntelHttpClient
{
    private const USER_AGENT = 'EnterpriseBrain/1.0';

    private const MAX_RETRIES = 2;

    private const MAX_WAIT_EACH = 10;

    private const MAX_WAIT_TOTAL = 20;

    /** @var (callable(int): void)|null */
    private $sleeper;

    /** @param (callable(int): void)|null $sleeper */
    public function __construct(?callable $sleeper = null)
    {
        $this->sleeper = $sleeper;
    }

    /** @param (callable(int): void)|null $sleeper */
    public function withSleeper(?callable $sleeper): self
    {
        return new self($sleeper);
    }

    /**
     * Performs one guarded read-only GET request to an allowlisted fixed host.
     *
     * @param  array<string, scalar|null>  $query
     * @param  array{etag?: string, last_modified?: string}|null  $cacheEntry
     * @return array{status: int, not_modified: bool, body: string, json: mixed, etag: ?string, last_modified: ?string}
     *
     * @throws ConnectorException
     */
    public function get(
        string $baseUrl,
        string $allowedHost,
        bool $allowSubdomains = false,
        array $query = [],
        ?array $cacheEntry = null,
        string $accept = 'application/json',
        bool $expectJson = true,
    ): array {
        ExternalIntelRules::validateFixedHostUrl($baseUrl, $allowedHost, $allowSubdomains);

        $filtered = array_filter($query, static fn ($v) => $v !== null && $v !== '');
        $url = $baseUrl.($filtered === [] ? '' : (str_contains($baseUrl, '?') ? '&' : '?').http_build_query($filtered, '', '&', PHP_QUERY_RFC3986));

        $headers = [
            'User-Agent' => self::USER_AGENT,
            'Accept' => $accept,
        ];

        if (is_string($cacheEntry['etag'] ?? null) && $cacheEntry['etag'] !== '') {
            $headers['If-None-Match'] = $cacheEntry['etag'];
        }

        if (is_string($cacheEntry['last_modified'] ?? null) && $cacheEntry['last_modified'] !== '') {
            $headers['If-Modified-Since'] = $cacheEntry['last_modified'];
        }

        $cap = (int) config('brain.external_intel.max_response_bytes', 5 * 1024 * 1024);
        $timeout = (int) config('brain.external_intel.timeout_seconds', 15);

        $options = [
            'allow_redirects' => false,
            'on_headers' => static function (ResponseInterface $r) use ($cap): void {
                if ((int) $r->getHeaderLine('Content-Length') > $cap) {
                    throw new ResponseTooLarge();
                }
            },
            'progress' => static function ($total, $downloaded) use ($cap): void {
                if ($downloaded > $cap) {
                    throw new ResponseTooLarge();
                }
            },
        ];

        $retries = 0;
        $waited = 0;

        while (true) {
            try {
                /** @var Response $response */
                $response = Http::withOptions($options)
                    ->withHeaders($headers)
                    ->timeout($timeout)
                    ->connectTimeout(8)
                    ->withoutRedirecting()
                    ->get($url);
            } catch (\Throwable $e) {
                for ($p = $e; $p !== null; $p = $p->getPrevious()) {
                    if ($p instanceof ResponseTooLarge) {
                        throw $this->tooLarge($cap);
                    }
                }

                // Never surface transport exception message: it could echo query secrets like api-key.
                throw new ConnectorException('upstream_unreachable', 'The external source could not be reached within '.$timeout.' seconds.', 502);
            }

            $status = $response->status();

            if ($status === 304) {
                return [
                    'status' => 304,
                    'not_modified' => true,
                    'body' => '',
                    'json' => null,
                    'etag' => $cacheEntry['etag'] ?? null,
                    'last_modified' => $cacheEntry['last_modified'] ?? null,
                ];
            }

            if (in_array($status, [429, 503], true)) {
                if ($retries < self::MAX_RETRIES) {
                    $wait = $this->retryAfter($response, $retries + 1);
                    if ($waited + $wait <= self::MAX_WAIT_TOTAL) {
                        ($this->sleeper ?? static function (int $s): void { sleep($s); })($wait);
                        $waited += $wait;
                        $retries++;
                        continue;
                    }
                }

                throw new ConnectorException(
                    $status === 429 ? 'rate_limited' : 'upstream_unavailable',
                    $status === 429 ? 'The external source is rate-limiting requests. Try again later.' : 'The external source is temporarily unavailable.',
                    $status === 429 ? 429 : 502,
                );
            }

            if ($status >= 300 && $status < 400) {
                throw new ConnectorException('redirect_blocked', 'The external source responded with a redirect (HTTP '.$status.'). Redirects are blocked for safety.', 502);
            }

            if ($status === 401 || $status === 403) {
                throw new ConnectorException('auth_failed', 'The external source rejected the API key or credentials (HTTP '.$status.').', 502);
            }

            if ($status >= 400) {
                throw new ConnectorException('upstream_http_error', 'The external source returned HTTP '.$status.'.', 502);
            }

            $body = $response->body();

            if (strlen($body) > $cap) {
                throw $this->tooLarge($cap);
            }

            $etag = trim((string) $response->header('ETag'));
            $lastMod = trim((string) $response->header('Last-Modified'));

            $json = null;

            if ($expectJson) {
                $decoded = json_decode($body, true, 64);

                if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                    throw new ConnectorException('invalid_json', 'The external source did not return valid JSON.', 502);
                }

                $json = $decoded;
            }

            return [
                'status' => $status,
                'not_modified' => false,
                'body' => $body,
                'json' => $json,
                'etag' => $etag !== '' ? $etag : null,
                'last_modified' => $lastMod !== '' ? $lastMod : null,
            ];
        }
    }

    private function retryAfter(Response $res, int $attempt): int
    {
        $h = trim((string) $res->header('Retry-After'));

        if ($h !== '' && ctype_digit($h)) {
            return max(1, min((int) $h, self::MAX_WAIT_EACH));
        }

        return min(2 * $attempt, self::MAX_WAIT_EACH);
    }

    private function tooLarge(int $cap): ConnectorException
    {
        $mb = max(1, (int) ($cap / 1048576));

        return new ConnectorException('response_too_large', 'The external response exceeded the '.$mb.' MB safety limit.', 502);
    }
}
