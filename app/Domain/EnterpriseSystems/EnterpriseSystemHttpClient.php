<?php

declare(strict_types=1);

namespace App\Domain\EnterpriseSystems;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use App\Domain\RestConnector\ResponseTooLarge;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * Guarded HTTP transport shared by SAP OData, Odoo JSON-RPC, and ServiceNow.
 *
 * Security invariants enforced on EVERY call:
 * - HTTPS only, no userinfo, validated base URL (EnterpriseSystemRules).
 * - Host resolved and checked by NetworkGuard::assertAllowed() + IP pinned via CURLOPT_RESOLVE.
 * - ServiceNow hosts must match *.service-now.com unless allowlisted in config.
 * - allow_redirects => false + withoutRedirecting(): any 3xx is an error.
 * - 5 MB response body cap (checked via Content-Length, stream progress, and final body size).
 * - Read-only enforcement: GET only for SAP & ServiceNow; POST /jsonrpc only for Odoo
 *   common.authenticate and object.execute_kw(..., 'search_read', ...).
 * - 429 / 503 retry with Retry-After via injectable sleeper.
 */
final class EnterpriseSystemHttpClient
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
     * Guarded HTTP GET for SAP OData & ServiceNow.
     *
     * @param  array<string, scalar|null>  $query
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, json: mixed}
     */
    public function get(
        string $service,
        string $baseUrl,
        string $path,
        array $query = [],
        array $headers = [],
        string $accept = 'application/json',
        bool $expectJson = true,
    ): array {
        $target = $this->prepareTarget($service, $baseUrl, $path, $query);

        return $this->send(
            $target['url'],
            $target['host'],
            $target['port'],
            $target['ip'],
            'GET',
            null,
            ['Accept' => $accept, 'User-Agent' => 'EnterpriseBrain-EnterpriseSystems/1.0'] + $headers,
            $expectJson,
        );
    }

    /**
     * Guarded read-only JSON-RPC POST for Odoo (/jsonrpc).
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: int, result: mixed}
     */
    public function postOdooJsonRpc(string $baseUrl, array $payload): array
    {
        $rpcService = (string) ($payload['params']['service'] ?? '');
        $rpcMethod = (string) ($payload['params']['method'] ?? '');
        $rpcArgs = (array) ($payload['params']['args'] ?? []);

        $isAuth = $rpcService === 'common' && $rpcMethod === 'authenticate';
        $isRead = $rpcService === 'object' && $rpcMethod === 'execute_kw' && ($rpcArgs[4] ?? null) === 'search_read';

        if (! $isAuth && ! $isRead) {
            throw new ConnectorException('readonly_violation', 'Only read-only Odoo JSON-RPC methods (authenticate, search_read) are permitted.', 403);
        }

        $target = $this->prepareTarget('odoo', $baseUrl, '/jsonrpc');
        $res = $this->send(
            $target['url'],
            $target['host'],
            $target['port'],
            $target['ip'],
            'POST',
            $payload,
            ['Accept' => 'application/json', 'Content-Type' => 'application/json', 'User-Agent' => 'EnterpriseBrain-EnterpriseSystems/1.0'],
            true,
        );

        $data = $res['json'];

        if (! is_array($data)) {
            throw new ConnectorException('odoo_invalid_response', 'Odoo returned a non-JSON-RPC response.', 502);
        }

        if (isset($data['error']) && is_array($data['error'])) {
            $errMsg = strtolower((string) ($data['error']['data']['message'] ?? $data['error']['message'] ?? ''));
            if (str_contains($errMsg, 'access denied') || str_contains($errMsg, 'accesserror')) {
                throw new ConnectorException('auth_failed', 'Odoo denied access for these credentials or model.', 502);
            }

            throw new ConnectorException('odoo_rpc_error', 'Odoo returned a JSON-RPC error while reading data.', 502);
        }

        return ['status' => $res['status'], 'result' => $data['result'] ?? null];
    }

    /**
     * Re-validates URL, ServiceNow host rule, and DNS/IP pinning before EVERY request.
     *
     * @param  array<string, scalar|null>  $query
     * @return array{url: string, host: string, port: int, ip: string}
     */
    private function prepareTarget(string $service, string $baseUrl, string $path, array $query = []): array
    {
        $parts = EnterpriseSystemRules::parseBaseUrl($baseUrl);

        if (is_string($parts)) {
            throw new ConnectorException('bad_url', $parts);
        }

        if ($service === 'servicenow') {
            EnterpriseSystemRules::assertServiceNowHost($parts['host']);
        }

        $ip = $this->guard->assertAllowed($parts['host'], $parts['port']);
        $cleanPath = '/'.ltrim($path, '/');
        $filteredQuery = array_filter($query, static fn ($v) => $v !== null && $v !== '');
        $qs = $filteredQuery === [] ? '' : '?'.http_build_query($filteredQuery, '', '&', PHP_QUERY_RFC3986);

        $url = 'https://'.$parts['host'].($parts['port'] !== 443 ? ':'.$parts['port'] : '').$parts['path'].$cleanPath.$qs;

        return ['url' => $url, 'host' => $parts['host'], 'port' => $parts['port'], 'ip' => $ip];
    }

    /**
     * @param  array<string, mixed>|null  $jsonBody
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, json: mixed}
     */
    private function send(
        string $url,
        string $host,
        int $port,
        string $ip,
        string $method,
        ?array $jsonBody,
        array $headers,
        bool $expectJson,
    ): array {
        $this->lastStatus = null;
        $cap = (int) config('brain.enterprise_systems.max_response_bytes', 5 * 1024 * 1024);
        $timeout = (int) config('brain.enterprise_systems.timeout_seconds', 15);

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

        if (defined('CURLOPT_RESOLVE')) {
            $options['curl'] = [
                CURLOPT_RESOLVE => [$host.':'.$port.':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)],
            ];
        }

        $retries = 0;
        $waited = 0;

        while (true) {
            try {
                $pending = Http::withOptions($options)
                    ->withHeaders($headers)
                    ->timeout($timeout)
                    ->connectTimeout(8)
                    ->withoutRedirecting();

                /** @var Response $response */
                $response = $method === 'POST'
                    ? $pending->post($url, $jsonBody ?? [])
                    : $pending->get($url);
            } catch (\Throwable $e) {
                for ($p = $e; $p !== null; $p = $p->getPrevious()) {
                    if ($p instanceof ResponseTooLarge) {
                        throw $this->tooLarge($cap);
                    }
                }

                throw new ConnectorException('upstream_unreachable', 'The remote system could not be reached within '.$timeout.' seconds.', 502);
            }

            $status = $response->status();
            $this->lastStatus = $status;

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
                    $status === 429 ? 'The remote system is rate-limiting requests. Try again shortly.' : 'The remote system is temporarily unavailable.',
                    $status === 429 ? 429 : 502,
                );
            }

            if ($status >= 300 && $status < 400) {
                throw new ConnectorException('redirect_blocked', 'The system answered with a redirect (HTTP '.$status.'). Redirects are not followed; use the final URL directly.', 502);
            }

            if ($status === 401 || $status === 403) {
                throw new ConnectorException('auth_failed', 'The remote system rejected the credentials (HTTP '.$status.').', 502);
            }

            if ($status >= 400) {
                throw new ConnectorException('upstream_http_error', 'The remote system answered with HTTP '.$status.'.', 502);
            }

            $body = $response->body();

            if (strlen($body) > $cap) {
                throw $this->tooLarge($cap);
            }

            if (! $expectJson) {
                return ['status' => $status, 'body' => $body, 'json' => null];
            }

            $decoded = json_decode($body, true, 64);

            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                throw new ConnectorException('invalid_json', 'The remote system did not return a valid JSON response.', 502);
            }

            return ['status' => $status, 'body' => $body, 'json' => $decoded];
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

        return new ConnectorException('response_too_large', 'The remote response exceeded the '.$mb.' MB safety limit.', 502);
    }
}
