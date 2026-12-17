<?php

declare(strict_types=1);

namespace App\Domain\HrIdentity;

use App\Domain\Microsoft\TextExcerpt;

/**
 * Pure validation, strict host allow-lists, minimal field maps, and PII column filtering
 * for Workday, Darwinbox, Okta, and Microsoft Entra ID.
 */
final class HrIdentityRules
{
    public const SERVICES = ['workday', 'darwinbox', 'okta', 'entra'];

    public const WORKDAY_AUTH_TYPES = ['basic', 'bearer'];

    /** Strictly allowed target keys for Workday RaaS column mapping. */
    public const WORKDAY_FIELDS = [
        'worker_id',
        'name',
        'department',
        'job_title',
        'location',
        'status',
        'hire_date',
    ];

    /** Strictly allowed target keys for Darwinbox employee-master column mapping. */
    public const DARWINBOX_FIELDS = [
        'employee_id',
        'name',
        'department',
        'designation',
        'location',
        'status',
        'date_of_joining',
    ];

    /**
     * PII/sensitive column patterns that must never be surfaced in preview samples or mapped.
     */
    private const PII_COLUMN_PATTERN = '/(^|_|-)(e?mail|mail|phone|mobile|tel|telephone|cell|ssn|social_security|national_id|tax_id|tin|pan|aadhaar|passport|driver_license|salary|compensation|pay|wage|bonus|ctc|stipend|bank|iban|routing|account_no|password|passcode|secret|token|pin|dob|birth|date_of_birth|home_address|street|zip|postal|emergency|medical|health|marital|religion|ethnicity|gender|upn|user_principal_name|recovery)(_|-|$)/i';

    private const PII_EXACT_NAMES = [
        'email', 'mail', 'emailaddress', 'workemail', 'personalemail', 'mobilephone', 'businessphones',
        'phone', 'phonenumber', 'homephone', 'ssn', 'nationalid', 'salary', 'compensation', 'basesalary',
        'password', 'userprincipalname', 'recoveryquestion', 'recovery_question', 'dateofbirth', 'dob',
        'homeaddress', 'streetaddress', 'bankaccount', 'iban', 'pan', 'aadhaar', 'passportnumber',
    ];

    public static function assertService(string $service): string
    {
        $s = strtolower(trim($service));

        if (! in_array($s, self::SERVICES, true)) {
            throw new HrIdentityException('unknown_service', 'Unknown HR & Identity connector.', 404);
        }

        return $s;
    }

    /**
     * Validates a Workday REST/RaaS custom-report URL:
     * HTTPS only, no userinfo, no fragment, host MUST match *.workday.com or *.myworkday.com.
     *
     * @return array{scheme: string, host: string, port: int, path: string, query: string, normalized: string}
     */
    public static function parseWorkdayUrl(string $url): array
    {
        $p = self::parseHttpsBase($url, true);
        $host = $p['host'];

        if (preg_match('/^(?:[a-z0-9-]+\.)+(?:workday\.com|myworkday\.com)$/i', $host) !== 1) {
            throw new HrIdentityException(
                'bad_url',
                'Workday URL host must end with .workday.com or .myworkday.com.',
            );
        }

        if ($p['path'] === '' || $p['path'] === '/') {
            throw new HrIdentityException(
                'bad_url',
                'Enter the full Workday REST or RaaS custom-report URL path.',
            );
        }

        return $p;
    }

    /**
     * Validates a Darwinbox tenant URL:
     * HTTPS only, no userinfo, no query or fragment, host MUST match *.darwinbox.in or *.darwinbox.com.
     *
     * @return array{scheme: string, host: string, port: int, path: string, query: string, normalized: string}
     */
    public static function parseDarwinboxUrl(string $url): array
    {
        $p = self::parseHttpsBase($url, false);
        $host = $p['host'];

        if (preg_match('/^(?:[a-z0-9-]+\.)+(?:darwinbox\.in|darwinbox\.com)$/i', $host) !== 1) {
            throw new HrIdentityException(
                'bad_url',
                'Darwinbox host must match *.darwinbox.in or *.darwinbox.com.',
            );
        }

        return [
            'scheme' => 'https',
            'host' => $host,
            'port' => $p['port'],
            'path' => '',
            'query' => '',
            'normalized' => 'https://'.$host.($p['port'] !== 443 ? ':'.$p['port'] : ''),
        ];
    }

    /**
     * Validates an Okta org URL:
     * HTTPS only, no userinfo, no query/fragment, host MUST match <org>.(okta.com|oktapreview.com|okta-emea.com).
     *
     * @return array{scheme: string, host: string, port: int, path: string, query: string, normalized: string}
     */
    public static function parseOktaUrl(string $url): array
    {
        $p = self::parseHttpsBase($url, false);
        $host = $p['host'];

        if (preg_match('/^[a-z0-9-]+\.(?:okta\.com|oktapreview\.com|okta-emea\.com)$/i', $host) !== 1) {
            throw new HrIdentityException(
                'bad_url',
                'Okta org URL must match https://<org>.okta.com, .oktapreview.com, or .okta-emea.com.',
            );
        }

        if ($p['path'] !== '' && $p['path'] !== '/') {
            throw new HrIdentityException(
                'bad_url',
                'Enter the Okta organization root URL without a path (e.g. https://acme.okta.com).',
            );
        }

        return [
            'scheme' => 'https',
            'host' => $host,
            'port' => $p['port'],
            'path' => '',
            'query' => '',
            'normalized' => 'https://'.$host.($p['port'] !== 443 ? ':'.$p['port'] : ''),
        ];
    }

    /**
     * Validates pagination next URLs (Okta Link header / Graph @odata.nextLink).
     * Host must strictly match the expected host, HTTPS only, no userinfo.
     */
    public static function validatePaginationUrl(string $url, string $expectedHost): string
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > 2000 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw new HrIdentityException('bad_pagination_url', 'Upstream returned an invalid pagination URL.', 502);
        }

        $p = parse_url($url);

        if ($p === false || ! isset($p['scheme'], $p['host'])) {
            throw new HrIdentityException('bad_pagination_url', 'Upstream returned a malformed pagination URL.', 502);
        }

        if (strtolower($p['scheme']) !== 'https') {
            throw new HrIdentityException('bad_pagination_url', 'Upstream pagination URL must use https.', 502);
        }

        if (isset($p['user']) || isset($p['pass']) || str_contains(explode('/', substr($url, 8), 2)[0], '@')) {
            throw new HrIdentityException('bad_pagination_url', 'Upstream pagination URL must not contain credentials.', 502);
        }

        $host = strtolower((string) $p['host']);

        if ($host !== strtolower($expectedHost)) {
            throw new HrIdentityException('bad_pagination_url', 'Pagination link host does not match the configured host.', 502);
        }

        $port = (int) ($p['port'] ?? 443);

        if ($port !== 443) {
            throw new HrIdentityException('bad_pagination_url', 'Pagination link must use standard HTTPS port 443.', 502);
        }

        $path = (string) ($p['path'] ?? '/');

        if (preg_match('#(^|/)\.\.?(/|$)#', $path)) {
            throw new HrIdentityException('bad_pagination_url', 'Pagination link path contains invalid segments.', 502);
        }

        return $url;
    }

    /**
     * Validates and sanitizes field_map for Workday or Darwinbox.
     * Only the strictly minimal allowed target keys are accepted.
     *
     * @param  array<string, mixed>  $rawMap
     * @return array<string, string>
     */
    public static function validateFieldMap(string $service, array $rawMap, bool $requireId = false): array
    {
        $allowed = match ($service) {
            'workday' => self::WORKDAY_FIELDS,
            'darwinbox' => self::DARWINBOX_FIELDS,
            default => throw new HrIdentityException('bad_field_map', 'Field mapping is only supported for Workday and Darwinbox.'),
        };

        $clean = [];

        foreach ($rawMap as $target => $sourceCol) {
            $targetKey = trim((string) $target);

            if (! in_array($targetKey, $allowed, true)) {
                throw new HrIdentityException(
                    'bad_field_map',
                    'Unsupported target field "'.$targetKey.'". Only minimal organizational fields are allowed: '.implode(', ', $allowed).'.',
                );
            }

            if ($sourceCol === null || $sourceCol === '') {
                continue;
            }

            if (! is_string($sourceCol)) {
                throw new HrIdentityException('bad_field_map', 'Mapped source column for "'.$targetKey.'" must be a string.');
            }

            $col = trim($sourceCol);

            if ($col === '') {
                continue;
            }

            if (strlen($col) > 150 || preg_match('/[\x00-\x1F\x7F]/', $col)) {
                throw new HrIdentityException('bad_field_map', 'Source column name for "'.$targetKey.'" is not valid.');
            }

            if (self::isPiiColumn($col)) {
                throw new HrIdentityException(
                    'pii_column_forbidden',
                    'Column "'.$col.'" appears to contain sensitive PII (email, phone, compensation, SSN, or credentials) and cannot be mapped.',
                );
            }

            $clean[$targetKey] = $col;
        }

        $idKey = $service === 'workday' ? 'worker_id' : 'employee_id';

        if ($requireId && empty($clean[$idKey])) {
            throw new HrIdentityException('bad_field_map', 'Map the required "'.$idKey.'" field before saving or syncing.');
        }

        return $clean;
    }

    public static function isPiiColumn(string $name): bool
    {
        $compact = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $name));

        if (in_array($compact, self::PII_EXACT_NAMES, true)) {
            return true;
        }

        return preg_match(self::PII_COLUMN_PATTERN, $name) === 1;
    }

    /**
     * Filters out PII-named columns from raw upstream preview records.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, string>
     */
    public static function sanitizePreviewRow(array $record): array
    {
        $out = [];

        foreach ($record as $k => $v) {
            $key = trim((string) $k);

            if ($key === '' || self::isPiiColumn($key)) {
                continue;
            }

            if (is_array($v)) {
                continue;
            }

            $val = is_bool($v) ? ($v ? 'true' : 'false') : (is_scalar($v) ? (string) $v : '');
            $out[$key] = TextExcerpt::clip($val, 200);
        }

        return $out;
    }

    /**
     * Extracts safe, non-PII column names from upstream records for field-mapping UI.
     *
     * @param  array<int, array<string, mixed>>  $records
     * @return array<int, string>
     */
    public static function extractSafeColumns(array $records): array
    {
        $cols = [];

        foreach (array_slice($records, 0, 10) as $rec) {
            if (! is_array($rec)) {
                continue;
            }

            foreach ($rec as $k => $v) {
                $key = trim((string) $k);

                if ($key === '' || self::isPiiColumn($key) || is_array($v)) {
                    continue;
                }

                $cols[$key] = true;
            }
        }

        return array_keys($cols);
    }

    /** GUID, domain name, or common|organizations|consumers. */
    public static function validDirectory(string $directory): bool
    {
        if (in_array($directory, ['common', 'organizations', 'consumers'], true)) {
            return true;
        }

        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $directory) === 1) {
            return true;
        }

        return strlen($directory) <= 253
            && preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/', $directory) === 1;
    }

    /** @return array{scheme: string, host: string, port: int, path: string, query: string, normalized: string} */
    private static function parseHttpsBase(string $url, bool $allowQuery): array
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > 500 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw new HrIdentityException('bad_url', 'Enter a valid https:// URL.');
        }

        $p = parse_url($url);

        if ($p === false || ! isset($p['scheme'], $p['host'])) {
            throw new HrIdentityException('bad_url', 'Enter a valid https:// URL.');
        }

        if (strtolower($p['scheme']) !== 'https') {
            throw new HrIdentityException('bad_url', 'Only https:// URLs are allowed.');
        }

        if (isset($p['user']) || isset($p['pass']) || str_contains(explode('/', substr($url, 8), 2)[0], '@')) {
            throw new HrIdentityException('bad_url', 'The URL must not contain credentials. Use the authentication fields.');
        }

        if (isset($p['fragment'])) {
            throw new HrIdentityException('bad_url', 'The URL must not contain a fragment (#).');
        }

        if (! $allowQuery && isset($p['query'])) {
            throw new HrIdentityException('bad_url', 'The base URL must not contain a query string.');
        }

        $port = (int) ($p['port'] ?? 443);

        if ($port < 1 || $port > 65535) {
            throw new HrIdentityException('bad_url', 'The URL port is not valid.');
        }

        $path = (string) ($p['path'] ?? '');

        if (preg_match('#(^|/)\.\.?(/|$)#', $path)) {
            throw new HrIdentityException('bad_url', 'The URL path must not contain . or .. segments.');
        }

        $host = strtolower((string) $p['host']);
        $query = isset($p['query']) ? (string) $p['query'] : '';
        $normalized = 'https://'.$host.($port !== 443 ? ':'.$port : '').$path.($query !== '' ? '?'.$query : '');

        return [
            'scheme' => 'https',
            'host' => $host,
            'port' => $port,
            'path' => $path,
            'query' => $query,
            'normalized' => $normalized,
        ];
    }
}
