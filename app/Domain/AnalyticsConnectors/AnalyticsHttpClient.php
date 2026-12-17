<?php

declare(strict_types=1);

namespace App\Domain\AnalyticsConnectors;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use App\Domain\RestConnector\ResponseTooLarge;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * Guarded HTTP transport for Analytics Connectors.
 *
 * Security invariants:
 * - HTTPS only, no userinfo, no redirects followed (3xx rejected).
 * - For customer-supplied servers (Tableau), NetworkGuard::assertAllowed() resolves DNS
 *   and validates every IP, then pins the connection with CURLOPT_RESOLVE.
 * - Response body capped at 5 MB (on_headers, progress, and post-read check).
 * - 429 / 503 retries with Retry-After via an injectable sleeper for deterministic testing.
 * - Never surfaces raw transport messages or credentials in exceptions or logs.
 */
final class AnalyticsHttpClient
{
    private const MAX_RETRIES = 3;
    private const MAX_WAIT_EACH = 10;
    private const MAX_WAIT_TOTAL = 20;

    public ?int $lastStatus = null;

    /** @var (callable(int): void)|null */
    private $sleeper;

    /** @param (callable(int): void)|null $sleeper */
    public function __construct(
        private readonly NetworkGuard $guard,
        ?callable $sleeper = null,
    ) {
        $this->sleeper = $sleeper;
    }

    /** @param (callable(int): void)|null $sleeper */
    public function withSleeper(?callable $sleeper): self
    {
        return new self($this->guard, $sleeper);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|string|null  $body
     * @return array{status: int, body: string, json: mixed}
     */
    public function request(
        string $method,
        string $url,
        array $headers = [],
        array|string|null $body = null,
        bool $pinWithNetworkGuard = false,
        int $timeoutSeconds = 25,
        bool $expectJson = true,
        bool $asForm = false,
    ): array {
        $this->lastStatus = null;
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            throw new ConnectorException('invalid_url', 'Analytics requests must use a valid HTTPS URL.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ConnectorException('invalid_url', 'URLs must not contain embedded credentials.');
        }

        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : 443;
        $cap = (int) config('brain.analytics.max_response_bytes', 5 * 1024 * 1024);

        $pinnedIp = $pinWithNetworkGuard ? $this->guard->assertAllowed($host, $port) : null;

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

        if ($pinnedIp !== null && defined('CURLOPT_RESOLVE')) {
            $formatted = str_contains($pinnedIp, ':') ? '['.$pinnedIp.']' : $pinnedIp;
            $options['curl'] = [CURLOPT_RESOLVE => [$host.':'.$port.':'.$formatted]];
        }

        $allHeaders = ['User-Agent' => 'EnterpriseBrain-AnalyticsConnector/1.0'] + $headers;
        $waited = 0;

        for ($attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++) {
            try {
                $pending = Http::withOptions($options)
                    ->withHeaders($allHeaders)
                    ->timeout($timeoutSeconds)
                    ->connectTimeout(8)
                    ->withoutRedirecting();

                if ($asForm) {
                    $pending = $pending->asForm();
                }

                /** @var Response $response */
                $response = match (strtoupper($method)) {
                    'GET' => $pending->get($url),
                    'POST' => $asForm && is_array($body)
                        ? $pending->post($url, $body)
                        : ($body === null
                            ? $pending->post($url)
                            : $pending->withBody(is_string($body) ? $body : (json_encode($body, JSON_UNESCAPED_SLASHES) ?: '{}'), $allHeaders['Content-Type'] ?? 'application/json')->post($url)),
                    default => throw new ConnectorException('readonly_violation', 'Unsupported HTTP method for read-only connector.'),
                };
            } catch (ConnectorException $e) {
                throw $e;
            } catch (\Throwable $e) {
                for ($p = $e; $p !== null; $p = $p->getPrevious()) {
                    if ($p instanceof ResponseTooLarge) {
                        throw new ConnectorException('response_too_large', 'The response exceeded the 5 MB safety limit.', 502);
                    }
                }

                throw new ConnectorException('upstream_unreachable', 'The analytics service could not be reached or timed out.', 502);
            }

            $status = $response->status();
            $this->lastStatus = $status;

            if ($status === 429 || $status === 503) {
                if ($attempt >= self::MAX_RETRIES) {
                    throw new ConnectorException('rate_limited', 'The analytics service is rate-limiting requests (HTTP '.$status.'). Try again shortly.', 429);
                }

                $wait = $this->retryDelay($response->header('Retry-After'), $attempt);
                if ($waited + $wait > self::MAX_WAIT_TOTAL) {
                    throw new ConnectorException('rate_limited', 'The analytics service rate limit wait exceeded the retry budget.', 429);
                }

                $waited += $wait;
                $this->sleep($wait);
                continue;
            }

            if ($status >= 300 && $status < 400) {
                throw new ConnectorException('upstream_redirect', 'Unexpected redirect (HTTP '.$status.'). Redirects are disabled for security.', 502);
            }

            if ($status === 401 || $status === 403) {
                throw new ConnectorException('auth_failed', 'Authentication or permissions failed (HTTP '.$status.'). Check your credentials and read-only role.', 502);
            }

            if ($status >= 400) {
                throw new ConnectorException('upstream_http_error', 'The analytics service returned HTTP '.$status.'.', 502);
            }

            $raw = $response->body();

            if (strlen($raw) > $cap) {
                throw new ConnectorException('response_too_large', 'The response exceeded the 5 MB safety limit.', 502);
            }

            $json = null;

            if ($expectJson) {
                $json = json_decode($raw, true, 64);

                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw new ConnectorException('invalid_json', 'The analytics service did not return valid JSON.', 502);
                }
            }

            return ['status' => $status, 'body' => $raw, 'json' => $json];
        }

        throw new ConnectorException('rate_limited', 'The analytics service rate limit persisted across retries.', 429);
    }

    private function retryDelay(?string $header, int $attempt): int
    {
        if ($header !== null && ctype_digit(trim($header))) {
            return max(1, min(self::MAX_WAIT_EACH, (int) trim($header)));
        }

        return min(self::MAX_WAIT_EACH, 1 << $attempt);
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
