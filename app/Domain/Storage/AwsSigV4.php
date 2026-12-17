<?php

declare(strict_types=1);

namespace App\Domain\Storage;

/**
 * AWS Signature Version 4 request signer implemented directly with PHP HMAC-SHA256.
 *
 * Follows the official AWS SigV4 specification for S3 (single URI-segment encoding,
 * x-amz-content-sha256 header required, canonical query string sorted by encoded key/value).
 */
final class AwsSigV4
{
    public const EMPTY_PAYLOAD_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /**
     * Returns signed headers ready to attach to an HTTP request.
     *
     * @param  array<string, string>  $queryParams
     * @param  array<string, string>  $extraHeaders
     * @return array<string, string>
     */
    public static function signHeaders(
        string $method,
        string $host,
        string $path,
        array $queryParams,
        string $region,
        string $accessKeyId,
        string $secretAccessKey,
        ?\DateTimeImmutable $now = null,
        string $payload = '',
        array $extraHeaders = [],
        string $service = 's3',
    ): array {
        $utc = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
        $amzDate = $utc->format('Ymd\THis\Z');
        $dateStamp = $utc->format('Ymd');
        $payloadHash = $payload === '' ? self::EMPTY_PAYLOAD_HASH : hash('sha256', $payload);

        $headers = [];
        foreach ($extraHeaders as $k => $v) {
            $headers[strtolower((string) $k)] = $v;
        }
        $headers['host'] = $host;
        $headers['x-amz-content-sha256'] = $payloadHash;
        $headers['x-amz-date'] = $amzDate;

        $built = self::buildCanonicalRequest($method, $path, $queryParams, $headers, $payloadHash);
        $scope = self::credentialScope($dateStamp, $region, $service);
        $stringToSign = self::stringToSign($amzDate, $scope, $built['canonical_request']);
        $signingKey = self::signingKey($secretAccessKey, $dateStamp, $region, $service);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);

        $out = [
            'Host' => $host,
            'X-Amz-Date' => $amzDate,
            'X-Amz-Content-Sha256' => $payloadHash,
            'Authorization' => sprintf(
                'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
                $accessKeyId,
                $scope,
                $built['signed_headers'],
                $signature,
            ),
        ];

        foreach ($extraHeaders as $k => $v) {
            $lower = strtolower((string) $k);
            if (! in_array($lower, ['host', 'x-amz-date', 'x-amz-content-sha256', 'authorization'], true)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $queryParams
     * @param  array<string, string>  $headers
     * @return array{canonical_request: string, signed_headers: string, canonical_uri: string, canonical_query: string}
     */
    public static function buildCanonicalRequest(
        string $method,
        string $path,
        array $queryParams,
        array $headers,
        string $payloadHash = self::EMPTY_PAYLOAD_HASH,
    ): array {
        $canonicalUri = self::canonicalUri($path);
        $canonicalQuery = self::canonicalQueryString($queryParams);
        [$canonicalHeaders, $signedHeaders] = self::canonicalHeaders($headers);

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $canonicalUri,
            $canonicalQuery,
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        return [
            'canonical_request' => $canonicalRequest,
            'signed_headers' => $signedHeaders,
            'canonical_uri' => $canonicalUri,
            'canonical_query' => $canonicalQuery,
        ];
    }

    public static function canonicalUri(string $path): string
    {
        if ($path === '' || $path === '/') {
            return '/';
        }

        $leadingSlash = str_starts_with($path, '/');
        $trailingSlash = str_ends_with($path, '/');
        $segments = explode('/', trim($path, '/'));
        $encoded = array_map(static fn (string $seg): string => rawurlencode($seg), $segments);
        $uri = ($leadingSlash ? '/' : '').implode('/', $encoded);

        if ($trailingSlash && $uri !== '/') {
            $uri .= '/';
        }

        return $uri === '' ? '/' : $uri;
    }

    /** @param array<string, string> $queryParams */
    public static function canonicalQueryString(array $queryParams): string
    {
        if ($queryParams === []) {
            return '';
        }

        $pairs = [];
        foreach ($queryParams as $k => $v) {
            $pairs[] = [rawurlencode((string) $k), rawurlencode((string) $v)];
        }

        usort($pairs, static function (array $a, array $b): int {
            $cmp = strcmp($a[0], $b[0]);

            return $cmp !== 0 ? $cmp : strcmp($a[1], $b[1]);
        });

        return implode('&', array_map(static fn (array $p): string => $p[0].'='.$p[1], $pairs));
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{0: string, 1: string} [canonicalHeadersBlock, signedHeadersList]
     */
    public static function canonicalHeaders(array $headers): array
    {
        $norm = [];
        foreach ($headers as $k => $v) {
            $name = strtolower(trim((string) $k));
            $val = preg_replace('/[ \t]+/', ' ', trim((string) $v)) ?? trim((string) $v);
            $norm[$name] = $val;
        }

        ksort($norm, SORT_STRING);

        $lines = '';
        foreach ($norm as $name => $val) {
            $lines .= $name.':'.$val."\n";
        }

        return [$lines, implode(';', array_keys($norm))];
    }

    public static function credentialScope(string $dateStamp, string $region, string $service = 's3'): string
    {
        return "{$dateStamp}/{$region}/{$service}/aws4_request";
    }

    public static function stringToSign(string $amzDate, string $credentialScope, string $canonicalRequest): string
    {
        return "AWS4-HMAC-SHA256\n{$amzDate}\n{$credentialScope}\n".hash('sha256', $canonicalRequest);
    }

    public static function signingKey(string $secretAccessKey, string $dateStamp, string $region, string $service = 's3'): string
    {
        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4'.$secretAccessKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);

        return hash_hmac('sha256', 'aws4_request', $kService, true);
    }
}
