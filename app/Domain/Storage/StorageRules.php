<?php

declare(strict_types=1);

namespace App\Domain\Storage;

/**
 * Pure input validation rules for Amazon S3 and Local File System connectors.
 * Each check returns a safe user-facing error message, or null when valid.
 */
final class StorageRules
{
    public const SERVICES = ['s3', 'localfs'];

    public static function bucket(string $bucket): ?string
    {
        $bucket = trim($bucket);

        if (strlen($bucket) < 3 || strlen($bucket) > 63) {
            return 'Bucket name must be between 3 and 63 characters.';
        }

        if (! preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket) || str_contains($bucket, '..')) {
            return 'Bucket name may only contain lowercase letters, digits, dots and hyphens.';
        }

        if (filter_var($bucket, FILTER_VALIDATE_IP)) {
            return 'Bucket name must not be an IP address.';
        }

        return null;
    }

    public static function region(string $region): ?string
    {
        $region = trim($region);

        if (! preg_match('/^[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?$/', $region)) {
            return 'Enter a valid AWS region such as us-east-1 or ap-south-1.';
        }

        return null;
    }

    public static function prefix(string $prefix): ?string
    {
        if ($prefix === '') {
            return null;
        }

        if (strlen($prefix) > 500 || preg_match('/[\x00-\x1F\x7F\\\\]/', $prefix) || preg_match('#(^|/)\.\.?(/|$)#', $prefix)) {
            return 'Prefix must not contain control characters, backslashes, or "." / ".." segments.';
        }

        return null;
    }

    /** @return array{scheme: string, host: string, port: int, path: string}|string */
    public static function parseCustomEndpoint(string $endpoint): array|string
    {
        $endpoint = trim($endpoint);

        if ($endpoint === '' || strlen($endpoint) > 500 || preg_match('/[\x00-\x20\x7f\\\\]/', $endpoint)) {
            return 'Enter a valid https:// endpoint URL.';
        }

        $p = parse_url($endpoint);

        if ($p === false || ! isset($p['scheme'], $p['host'])) {
            return 'Enter a valid https:// endpoint URL, for example https://s3.example.com.';
        }

        if (strtolower($p['scheme']) !== 'https') {
            return 'Custom S3 endpoints must use https://.';
        }

        if (isset($p['user']) || isset($p['pass']) || str_contains(explode('/', substr($endpoint, 8), 2)[0], '@')) {
            return 'The endpoint URL must not contain a username or password.';
        }

        if (isset($p['query']) || isset($p['fragment'])) {
            return 'The endpoint URL must not contain a query string or fragment.';
        }

        $port = (int) ($p['port'] ?? 443);

        if ($port < 1 || $port > 65535) {
            return 'The endpoint port is not valid.';
        }

        $path = (string) ($p['path'] ?? '');

        if (preg_match('#(^|/)\.\.?(/|$)#', $path)) {
            return 'The endpoint path must not contain . or .. segments.';
        }

        return ['scheme' => 'https', 'host' => strtolower((string) $p['host']), 'port' => $port, 'path' => rtrim($path, '/')];
    }

    public static function customEndpoint(?string $endpoint): ?string
    {
        if ($endpoint === null || trim($endpoint) === '') {
            return null;
        }

        $r = self::parseCustomEndpoint($endpoint);

        return is_string($r) ? $r : null;
    }

    public static function accessKeyId(string $key): ?string
    {
        $key = trim($key);

        if (! preg_match('/^[A-Za-z0-9_\/+=-]{4,128}$/', $key)) {
            return 'Enter a valid Access Key ID (4 to 128 characters).';
        }

        return null;
    }

    public static function secretAccessKey(string $secret): ?string
    {
        if (strlen($secret) < 8 || strlen($secret) > 256 || preg_match('/[\x00-\x1F\x7F]/', $secret)) {
            return 'Enter a valid Secret Access Key (8 to 256 characters, single line).';
        }

        return null;
    }

    /**
     * Validates a relative subpath under an allowed root directory.
     * Rejects null bytes, control chars, leading slashes, Windows drive letters (C:),
     * UNC/backslashes (\\), and "." / ".." traversal segments.
     */
    public static function subpath(string $subpath): ?string
    {
        if ($subpath === '') {
            return null;
        }

        if (strlen($subpath) > 500) {
            return 'Subpath must be at most 500 characters.';
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $subpath)) {
            return 'Subpath contains invalid control characters or null bytes.';
        }

        if (str_contains($subpath, '\\') || str_starts_with($subpath, '/') || preg_match('/^[A-Za-z]:/', $subpath) || preg_match('/[A-Za-z]:/', $subpath)) {
            return 'Subpath must be a relative path using "/" with no drive letters, UNC paths, or leading slashes.';
        }

        if (str_contains($subpath, '//')) {
            return 'Subpath must not contain empty path segments ("//").';
        }

        foreach (explode('/', trim($subpath, '/')) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return 'Subpath must not contain "." or ".." path traversal segments.';
            }
        }

        return null;
    }
}
