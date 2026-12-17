<?php

declare(strict_types=1);

namespace App\Domain\AnalyticsConnectors;

use App\Domain\DatabaseConnector\ConnectorException;

/**
 * Read-only Snowflake SQL API v2 client (`https://<account>.snowflakecomputing.com/api/v2/statements`).
 *
 * Security & read-only enforcement:
 * - Host is strictly derived from the validated account identifier (*.snowflakecomputing.com).
 * - Auth via Programmatic Access Token (PAT) or RS256 Key-Pair JWT (both sealed at rest).
 * - Every query executes under the caller's read-only role & warehouse, passes strict SELECT-only
 *   validation, enforces statement timeout, and caps results at LIMIT 10000.
 */
final class SnowflakeClient
{
    public function __construct(private readonly AnalyticsHttpClient $http)
    {
    }

    public function http(): AnalyticsHttpClient
    {
        return $this->http;
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array{ok: bool, status: int|null, account: string, sample: array<int, array<string, mixed>>}
     */
    public function test(array $conn, string $secret): array
    {
        $res = $this->executeSelect(
            $conn,
            $secret,
            'SELECT CURRENT_USER() AS CURRENT_USER, CURRENT_ROLE() AS CURRENT_ROLE, CURRENT_WAREHOUSE() AS CURRENT_WAREHOUSE',
            1,
        );

        return [
            'ok' => true,
            'status' => $this->http->lastStatus ?? 200,
            'account' => (string) $conn['account_or_url'],
            'sample' => $res['rows'],
        ];
    }

    /**
     * Discover tables & views via INFORMATION_SCHEMA.TABLES (and columns for a selected table).
     *
     * @param  array<string, mixed>  $conn
     * @return array{tables: array<int, array<string, mixed>>, columns: array<int, array<string, mixed>>}
     */
    public function discover(array $conn, string $secret, ?string $schemaFilter = null, ?string $tableFilter = null): array
    {
        $sql = "SELECT TABLE_CATALOG, TABLE_SCHEMA, TABLE_NAME, TABLE_TYPE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA != 'INFORMATION_SCHEMA' ORDER BY TABLE_SCHEMA, TABLE_NAME LIMIT 500";
        $res = $this->executeSelect($conn, $secret, $sql, 500);

        $tables = [];
        foreach ($res['rows'] as $row) {
            $tables[] = [
                'database' => (string) ($row['TABLE_CATALOG'] ?? $row['table_catalog'] ?? ''),
                'schema' => (string) ($row['TABLE_SCHEMA'] ?? $row['table_schema'] ?? ''),
                'name' => (string) ($row['TABLE_NAME'] ?? $row['table_name'] ?? ''),
                'type' => (string) ($row['TABLE_TYPE'] ?? $row['table_type'] ?? 'BASE TABLE'),
            ];
        }

        $cfg = (array) ($conn['config_json'] ?? []);
        $targetSchema = $schemaFilter ?: (string) ($cfg['schema'] ?? '');
        $targetTable = $tableFilter ?: (string) ($cfg['table'] ?? '');
        $columns = [];

        if ($targetTable !== '' && AnalyticsRules::validSqlIdentifier($targetTable)) {
            $bindings = ['1' => ['type' => 'TEXT', 'value' => $targetTable]];
            $colSql = 'SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ?';

            if ($targetSchema !== '' && AnalyticsRules::validSqlIdentifier($targetSchema)) {
                $colSql .= ' AND TABLE_SCHEMA = ?';
                $bindings['2'] = ['type' => 'TEXT', 'value' => $targetSchema];
            }

            $colSql .= ' ORDER BY ORDINAL_POSITION LIMIT 250';
            $colRes = $this->executeSelect($conn, $secret, $colSql, 250, $bindings);

            foreach ($colRes['rows'] as $col) {
                $columns[] = [
                    'name' => (string) ($col['COLUMN_NAME'] ?? $col['column_name'] ?? ''),
                    'data_type' => (string) ($col['DATA_TYPE'] ?? $col['data_type'] ?? ''),
                    'nullable' => strtoupper((string) ($col['IS_NULLABLE'] ?? $col['is_nullable'] ?? 'YES')) === 'YES',
                ];
            }
        }

        return ['tables' => $tables, 'columns' => $columns];
    }

    /**
     * Fetch rows from the user-chosen table/view with mapped columns and optional incremental watermark.
     *
     * @param  array<string, mixed>  $conn
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>, truncated: bool}
     */
    public function fetchMappedRows(array $conn, string $secret, ?string $sinceWatermark = null): array
    {
        $cfg = (array) ($conn['config_json'] ?? []);
        $database = trim((string) ($cfg['database'] ?? ''));
        $schema = trim((string) ($cfg['schema'] ?? ''));
        $table = trim((string) ($cfg['table'] ?? ''));
        $columnMap = (array) ($cfg['column_map'] ?? []);
        $watermarkCol = trim((string) ($cfg['watermark_column'] ?? ''));

        if ($table === '') {
            throw new ConnectorException('missing_table', 'Choose a Snowflake table or view before syncing.');
        }

        if (($err = AnalyticsRules::validateColumnMap($columnMap)) !== null) {
            throw new ConnectorException('invalid_column_map', $err);
        }

        $selectedCols = array_values(array_unique(array_filter(array_map(
            static fn ($v) => is_string($v) ? trim($v) : '',
            array_values($columnMap),
        ))));

        if ($watermarkCol !== '') {
            if (! AnalyticsRules::validColumnName($watermarkCol)) {
                throw new ConnectorException('invalid_identifier', 'Watermark column name is not valid.');
            }
            if (! in_array($watermarkCol, $selectedCols, true)) {
                $selectedCols[] = $watermarkCol;
            }
        }

        $quotedCols = implode(', ', array_map([AnalyticsRules::class, 'quoteSnowflakeIdentifier'], $selectedCols));
        $parts = [];
        if ($database !== '') {
            $parts[] = AnalyticsRules::quoteSnowflakeIdentifier($database);
        }
        if ($schema !== '') {
            $parts[] = AnalyticsRules::quoteSnowflakeIdentifier($schema);
        }
        $parts[] = AnalyticsRules::quoteSnowflakeIdentifier($table);
        $fqTable = implode('.', $parts);

        $maxRows = min(10000, max(1, (int) config('brain.analytics.snowflake_max_rows', 10000)));
        $sql = 'SELECT '.$quotedCols.' FROM '.$fqTable;
        $bindings = [];

        if ($watermarkCol !== '' && $sinceWatermark !== null && $sinceWatermark !== '') {
            $sql .= ' WHERE '.AnalyticsRules::quoteSnowflakeIdentifier($watermarkCol).' > ?';
            $bindings['1'] = ['type' => 'TEXT', 'value' => $sinceWatermark];
        }

        if ($watermarkCol !== '') {
            $sql .= ' ORDER BY '.AnalyticsRules::quoteSnowflakeIdentifier($watermarkCol).' ASC';
        }

        $sql .= ' LIMIT '.$maxRows;

        return $this->executeSelect($conn, $secret, $sql, $maxRows, $bindings);
    }

    /**
     * Execute a read-only SELECT statement through Snowflake SQL API v2.
     *
     * @param  array<string, mixed>  $conn
     * @param  array<string, array{type: string, value: string}>  $bindings
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>, truncated: bool}
     */
    public function executeSelect(array $conn, string $secret, string $sql, int $maxRows = 10000, array $bindings = []): array
    {
        $sql = AnalyticsRules::assertReadOnlySelectSql($sql);
        $cap = min(10000, max(1, $maxRows));
        $host = AnalyticsRules::snowflakeHost((string) ($conn['account_or_url'] ?? ''));
        $cfg = (array) ($conn['config_json'] ?? []);

        $role = trim((string) ($cfg['role'] ?? ''));
        $warehouse = trim((string) ($cfg['warehouse'] ?? ''));
        $database = trim((string) ($cfg['database'] ?? ''));
        $schema = trim((string) ($cfg['schema'] ?? ''));

        if ($role === '' || ! AnalyticsRules::validSqlIdentifier($role)) {
            throw new ConnectorException('missing_role', 'Snowflake requires a valid read-only role.');
        }

        if ($warehouse === '' || ! AnalyticsRules::validSqlIdentifier($warehouse)) {
            throw new ConnectorException('missing_warehouse', 'Snowflake requires a valid warehouse.');
        }

        if ($database !== '' && ! AnalyticsRules::validSqlIdentifier($database)) {
            throw new ConnectorException('invalid_identifier', 'Snowflake database name is invalid.');
        }

        if ($schema !== '' && ! AnalyticsRules::validSqlIdentifier($schema)) {
            throw new ConnectorException('invalid_identifier', 'Snowflake schema name is invalid.');
        }

        $timeout = (int) config('brain.analytics.snowflake_timeout_seconds', 30);
        $payload = [
            'statement' => $sql,
            'timeout' => $timeout,
            'warehouse' => $warehouse,
            'role' => $role,
            'parameters' => [
                'ROWS_PER_RESULTSET' => $cap,
                'STATEMENT_TIMEOUT_IN_SECONDS' => $timeout,
            ],
        ];

        if ($database !== '') {
            $payload['database'] = $database;
        }
        if ($schema !== '') {
            $payload['schema'] = $schema;
        }
        if ($bindings !== []) {
            $payload['bindings'] = $bindings;
        }

        $headers = $this->authHeaders($conn, $secret) + [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];

        $url = 'https://'.$host.'/api/v2/statements';
        $res = $this->http->request('POST', $url, $headers, $payload, false, $timeout + 5);
        $json = is_array($res['json']) ? $res['json'] : [];

        // Async statement (202 Accepted): poll handle until complete or timeout.
        if ($res['status'] === 202 && ! empty($json['statementHandle'])) {
            $handle = (string) $json['statementHandle'];
            $pollUrl = 'https://'.$host.'/api/v2/statements/'.rawurlencode($handle);

            for ($i = 0; $i < 10; $i++) {
                $pollRes = $this->http->request('GET', $pollUrl, $headers, null, false, $timeout + 5);
                $json = is_array($pollRes['json']) ? $pollRes['json'] : [];
                if ($pollRes['status'] === 200 && isset($json['resultSetMetaData'])) {
                    break;
                }
            }
        }

        $metaCols = array_map(
            static fn ($c) => (string) ($c['name'] ?? ''),
            (array) ($json['resultSetMetaData']['rowType'] ?? []),
        );
        $rawRows = (array) ($json['data'] ?? []);
        $rows = $this->mapRows($metaCols, $rawRows, $cap);
        $truncated = count($rawRows) > $cap;

        // Fetch additional partitions if present and still under row cap.
        $partitions = (array) ($json['resultSetMetaData']['partitionInfo'] ?? []);
        $handle = (string) ($json['statementHandle'] ?? '');

        if ($handle !== '' && count($partitions) > 1 && count($rows) < $cap) {
            for ($p = 1; $p < count($partitions) && count($rows) < $cap; $p++) {
                $partUrl = 'https://'.$host.'/api/v2/statements/'.rawurlencode($handle).'?partition='.$p;
                $partRes = $this->http->request('GET', $partUrl, $headers, null, false, $timeout + 5);
                $partJson = is_array($partRes['json']) ? $partRes['json'] : [];
                $partRaw = (array) ($partJson['data'] ?? []);
                $remaining = $cap - count($rows);

                if (count($partRaw) > $remaining) {
                    $truncated = true;
                }

                $rows = array_merge($rows, $this->mapRows($metaCols, array_slice($partRaw, 0, $remaining), $remaining));
            }
        }

        if (count($rows) >= $cap && count($partitions) > 1 && count($rows) === $cap) {
            $truncated = true;
        }

        return [
            'columns' => $metaCols,
            'rows' => $rows,
            'truncated' => $truncated,
        ];
    }

    /**
     * @param  array<int, string>  $cols
     * @param  array<int, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    private function mapRows(array $cols, array $data, int $cap): array
    {
        $out = [];

        foreach (array_slice($data, 0, $cap) as $tuple) {
            if (! is_array($tuple)) {
                continue;
            }

            $assoc = [];
            foreach ($cols as $idx => $name) {
                if ($name !== '') {
                    $assoc[$name] = $tuple[$idx] ?? null;
                }
            }
            $out[] = $assoc;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array<string, string>
     */
    private function authHeaders(array $conn, string $secret): array
    {
        $authType = (string) ($conn['auth_type'] ?? 'pat');

        if ($authType === 'key_pair') {
            $jwt = $this->buildKeyPairJwt((string) $conn['account_or_url'], $secret);

            return [
                'Authorization' => 'Bearer '.$jwt,
                'X-Snowflake-Authorization-Token-Type' => 'KEYPAIR_JWT',
            ];
        }

        return [
            'Authorization' => 'Bearer '.$secret,
            'X-Snowflake-Authorization-Token-Type' => 'PROGRAMMATIC_ACCESS_TOKEN',
        ];
    }

    private function buildKeyPairJwt(string $account, string $secretJson): string
    {
        $cfg = json_decode($secretJson, true);

        if (! is_array($cfg) || empty($cfg['private_key']) || empty($cfg['user'])) {
            throw new ConnectorException('invalid_credentials', 'Key-pair authentication requires a JSON payload containing user and private_key.');
        }

        $privateKey = (string) $cfg['private_key'];
        $passphrase = isset($cfg['passphrase']) ? (string) $cfg['passphrase'] : '';
        $pkey = @openssl_pkey_get_private($privateKey, $passphrase);

        if ($pkey === false) {
            throw new ConnectorException('invalid_credentials', 'The Snowflake RSA private key could not be loaded.');
        }

        $details = openssl_pkey_get_details($pkey);
        $publicPem = is_array($details) ? (string) ($details['key'] ?? '') : '';

        if ($publicPem === '') {
            throw new ConnectorException('invalid_credentials', 'Could not derive public key fingerprint from the Snowflake private key.');
        }

        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $publicPem) ?? '', true);
        $fp = 'SHA256:'.base64_encode(hash('sha256', $der !== false ? $der : $publicPem, true));

        $acctQual = strtoupper(explode('.', AnalyticsRules::assertSnowflakeAccount($account))[0]);
        $userUpper = strtoupper(trim((string) $cfg['user']));
        $now = time();

        $header = $this->b64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']) ?: '{}');
        $claims = $this->b64Url(json_encode([
            'iss' => $acctQual.'.'.$userUpper.'.'.$fp,
            'sub' => $acctQual.'.'.$userUpper,
            'iat' => $now,
            'exp' => $now + 300,
        ]) ?: '{}');

        $sig = '';
        if (! openssl_sign($header.'.'.$claims, $sig, $pkey, OPENSSL_ALGO_SHA256)) {
            throw new ConnectorException('invalid_credentials', 'Failed to sign Snowflake key-pair JWT.');
        }

        return $header.'.'.$claims.'.'.$this->b64Url($sig);
    }

    private function b64Url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
