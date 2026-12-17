<?php

declare(strict_types=1);

namespace App\Domain\HrIdentity;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * Hardened HTTP transport for tenant-supplied HR & Identity endpoints (Workday, Darwinbox, Okta).
 *
 * - HTTPS only, no redirects (3xx is refused so redirects cannot pivot to internal hosts).
 * - Resolves and checks destination via NetworkGuard::assertAllowed(), then pins the
 *   validated IP via CURLOPT_RESOLVE to prevent DNS rebinding.
 * - Caps response body at 5 MB and enforces connect/request timeouts.
 * - Retries 429 / 503 honouring Retry-After using an injectable sleeper (never sleeps in tests).
 * - Never logs or echoes credentials or upstream response bodies.
 */
class HrHttpClient
{
    public const MAX_RETRIES = 3;
    public const MAX_WAIT_EACH = 30;
    public const MAX_WAIT_TOTAL = 60;

    public ?int $lastStatus = null;

    private ?\Closure $sleeper = null;

    public function __construct(private readonly NetworkGuard $guard)
    {
    }

    /** @param \Closure(int): void $sleeper receives whole seconds to wait */
    public function withSleeper(\Closure $sleeper): static
    {
        $c = clone $this;
        $c->sleeper = $sleeper;

        return $c;
    }

    /**
     * Guarded GET request (Workday RaaS, Okta users/groups).
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, headers: array<string, array<int, string>>, data: mixed}
     */
    public function get(string $url, array $headers = []): array
    {
        return $this->send('GET', $url, null, $headers);
    }

    /**
     * Guarded POST JSON request — callers MUST restrict to hard-coded read-only endpoints (e.g. Darwinbox employee master).
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     * @return array{status: int, headers: array<string, array<int, string>>, data: mixed}
     */
    public function postJson(string $url, array $payload, array $headers = []): array
    {
        return $this->send('POST', $url, $payload, $headers);
    }

    /**
     * Parses RFC 5988 Link: <https://...>; rel="next" and validates that the host matches $expectedHost.
     *
     * @param  array<string, array<int, string>>  $headers
     */
    public static function parseNextLink(array $headers, string $expectedHost): ?string
    {
        $linkLines = [];

        foreach ($headers as $name => $values) {
            if (strtolower((string) $name) === 'link') {
                foreach ($values as $v) {
                    $linkLines[] = (string) $v;
                }
            }
        }

        if ($linkLines === []) {
            return null;
        }

        foreach (explode(',', implode(',', $linkLines)) as $part) {
            if (preg_match('/<([^>]+)>\s*;\s*[^;]*rel="next"/i', trim($part), $m) === 1) {
                return HrIdentityRules::validatePaginationUrl(trim($m[1]), $expectedHost);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @param  array<string, string>  $headers
     * @return array{status: int, headers: array<string, array<int, string>>, data: mixed}
     */
    private function send(string $method, string $url, ?array $payload, array $headers): array
    {
        $this->lastStatus = null;
        $p = parse_url($url);

        if ($p === false || ! isset($p['scheme'], $p['host']) || strtolower((string) $p['scheme']) !== 'https') {
            throw new HrIdentityException('bad_url', 'Only https:// URLs are allowed.');
        }

        $host = strtolower((string) $p['host']);
        $port = (int) ($p['port'] ?? 443);

        try {
            $ip = $this->guard->assertAllowed($host, $port);
        } catch (ConnectorException $e) {
            throw new HrIdentityException($e->errorCode, $e->getMessage(), $e->httpStatus);
        }

        $cap = (int) config('brain.hr_identity.max_response_bytes', 5 * 1024 * 1024);
        $timeout = (int) config('brain.hr_identity.timeout_seconds', 15);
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
            $options['curl'] = [
                CURLOPT_RESOLVE => [$host.':'.$port.':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)],
            ];
        }

        $reqHeaders = array_merge([
            'Accept' => 'application/json',
            'User-Agent' => 'EnterpriseBrain-HrIdentity/1.0',
        ], $headers);

        $waited = 0;

        for ($attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++) {
            try {
                $pending = Http::withOptions($options)
                    ->withHeaders($reqHeaders)
                    ->timeout($timeout)
                    ->connectTimeout(8)
                    ->withoutRedirecting();

                /** @var Response $response */
                $response = $method === 'POST'
                    ? $pending->asJson()->post($url, $payload ?? [])
                    : $pending->get($url);
            } catch (ConnectionException) {
                throw new HrIdentityException('upstream_unreachable', 'The service could not be reached within '.$timeout.' seconds.', 502);
            } catch (\Throwable $e) {
                for ($prev = $e; $prev !== null; $prev = $prev->getPrevious()) {
                    if ($prev instanceof \OverflowException) {
                        throw new HrIdentityException('response_too_large', 'The response exceeded the 5 MB safety limit.', 502);
                    }
                }

                throw new HrIdentityException('upstream_unreachable', 'The service request could not be completed.', 502);
            }

            $status = $response->status();
            $this->lastStatus = $status;

            if ($status === 429 || $status === 503) {
                $wait = $this->retryAfterSeconds($response);

                if ($attempt < self::MAX_RETRIES && ($waited + $wait) <= self::MAX_WAIT_TOTAL) {
                    $waited += $wait;
                    $this->sleep($wait);

                    continue;
                }

                throw new HrIdentityException('rate_limited', 'The service is temporarily throttling requests. Try again shortly.', 429);
            }

            break;
        }

        $status = $this->lastStatus ?? 500;

        if ($status >= 300 && $status < 400) {
            throw new HrIdentityException('upstream_redirect', 'The service answered with a redirect (HTTP '.$status.'). Redirects are not followed.', 502);
        }

        if ($status === 401 || $status === 403) {
            throw new HrIdentityException('auth_failed', 'Authentication failed (HTTP '.$status.'). Check your credentials.', 401);
        }

        if ($status === 404) {
            throw new HrIdentityException('not_found', 'The requested endpoint was not found (HTTP 404).', 404);
        }

        if ($status >= 400) {
            throw new HrIdentityException('upstream_error', 'The service answered with HTTP '.$status.'.', 502);
        }

        $body = $response->body();

        if (strlen($body) > $cap) {
            throw new HrIdentityException('response_too_large', 'The response exceeded the 5 MB safety limit.', 502);
        }

        $data = json_decode($body, true, 64);

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($data)) {
            throw new HrIdentityException('invalid_json', 'The service did not return a valid JSON response.', 502);
        }

        return [
            'status' => $status,
            'headers' => $response->headers(),
            'data' => $data,
        ];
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
