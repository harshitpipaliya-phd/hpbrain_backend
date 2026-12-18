<?php

declare(strict_types=1);

namespace App\Domain\RestConnector;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * One guarded, read-only GET against a customer's REST API.
 *
 * - https only, no userinfo (RestRules). The destination is resolved and checked by the
 *   SQL connector's NetworkGuard (every resolved address must be public) and the
 *   connection is PINNED to the validated address (CURLOPT_RESOLVE), so DNS cannot
 *   change between check and connect.
 * - Redirects are NOT followed: a 3xx is an error, so a redirect can never steer the
 *   request to an internal address.
 * - 15 s timeout; the body is capped at 5 MB (aborted while downloading when the
 *   transport supports it, and re-checked afterwards).
 * - The credential is injected here, per request, and appears in no error, log or return value.
 */
final class RestClient
{
    public ?int $lastStatus = null;

    public function __construct(private readonly NetworkGuard $guard)
    {
    }

    /**
     * @param  array<string, mixed>  $conn  a hpbrain_rest_connections row
     * @param  array<string, scalar|null>  $extraQuery  merged over the saved query parameters
     * @return array{status: int, data: mixed}
     *
     * @throws ConnectorException
     */
    public function get(array $conn, ?string $secret, array $extraQuery = []): array
    {
        $this->lastStatus = null;
        $parts = RestRules::parseBaseUrl((string) $conn['base_url']);

        if (is_string($parts)) {
            throw new ConnectorException('rest_bad_url', $parts);
        }

        if (($e = RestRules::requestPath((string) ($conn['request_path'] ?? '/'))) !== null) {
            throw new ConnectorException('rest_bad_url', $e);
        }

        $ip = $this->guard->assertAllowed($parts['host'], $parts['port']);

        $query = array_merge((array) ($conn['query_params_json'] ?? []), $extraQuery);
        $url = 'https://'.$parts['host'].($parts['port'] !== 443 ? ':'.$parts['port'] : '').$parts['path'].(string) $conn['request_path']
            .($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));

        $cap = (int) config('brain.rest_connector.max_response_bytes', 5 * 1024 * 1024);
        $options = [
            'allow_redirects' => false,
            'on_headers' => function (ResponseInterface $r) use ($cap): void {
                if ((int) $r->getHeaderLine('Content-Length') > $cap) {
                    throw new ResponseTooLarge();
                }
            },
            'progress' => function ($total, $downloaded) use ($cap): void {
                if ($downloaded > $cap) {
                    throw new ResponseTooLarge();
                }
            },
        ];

        if (defined('CURLOPT_RESOLVE')) {
            $options['curl'] = [CURLOPT_RESOLVE => [$parts['host'].':'.$parts['port'].':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)]];
        }

        $headers = ['Accept' => 'application/json', 'User-Agent' => 'EnterpriseBrain-RestConnector/1.0'];
        $this->authenticate($headers, (string) $conn['auth_type'], (string) ($conn['auth_header_name'] ?? ''), $secret);

        try {
            $response = Http::withOptions($options)->withHeaders($headers)
                ->timeout((int) config('brain.rest_connector.timeout_seconds', 15))->connectTimeout(8)
                ->withoutRedirecting()->get($url);
        } catch (\Throwable $e) {
            for ($p = $e; $p !== null; $p = $p->getPrevious()) {
                if ($p instanceof ResponseTooLarge) {
                    throw $this->tooLarge();
                }
            }

            // Never surface the transport message: it can echo the URL and request headers.
            throw new ConnectorException('rest_unreachable', 'The API could not be reached, or it did not answer within '.(int) config('brain.rest_connector.timeout_seconds', 15).' seconds.', 502);
        }

        $status = $response->status();
        $this->lastStatus = $status;

        if ($status >= 300 && $status < 400) {
            throw new ConnectorException('rest_redirect', 'The API answered with a redirect (HTTP '.$status.'). Redirects are not followed; use the final URL as the base URL.', 502);
        }

        if ($status === 401 || $status === 403) {
            throw new ConnectorException('rest_auth_failed', 'The API refused the credentials (HTTP '.$status.'). Check the authentication settings.', 502);
        }

        if ($status >= 400) {
            throw new ConnectorException('rest_http_error', 'The API answered with HTTP '.$status.'.', 502);
        }

        $body = $response->body();

        if (strlen($body) > $cap) {
            throw $this->tooLarge();
        }

        $data = json_decode($body, true, 64);

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($data)) {
            throw new ConnectorException('rest_not_json', 'The API did not return a JSON object or array.', 502);
        }

        return ['status' => $status, 'data' => $data];
    }

    /** @param array<string, string> $headers */
    private function authenticate(array &$headers, string $type, string $headerName, ?string $secret): void
    {
        if ($type === 'none' || $secret === null || $secret === '') {
            return;
        }

        match ($type) {
            'bearer' => $headers['Authorization'] = 'Bearer '.$secret,
            'basic' => $headers['Authorization'] = 'Basic '.base64_encode($secret),
            'api_key_header' => RestRules::headerName($headerName) === null ? $headers[$headerName] = $secret : null,
            default => null,
        };
    }

    private function tooLarge(): ConnectorException
    {
        return new ConnectorException('rest_too_large', 'The API response is larger than the '.(int) ((int) config('brain.rest_connector.max_response_bytes', 5242880) / 1048576).' MB limit. Use a smaller page size or filter parameters.', 502);
    }
}
