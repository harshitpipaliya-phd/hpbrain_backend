<?php

declare(strict_types=1);

namespace App\Domain\RestConnector;

/**
 * Input rules for a REST connection. Each check returns a safe, user-facing
 * message, or null when the value is acceptable. Nothing here touches the network:
 * the live destination check (DNS, private ranges) is NetworkGuard's, at request time.
 */
final class RestRules
{
    /** Headers a caller may never set: they would let a saved connection smuggle requests or spoof the origin. */
    private const FORBIDDEN_HEADERS = [
        'host', 'content-length', 'content-type', 'transfer-encoding', 'connection', 'upgrade', 'te', 'trailer', 'expect',
        'keep-alive', 'proxy-authorization', 'proxy-connection', 'proxy-authenticate', 'cookie', 'set-cookie', 'origin', 'referer',
        'forwarded', 'x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto', 'x-real-ip', 'via', 'accept-encoding', 'range', 'user-agent',
    ];

    public const AUTH_TYPES = ['none', 'bearer', 'api_key_header', 'basic'];

    public const PAGINATION_TYPES = ['none', 'page', 'offset', 'cursor'];

    /** @return array{scheme: string, host: string, port: int, path: string}|string  parsed parts, or an error message */
    public static function parseBaseUrl(string $url): array|string
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > 500 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return 'Enter a valid https URL.';
        }

        $p = parse_url($url);

        if ($p === false || ! isset($p['scheme'], $p['host'])) {
            return 'Enter a valid https URL, for example https://api.example.com/v1.';
        }

        if (strtolower($p['scheme']) !== 'https') {
            return 'Only https:// URLs are allowed.';
        }

        if (isset($p['user']) || isset($p['pass']) || str_contains(explode('/', substr($url, 8), 2)[0], '@')) {
            return 'The URL must not contain a username or password. Use the authentication settings instead.';
        }

        if (isset($p['query']) || isset($p['fragment'])) {
            return 'The base URL must not contain a query string or fragment. Put query parameters in the query parameter list.';
        }

        $port = (int) ($p['port'] ?? 443);

        if ($port < 1 || $port > 65535) {
            return 'The port is not valid.';
        }

        $path = (string) ($p['path'] ?? '');

        if (preg_match('#(^|/)\.\.?(/|$)#', $path)) {
            return 'The URL path must not contain . or .. segments.';
        }

        return ['scheme' => 'https', 'host' => strtolower((string) $p['host']), 'port' => $port, 'path' => rtrim($path, '/')];
    }

    public static function baseUrl(string $url): ?string
    {
        $r = self::parseBaseUrl($url);

        return is_string($r) ? $r : null;
    }

    public static function requestPath(string $path): ?string
    {
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || strlen($path) > 500
            || preg_match('/[\x00-\x20\x7f\\\\?#]/', $path) || preg_match('#(^|/)\.\.?(/|$)#', $path)) {
            return 'The path must start with a single "/", contain no spaces, "?", "#", backslashes or ".." segments. Put query parameters in the query parameter list.';
        }

        return null;
    }

    public static function headerName(string $name): ?string
    {
        if (! preg_match('/^[A-Za-z0-9-]{1,100}$/', $name)) {
            return 'A header name may contain only letters, digits and hyphens.';
        }

        $l = strtolower($name);

        if (in_array($l, self::FORBIDDEN_HEADERS, true) || str_starts_with($l, 'x-eb-') || str_starts_with($l, 'sec-')) {
            return 'That header name is reserved and cannot be used.';
        }

        return null;
    }

    /** A dot-separated path such as data.items; '' allowed only when $allowEmpty. */
    public static function dotPath(string $path, bool $allowEmpty): ?string
    {
        if ($path === '') {
            return $allowEmpty ? null : 'This field is required.';
        }

        if (strlen($path) > 200 || ! preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$/', $path)) {
            return 'Use letters, digits, "_" and "-", with "." between nested names (for example data.items).';
        }

        return null;
    }

    public static function paramName(string $name): ?string
    {
        return preg_match('/^[A-Za-z0-9_.\-\[\]]{1,64}$/', $name) ? null : 'A parameter name may contain only letters, digits and _ . - [ ].';
    }

    public static function columnName(string $name): ?string
    {
        if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $name) || str_starts_with(strtolower($name), '_src')) {
            return 'Column names start with a letter and use letters, digits and "_" (max 64).';
        }

        return null;
    }

    /** @param array<mixed> $params */
    public static function queryParams(array $params): ?string
    {
        if (count($params) > 20) {
            return 'At most 20 query parameters are allowed.';
        }

        foreach ($params as $k => $v) {
            if (! is_string($k) || self::paramName($k) !== null || ! (is_scalar($v) || $v === null) || strlen((string) $v) > 500) {
                return 'Query parameters must be simple name/value pairs.';
            }
        }

        return null;
    }

    /** @param array<mixed> $fieldMap */
    public static function fieldMap(array $fieldMap): ?string
    {
        if (count($fieldMap) > (int) config('brain.rest_connector.max_field_map', 40)) {
            return 'At most '.(int) config('brain.rest_connector.max_field_map', 40).' fields can be stored.';
        }

        $seen = [];

        foreach ($fieldMap as $src => $col) {
            if (! is_string($src) || self::dotPath($src, false) !== null) {
                return 'A source field name is not valid: "'.mb_substr((string) $src, 0, 40).'".';
            }

            if (! is_string($col) || ($e = self::columnName($col)) !== null) {
                return 'Column name for "'.$src.'": '.($e ?? 'must be text.');
            }

            if (isset($seen[strtolower($col)])) {
                return 'Two fields map to the same column "'.$col.'".';
            }

            $seen[strtolower($col)] = true;
        }

        return null;
    }

    /**
     * Normalised pagination parameters for a type, or an error message.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>|string
     */
    public static function paginationParams(string $type, array $in): array|string
    {
        $out = [];

        foreach (['page_param', 'size_param', 'offset_param', 'limit_param', 'cursor_param'] as $k) {
            if (isset($in[$k]) && $in[$k] !== '') {
                if (! is_string($in[$k]) || self::paramName($in[$k]) !== null) {
                    return 'Pagination "'.$k.'" is not a valid parameter name.';
                }

                $out[$k] = $in[$k];
            }
        }

        if (isset($in['next_cursor_path']) && $in['next_cursor_path'] !== '') {
            if (! is_string($in['next_cursor_path']) || self::dotPath($in['next_cursor_path'], false) !== null) {
                return 'The next-cursor path is not valid.';
            }

            $out['next_cursor_path'] = $in['next_cursor_path'];
        }

        foreach (['page_size' => [1, 1000], 'start' => [0, 1000000]] as $k => [$lo, $hi]) {
            if (isset($in[$k]) && $in[$k] !== '') {
                if (! is_numeric($in[$k]) || (int) $in[$k] < $lo || (int) $in[$k] > $hi) {
                    return 'Pagination "'.$k.'" must be a number between '.$lo.' and '.$hi.'.';
                }

                $out[$k] = (int) $in[$k];
            }
        }

        if (isset($in['since_param']) && $in['since_param'] !== '') {
            if (! is_string($in['since_param']) || self::paramName($in['since_param']) !== null) {
                return 'The "since" parameter name is not valid.';
            }

            $out['since_param'] = $in['since_param'];
        }

        if ($type === 'cursor' && ! isset($out['next_cursor_path'])) {
            return 'Cursor pagination needs the path to the next cursor in the response.';
        }

        return $out;
    }
}
