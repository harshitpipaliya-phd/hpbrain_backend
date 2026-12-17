<?php

declare(strict_types=1);

namespace App\Domain\CatalogLineageGithub;

/**
 * Input and URL validation rules for Group 7 connectors (Atlan, OpenMetadata,
 * dbt Cloud, OpenLineage, GitHub). Pure validation — live DNS/IP SSRF enforcement
 * happens in NetworkGuard via ClgHttpClient.
 */
final class ClgRules
{
    public const SERVICE_ATLAN = 'atlan';
    public const SERVICE_OPENMETADATA = 'openmetadata';
    public const SERVICE_DBT = 'dbt';
    public const SERVICE_OPENLINEAGE = 'openlineage';
    public const SERVICE_GITHUB = 'github';

    /** @var array<int, string> */
    public const SERVICES = [
        self::SERVICE_ATLAN,
        self::SERVICE_OPENMETADATA,
        self::SERVICE_DBT,
        self::SERVICE_OPENLINEAGE,
        self::SERVICE_GITHUB,
    ];

    /** @var array<string, array<int, string>> */
    public const GROUPS = [
        'catalog' => [self::SERVICE_ATLAN, self::SERVICE_OPENMETADATA],
        'lineage' => [self::SERVICE_DBT, self::SERVICE_OPENLINEAGE],
        'github' => [self::SERVICE_GITHUB],
    ];

    /** @var array<int, string> */
    public const OPENMETADATA_ENTITIES = ['tables', 'dashboards', 'pipelines'];

    public const GITHUB_DEFAULT_URL = 'https://api.github.com';

    /** @return array{scheme: string, host: string, port: int, path: string}|string */
    public static function parseHttpsUrl(string $url): array|string
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > 500 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return 'Enter a valid https URL.';
        }

        $p = parse_url($url);

        if ($p === false || ! isset($p['scheme'], $p['host'])) {
            return 'Enter a valid https URL.';
        }

        if (strtolower($p['scheme']) !== 'https') {
            return 'Only https:// URLs are allowed.';
        }

        if (isset($p['user']) || isset($p['pass']) || str_contains(explode('/', substr($url, 8), 2)[0], '@')) {
            return 'The URL must not contain a username or password.';
        }

        if (isset($p['query']) || isset($p['fragment'])) {
            return 'The base URL must not contain a query string or fragment.';
        }

        $port = (int) ($p['port'] ?? 443);

        if ($port < 1 || $port > 65535) {
            return 'The port is not valid.';
        }

        $path = (string) ($p['path'] ?? '');

        if (preg_match('#(^|/)\.\.?(/|$)#', $path)) {
            return 'The URL path must not contain . or .. segments.';
        }

        return [
            'scheme' => 'https',
            'host' => strtolower((string) $p['host']),
            'port' => $port,
            'path' => rtrim($path, '/'),
        ];
    }

    /** Atlan tenant URL MUST match https://<tenant>.atlan.com (no custom port, no sub-path). */
    public static function validateAtlanUrl(string $url): ?string
    {
        $p = self::parseHttpsUrl($url);

        if (is_string($p)) {
            return $p;
        }

        if ($p['port'] !== 443 || $p['path'] !== '') {
            return 'Atlan URL must be https://<tenant>.atlan.com with no path or custom port.';
        }

        if (! preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.atlan\.com$/', $p['host'])) {
            return 'Atlan URL must match https://<tenant>.atlan.com.';
        }

        return null;
    }

    /** OpenMetadata user-supplied HTTPS URL. */
    public static function validateOpenMetadataUrl(string $url): ?string
    {
        $p = self::parseHttpsUrl($url);

        return is_string($p) ? $p : null;
    }

    /** dbt Cloud URL must be https://cloud.getdbt.com or https://*.getdbt.com. */
    public static function validateDbtUrl(string $url): ?string
    {
        $p = self::parseHttpsUrl($url);

        if (is_string($p)) {
            return $p;
        }

        if ($p['port'] !== 443 || $p['path'] !== '') {
            return 'dbt Cloud URL must be https://cloud.getdbt.com or https://<region>.getdbt.com.';
        }

        if (! preg_match('/^(?:[a-z0-9-]+\.)*getdbt\.com$/', $p['host']) || $p['host'] === 'getdbt.com') {
            return 'dbt Cloud URL must match https://cloud.getdbt.com or https://<subdomain>.getdbt.com.';
        }

        return null;
    }

    /** GitHub API URL: defaults to https://api.github.com or optional GitHub Enterprise Server HTTPS URL. */
    public static function validateGitHubUrl(string $url): ?string
    {
        $p = self::parseHttpsUrl($url);

        return is_string($p) ? $p : null;
    }

    public static function normalizedBaseUrl(string $service, ?string $raw): ?string
    {
        if ($service === self::SERVICE_OPENLINEAGE) {
            return null;
        }

        $trimmed = trim((string) $raw);

        if ($service === self::SERVICE_GITHUB && $trimmed === '') {
            return self::GITHUB_DEFAULT_URL;
        }

        $p = self::parseHttpsUrl($trimmed);

        if (is_string($p)) {
            return $trimmed;
        }

        $base = 'https://'.$p['host'].($p['port'] !== 443 ? ':'.$p['port'] : '').$p['path'];

        if ($service === self::SERVICE_OPENMETADATA && str_ends_with($base, '/api/v1')) {
            $base = substr($base, 0, -7);
        }

        return $base;
    }

    public static function validateBaseUrl(string $service, ?string $url): ?string
    {
        return match ($service) {
            self::SERVICE_ATLAN => self::validateAtlanUrl((string) $url),
            self::SERVICE_OPENMETADATA => self::validateOpenMetadataUrl((string) $url),
            self::SERVICE_DBT => self::validateDbtUrl((string) $url),
            self::SERVICE_OPENLINEAGE => null,
            self::SERVICE_GITHUB => ($url === null || trim($url) === '') ? null : self::validateGitHubUrl($url),
            default => 'Unsupported service.',
        };
    }

    public static function validateSecret(string $secret): ?string
    {
        if ($secret === '') {
            return 'Enter the API token or secret.';
        }

        if (strlen($secret) > 2000 || preg_match('/[\r\n\x00]/', $secret)) {
            return 'The secret must be a single line of at most 2000 characters.';
        }

        return null;
    }

    public static function validateRepoFullName(string $repo): bool
    {
        if (strlen($repo) > 200 || str_contains($repo, '..')) {
            return false;
        }

        return preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $repo) === 1;
    }
}
