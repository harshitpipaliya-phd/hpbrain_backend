<?php

declare(strict_types=1);

namespace App\Domain\Storage;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use App\Domain\RestConnector\ResponseTooLarge;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * Guarded, read-only Amazon S3 (and S3-compatible) REST client signed with AWS SigV4.
 *
 * - Custom endpoints MUST be https:// and pass NetworkGuard::assertAllowed() with IP pinned
 *   via CURLOPT_RESOLVE to prevent DNS rebinding / SSRF.
 * - Redirects are never followed.
 * - ListObjectsV2 XML is parsed with LIBXML_NONET (and DOCTYPE/ENTITY declarations rejected).
 * - GetObject enforces a strict byte cap in flight and after download.
 * - 429 / 503 responses retry up to MAX_RETRIES using an injectable sleeper.
 */
class S3Client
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
     * Lists one page of objects via ListObjectsV2 (GET /<bucket>?list-type=2...).
     *
     * @param  array<string, mixed>  $cfg  {bucket, region, prefix?, endpoint?}
     * @return array{objects: array<int, array{key: string, last_modified: string, etag: string, size: int}>, is_truncated: bool, next_token: ?string}
     */
    public function listObjectsV2(
        array $cfg,
        string $accessKeyId,
        string $secretAccessKey,
        ?string $prefix = null,
        ?string $continuationToken = null,
        int $maxKeys = 1000,
    ): array {
        $bucket = (string) ($cfg['bucket'] ?? '');
        $query = [
            'list-type' => '2',
            'max-keys' => (string) max(1, min(1000, $maxKeys)),
        ];

        if ($prefix !== null && $prefix !== '') {
            $query['prefix'] = $prefix;
        }

        if ($continuationToken !== null && $continuationToken !== '') {
            $query['continuation-token'] = $continuationToken;
        }

        $body = $this->request(
            $cfg,
            $accessKeyId,
            $secretAccessKey,
            '/'.$bucket,
            $query,
            (int) config('brain.storage.max_list_bytes', 5 * 1024 * 1024),
        );

        return $this->parseListXml($body);
    }

    /** Downloads one object's body, bounded by $maxBytes. Returns null if empty. */
    public function getObject(
        array $cfg,
        string $accessKeyId,
        string $secretAccessKey,
        string $key,
        int $maxBytes,
    ): ?string {
        $bucket = (string) ($cfg['bucket'] ?? '');
        $path = '/'.$bucket.'/'.ltrim($key, '/');

        return $this->request($cfg, $accessKeyId, $secretAccessKey, $path, [], $maxBytes);
    }

    /** @param array<string, mixed> $cfg @return array{scheme: string, host: string, port: int, basePath: string, resolvedIp: ?string} */
    public function resolveTarget(array $cfg): array
    {
        $endpoint = trim((string) ($cfg['endpoint'] ?? ''));

        if ($endpoint !== '') {
            $parts = StorageRules::parseCustomEndpoint($endpoint);

            if (is_string($parts)) {
                throw new ConnectorException('s3_bad_endpoint', $parts);
            }

            $ip = $this->guard->assertAllowed($parts['host'], $parts['port']);

            return [
                'scheme' => 'https',
                'host' => $parts['host'],
                'port' => $parts['port'],
                'basePath' => $parts['path'],
                'resolvedIp' => $ip,
            ];
        }

        $region = trim((string) ($cfg['region'] ?? ''));

        if (StorageRules::region($region) !== null) {
            throw new ConnectorException('s3_bad_region', 'Invalid AWS region.');
        }

        return [
            'scheme' => 'https',
            'host' => 's3.'.$region.'.amazonaws.com',
            'port' => 443,
            'basePath' => '',
            'resolvedIp' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<string, string>  $query
     */
    private function request(
        array $cfg,
        string $accessKeyId,
        string $secretAccessKey,
        string $resourcePath,
        array $query,
        int $maxBytes,
    ): string {
        $this->lastStatus = null;
        $target = $this->resolveTarget($cfg);
        $region = (string) ($cfg['region'] ?? 'us-east-1');

        $fullPath = ($target['basePath'] !== '' ? $target['basePath'] : '').$resourcePath;
        $canonicalUri = AwsSigV4::canonicalUri($fullPath);
        $canonicalQuery = AwsSigV4::canonicalQueryString($query);
        $hostHeader = $target['host'].($target['port'] !== 443 ? ':'.$target['port'] : '');
        $url = 'https://'.$hostHeader.$canonicalUri.($canonicalQuery !== '' ? '?'.$canonicalQuery : '');

        $options = [
            'allow_redirects' => false,
            'on_headers' => static function (ResponseInterface $r) use ($maxBytes): void {
                $len = $r->getHeaderLine('Content-Length');
                if ($len !== '' && (int) $len > $maxBytes) {
                    throw new ResponseTooLarge();
                }
            },
            'progress' => static function ($total, $downloaded) use ($maxBytes): void {
                if ($downloaded > $maxBytes) {
                    throw new ResponseTooLarge();
                }
            },
        ];

        if ($target['resolvedIp'] !== null && defined('CURLOPT_RESOLVE')) {
            $ip = $target['resolvedIp'];
            $options['curl'] = [CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)]];
        }

        $timeout = (int) config('brain.storage.timeout_seconds', 15);
        $waited = 0;

        for ($attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++) {
            $headers = AwsSigV4::signHeaders(
                'GET',
                $hostHeader,
                $fullPath,
                $query,
                $region,
                $accessKeyId,
                $secretAccessKey,
            );
            $headers['User-Agent'] = 'EnterpriseBrain-S3Connector/1.0';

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
                        throw new ConnectorException('s3_too_large', 'The S3 response exceeded the size cap.', 502);
                    }
                }

                // Never surface raw transport exception text (it could echo URLs or auth headers).
                throw new ConnectorException('s3_unreachable', 'The S3 endpoint could not be reached or timed out.', 502);
            }

            $status = $response->status();
            $this->lastStatus = $status;

            if (($status === 429 || $status === 503) && $attempt < self::MAX_RETRIES) {
                $delay = $this->retryDelay($response->header('Retry-After'), $attempt);
                if ($waited + $delay <= self::MAX_WAIT_TOTAL) {
                    $waited += $delay;
                    $this->sleepSeconds($delay);
                    continue;
                }
            }

            if ($status === 429) {
                throw new ConnectorException('rate_limited', 'S3 rate limit exceeded. Try again shortly.', 429);
            }

            if ($status === 503) {
                throw new ConnectorException('s3_unavailable', 'S3 is temporarily unavailable. Try again shortly.', 502);
            }

            if ($status >= 300 && $status < 400) {
                throw new ConnectorException('s3_redirect', 'S3 answered with a redirect (HTTP '.$status.'). Redirects are not followed.', 502);
            }

            if ($status === 401 || $status === 403) {
                throw new ConnectorException('s3_auth_failed', 'S3 refused the credentials or access to this bucket (HTTP '.$status.').', 502);
            }

            if ($status === 404) {
                throw new ConnectorException('s3_not_found', 'The S3 bucket or prefix was not found (HTTP 404).', 502);
            }

            if ($status >= 400) {
                throw new ConnectorException('s3_http_error', 'S3 answered with HTTP '.$status.'.', 502);
            }

            $body = $response->body();

            if (strlen($body) > $maxBytes) {
                throw new ConnectorException('s3_too_large', 'The S3 response exceeded the size cap.', 502);
            }

            return $body;
        }

        throw new ConnectorException('s3_unavailable', 'S3 is temporarily unavailable.', 502);
    }

    /**
     * Parses S3 ListObjectsV2 XML safely with LIBXML_NONET and without external entities.
     *
     * @return array{objects: array<int, array{key: string, last_modified: string, etag: string, size: int}>, is_truncated: bool, next_token: ?string}
     */
    public function parseListXml(string $xml): array
    {
        if (trim($xml) === '') {
            throw new ConnectorException('s3_bad_xml', 'S3 returned an empty XML response.', 502);
        }

        // Defense in depth: reject DOCTYPE/ENTITY declarations before XML parsing.
        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            throw new ConnectorException('s3_bad_xml', 'S3 XML response contained disallowed DTD declarations.', 502);
        }

        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }

        if ($doc === false) {
            throw new ConnectorException('s3_bad_xml', 'S3 returned invalid XML.', 502);
        }

        $ns = $doc->getNamespaces();
        $root = isset($ns['']) ? $doc->children($ns['']) : $doc;

        $isTruncated = strtolower(trim((string) ($root->IsTruncated ?? 'false'))) === 'true';
        $nextTokenRaw = trim((string) ($root->NextContinuationToken ?? ''));
        $nextToken = $nextTokenRaw !== '' ? $nextTokenRaw : null;

        $objects = [];
        foreach ($root->Contents ?? [] as $item) {
            $node = isset($ns['']) ? $item->children($ns['']) : $item;
            $key = (string) ($node->Key ?? '');
            if ($key === '') {
                continue;
            }

            $etag = trim((string) ($node->ETag ?? ''), "\"' \t\r\n");
            $objects[] = [
                'key' => $key,
                'last_modified' => trim((string) ($node->LastModified ?? '')),
                'etag' => $etag,
                'size' => (int) ($node->Size ?? 0),
            ];
        }

        return [
            'objects' => $objects,
            'is_truncated' => $isTruncated,
            'next_token' => $nextToken,
        ];
    }

    private function retryDelay(string $retryAfter, int $attempt): int
    {
        if (is_numeric(trim($retryAfter))) {
            return max(1, min(self::MAX_WAIT_EACH, (int) trim($retryAfter)));
        }

        return min(self::MAX_WAIT_EACH, 1 << $attempt);
    }

    private function sleepSeconds(int $seconds): void
    {
        if ($this->sleeper !== null) {
            ($this->sleeper)($seconds);

            return;
        }

        sleep($seconds);
    }
}
