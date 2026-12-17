<?php

declare(strict_types=1);

namespace App\Domain\AnalyticsConnectors;

use App\Domain\DatabaseConnector\ConnectorException;

/**
 * Pure validation, SSRF-domain, SQL read-only, and credential-shape rules for Group 6 Analytics Connectors.
 */
final class AnalyticsRules
{
    /** @var array<int, string> */
    public const SERVICES = ['snowflake', 'bigquery', 'powerbi', 'tableau'];

    public const SNOWFLAKE_ACCOUNT_REGEX = '/^[A-Za-z0-9][A-Za-z0-9_-]{1,62}(\.[A-Za-z0-9_-]{1,32})?$/';

    public const POWERBI_API_BASE = 'https://api.powerbi.com/v1.0/myorg';

    public const GOOGLE_TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const BIGQUERY_SCOPE = 'https://www.googleapis.com/auth/bigquery.readonly';

    public const BIGQUERY_API_BASE = 'https://bigquery.googleapis.com/bigquery/v2';

    /** @var array<int, string> */
    public const ALLOWED_COLUMN_MAP_TARGETS = [
        'external_ref',
        'subject_ref',
        'measure',
        'measure_unit',
        'quantity',
        'evidence_timestamp',
        'owner',
        'category',
        'sub_category',
        'state',
        'title',
    ];

    /** @var array<int, string> */
    private const FORBIDDEN_SQL_KEYWORDS = [
        'INSERT', 'UPDATE', 'DELETE', 'DROP', 'ALTER', 'CREATE', 'TRUNCATE',
        'MERGE', 'REPLACE', 'CALL', 'EXEC', 'EXECUTE', 'GRANT', 'REVOKE',
        'COPY', 'PUT', 'GET', 'USE', 'SET', 'COMMIT', 'ROLLBACK', 'BEGIN',
        'EXPORT', 'LOAD', 'ATTACH', 'DETACH', 'UNLOAD', 'RENAME',
    ];

    public static function assertService(string $service): string
    {
        $s = strtolower(trim($service));

        if (! in_array($s, self::SERVICES, true)) {
            throw new ConnectorException('unknown_service', 'Unsupported analytics connector service.', 404);
        }

        return $s;
    }

    public static function assertSnowflakeAccount(string $account): string
    {
        $trimmed = trim($account);

        if ($trimmed === '' || preg_match(self::SNOWFLAKE_ACCOUNT_REGEX, $trimmed) !== 1) {
            throw new ConnectorException(
                'invalid_snowflake_account',
                'Enter a valid Snowflake account identifier (letters, digits, hyphens, underscores, and an optional region/cloud suffix).',
                422,
            );
        }

        return $trimmed;
    }

    public static function snowflakeHost(string $account): string
    {
        return strtolower(self::assertSnowflakeAccount($account)).'.snowflakecomputing.com';
    }

    public static function validSqlIdentifier(string $ident): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_$]{0,127}$/', $ident) === 1;
    }

    public static function validColumnName(string $col): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/', $col) === 1;
    }

    public static function quoteSnowflakeIdentifier(string $ident): string
    {
        if (! self::validSqlIdentifier($ident)) {
            throw new ConnectorException('invalid_identifier', 'SQL identifier contains unsupported characters.');
        }

        return '"'.$ident.'"';
    }

    public static function validBigQueryId(string $id): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,255}$/', $id) === 1;
    }

    public static function quoteBigQueryIdentifier(string $ident): string
    {
        if (! self::validBigQueryId($ident)) {
            throw new ConnectorException('invalid_identifier', 'BigQuery identifier contains unsupported characters.');
        }

        return '`'.$ident.'`';
    }

    /**
     * Strict read-only SQL check: single SELECT (or WITH ... SELECT) statement only,
     * no semicolons, no SQL comments, and no DDL/DML/session-mutating keywords.
     */
    public static function assertReadOnlySelectSql(string $sql): string
    {
        $trimmed = trim($sql);

        if ($trimmed === '') {
            throw new ConnectorException('readonly_sql_violation', 'A SELECT query is required.');
        }

        if (str_contains($trimmed, ';') || str_contains($trimmed, '--') || str_contains($trimmed, '/*') || str_contains($trimmed, '*/')) {
            throw new ConnectorException('readonly_sql_violation', 'Only a single SELECT statement without comments or semicolons is permitted.');
        }

        if (preg_match('/^(SELECT|WITH)\b/i', $trimmed) !== 1) {
            throw new ConnectorException('readonly_sql_violation', 'Only SELECT queries are permitted (read-only enforcement).');
        }

        // Strip single-quoted string literals before checking for DDL/DML keywords.
        $withoutStrings = preg_replace("/'(?:''|[^'])*'/", "''", $trimmed) ?? $trimmed;
        $pattern = '/\b('.implode('|', self::FORBIDDEN_SQL_KEYWORDS).')\b/i';

        if (preg_match($pattern, $withoutStrings, $m) === 1) {
            throw new ConnectorException(
                'readonly_sql_violation',
                'Non-read-only SQL keyword "'.strtoupper($m[1]).'" is not permitted.',
            );
        }

        return $trimmed;
    }

    /**
     * Validate and extract required fields from a Google Cloud Service Account JSON key.
     *
     * @return array{client_email: string, private_key: string, project_id: string}
     */
    public static function parseServiceAccountJson(string $raw): array
    {
        $decoded = json_decode(trim($raw), true);

        if (! is_array($decoded)) {
            throw new ConnectorException('invalid_service_account', 'Service account key must be valid JSON.');
        }

        $email = trim((string) ($decoded['client_email'] ?? ''));
        $privateKey = trim((string) ($decoded['private_key'] ?? ''));
        $projectId = trim((string) ($decoded['project_id'] ?? ''));

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ConnectorException('invalid_service_account', 'Service account JSON must contain a valid client_email.');
        }

        if ($privateKey === '' || ! str_contains($privateKey, 'PRIVATE KEY')) {
            throw new ConnectorException('invalid_service_account', 'Service account JSON must contain a valid PEM private_key.');
        }

        if ($projectId === '' || preg_match('/^[a-z0-9][a-z0-9:.-]{1,62}$/i', $projectId) !== 1) {
            throw new ConnectorException('invalid_service_account', 'Service account JSON must contain a valid project_id.');
        }

        return [
            'client_email' => $email,
            'private_key' => $privateKey,
            'project_id' => $projectId,
        ];
    }

    /**
     * @return array{scheme: string, host: string, port: int, path: string}|string
     */
    public static function parseTableauServerUrl(string $url): array|string
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > 500 || preg_match('/[\s\x00-\x1F]/', $url)) {
            return 'Enter a valid HTTPS Tableau Server or Tableau Cloud URL.';
        }

        $p = parse_url($url);

        if (! is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            return 'Enter a full URL starting with https://.';
        }

        if (strtolower((string) $p['scheme']) !== 'https') {
            return 'Tableau Server URL must use HTTPS.';
        }

        if (isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) {
            return 'Tableau Server URL must not include credentials, query parameters, or fragments.';
        }

        $host = strtolower((string) $p['host']);
        $port = isset($p['port']) ? (int) $p['port'] : 443;

        if ($port < 1 || $port > 65535) {
            return 'Tableau Server port is out of range.';
        }

        $path = rtrim((string) ($p['path'] ?? ''), '/');

        if ($path !== '' && str_contains($path, '..')) {
            return 'Tableau Server URL path is not valid.';
        }

        return [
            'scheme' => 'https',
            'host' => $host,
            'port' => $port,
            'path' => $path,
        ];
    }

    public static function normaliseTableauUrl(string $url): string
    {
        $parts = self::parseTableauServerUrl($url);

        if (is_string($parts)) {
            return trim($url);
        }

        return 'https://'.$parts['host'].($parts['port'] !== 443 ? ':'.$parts['port'] : '').$parts['path'];
    }

    public static function validTableauApiVersion(string $version): bool
    {
        return preg_match('/^\d+\.\d+$/', trim($version)) === 1;
    }

    public static function validDirectory(string $directory): bool
    {
        $d = trim($directory);

        if (in_array($d, ['organizations', 'common', 'consumers'], true)) {
            return true;
        }

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $d) === 1) {
            return true;
        }

        return preg_match('/^[a-z0-9][a-z0-9.-]{1,250}\.[a-z]{2,}$/i', $d) === 1;
    }

    /**
     * Validate table column mapping for Snowflake and BigQuery.
     * Requires `external_ref` and `subject_ref`; `measure` and all other fields are optional.
     *
     * @param  array<string, mixed>  $map
     */
    public static function validateColumnMap(array $map): ?string
    {
        if (empty($map['external_ref']) || ! is_string($map['external_ref'])) {
            return 'Map the external_ref column before syncing.';
        }

        if (empty($map['subject_ref']) || ! is_string($map['subject_ref'])) {
            return 'Map the subject_ref column before syncing.';
        }

        foreach ($map as $canonical => $sourceCol) {
            if (! in_array((string) $canonical, self::ALLOWED_COLUMN_MAP_TARGETS, true)) {
                return 'Unsupported target mapping field: '.$canonical.'.';
            }

            if ($sourceCol === null || $sourceCol === '') {
                continue;
            }

            if (! is_string($sourceCol) || ! self::validColumnName(trim($sourceCol))) {
                return 'Invalid source column name for '.$canonical.'.';
            }
        }

        return null;
    }
}
