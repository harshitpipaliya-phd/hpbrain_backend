<?php

declare(strict_types=1);

namespace App\Domain\AnalyticsConnectors;

use App\Domain\DatabaseConnector\ConnectorException;

/**
 * Read-only Google BigQuery REST API client (`https://bigquery.googleapis.com/bigquery/v2`).
 *
 * Security & cost-guard invariants:
 * - Authenticates via service-account JSON key (sealed at rest), generating an RS256 JWT assertion
 *   with `openssl_sign` and exchanging it at `https://oauth2.googleapis.com/token` for the read-only
 *   scope `https://www.googleapis.com/auth/bigquery.readonly`.
 * - Fixed API host `bigquery.googleapis.com`.
 * - EVERY query runs a dry-run (`dryRun: true`) FIRST and rejects if `totalBytesProcessed` exceeds
 *   `config('brain.analytics.bigquery_max_bytes', 1073741824)` (1 GB default).
 * - Executes SELECT-only queries with LIMIT cap and `getQueryResults` pagination.
 */
final class BigQueryClient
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
     * @return array{ok: bool, status: int|null, project_id: string, dataset_count: int, sample: array<int, array<string, mixed>>}
     */
    public function test(array $conn, string $secretJson): array
    {
        $sa = AnalyticsRules::parseServiceAccountJson($secretJson);
        $projectId = $this->projectId($conn, $sa);
        $token = $this->accessToken($sa);

        $url = AnalyticsRules::BIGQUERY_API_BASE.'/projects/'.rawurlencode($projectId).'/datasets?maxResults=25';
        $res = $this->http->request('GET', $url, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
        $datasets = (array) (($res['json']['datasets'] ?? []) ?: []);

        $sample = [];
        foreach (array_slice($datasets, 0, 5) as $ds) {
            $sample[] = [
                'dataset_id' => (string) ($ds['datasetReference']['datasetId'] ?? ''),
                'location' => (string) ($ds['location'] ?? ''),
            ];
        }

        return [
            'ok' => true,
            'status' => $res['status'],
            'project_id' => $projectId,
            'dataset_count' => count($datasets),
            'sample' => $sample,
        ];
    }

    /**
     * List datasets, tables, and optional table schema columns.
     *
     * @param  array<string, mixed>  $conn
     * @return array{project_id: string, datasets: array<int, string>, tables: array<int, array<string, mixed>>, columns: array<int, array<string, mixed>>}
     */
    public function discover(array $conn, string $secretJson, ?string $datasetFilter = null, ?string $tableFilter = null): array
    {
        $sa = AnalyticsRules::parseServiceAccountJson($secretJson);
        $projectId = $this->projectId($conn, $sa);
        $token = $this->accessToken($sa);
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];

        $dsRes = $this->http->request(
            'GET',
            AnalyticsRules::BIGQUERY_API_BASE.'/projects/'.rawurlencode($projectId).'/datasets?maxResults=100',
            $headers,
        );

        $datasetIds = [];
        foreach ((array) ($dsRes['json']['datasets'] ?? []) as $ds) {
            $id = (string) ($ds['datasetReference']['datasetId'] ?? '');
            if ($id !== '') {
                $datasetIds[] = $id;
            }
        }

        $cfg = (array) ($conn['config_json'] ?? []);
        $chosenDs = $datasetFilter ?: (string) ($cfg['dataset'] ?? '');
        $chosenTable = $tableFilter ?: (string) ($cfg['table'] ?? '');

        $scanDatasets = $chosenDs !== '' ? [$chosenDs] : array_slice($datasetIds, 0, 10);
        $tables = [];

        foreach ($scanDatasets as $dsId) {
            if (! AnalyticsRules::validBigQueryId($dsId)) {
                continue;
            }

            $tblRes = $this->http->request(
                'GET',
                AnalyticsRules::BIGQUERY_API_BASE.'/projects/'.rawurlencode($projectId).'/datasets/'.rawurlencode($dsId).'/tables?maxResults=200',
                $headers,
            );

            foreach ((array) ($tblRes['json']['tables'] ?? []) as $t) {
                $tables[] = [
                    'dataset' => $dsId,
                    'name' => (string) ($t['tableReference']['tableId'] ?? ''),
                    'type' => (string) ($t['type'] ?? 'TABLE'),
                ];
            }
        }

        $columns = [];
        if ($chosenDs !== '' && $chosenTable !== '' && AnalyticsRules::validBigQueryId($chosenDs) && AnalyticsRules::validBigQueryId($chosenTable)) {
            $metaRes = $this->http->request(
                'GET',
                AnalyticsRules::BIGQUERY_API_BASE.'/projects/'.rawurlencode($projectId).'/datasets/'.rawurlencode($chosenDs).'/tables/'.rawurlencode($chosenTable),
                $headers,
            );

            foreach ((array) ($metaRes['json']['schema']['fields'] ?? []) as $field) {
                $columns[] = [
                    'name' => (string) ($field['name'] ?? ''),
                    'data_type' => (string) ($field['type'] ?? 'STRING'),
                    'nullable' => strtoupper((string) ($field['mode'] ?? 'NULLABLE')) !== 'REQUIRED',
                ];
            }
        }

        return [
            'project_id' => $projectId,
            'datasets' => $datasetIds,
            'tables' => $tables,
            'columns' => $columns,
        ];
    }

    /**
     * Fetch rows from the user-configured BigQuery table after mandatory dry-run byte check.
     *
     * @param  array<string, mixed>  $conn
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>, bytes_processed: int, truncated: bool}
     */
    public function fetchMappedRows(array $conn, string $secretJson, ?string $sinceWatermark = null): array
    {
        $cfg = (array) ($conn['config_json'] ?? []);
        $dataset = trim((string) ($cfg['dataset'] ?? ''));
        $table = trim((string) ($cfg['table'] ?? ''));
        $columnMap = (array) ($cfg['column_map'] ?? []);
        $watermarkCol = trim((string) ($cfg['watermark_column'] ?? ''));

        if ($dataset === '' || $table === '') {
            throw new ConnectorException('missing_table', 'Choose a BigQuery dataset and table before syncing.');
        }

        if (($err = AnalyticsRules::validateColumnMap($columnMap)) !== null) {
            throw new ConnectorException('invalid_column_map', $err);
        }

        $sa = AnalyticsRules::parseServiceAccountJson($secretJson);
        $projectId = $this->projectId($conn, $sa);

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

        $quotedCols = implode(', ', array_map([AnalyticsRules::class, 'quoteBigQueryIdentifier'], $selectedCols));
        $fqTable = AnalyticsRules::quoteBigQueryIdentifier($projectId)
            .'.'.AnalyticsRules::quoteBigQueryIdentifier($dataset)
            .'.'.AnalyticsRules::quoteBigQueryIdentifier($table);

        $maxRows = min(10000, max(1, (int) config('brain.analytics.bigquery_max_rows', 10000)));
        $sql = 'SELECT '.$quotedCols.' FROM '.$fqTable;
        $queryParams = [];

        if ($watermarkCol !== '' && $sinceWatermark !== null && $sinceWatermark !== '') {
            $sql .= ' WHERE CAST('.AnalyticsRules::quoteBigQueryIdentifier($watermarkCol).' AS STRING) > @since';
            $queryParams[] = [
                'name' => 'since',
                'parameterType' => ['type' => 'STRING'],
                'parameterValue' => ['value' => $sinceWatermark],
            ];
        }

        if ($watermarkCol !== '') {
            $sql .= ' ORDER BY '.AnalyticsRules::quoteBigQueryIdentifier($watermarkCol).' ASC';
        }

        $sql .= ' LIMIT '.$maxRows;

        return $this->executeSelect($sa, $projectId, $sql, $maxRows, $queryParams);
    }

    /**
     * Mandatory dry-run followed by paginated `queries` / `getQueryResults` execution.
     *
     * @param  array{client_email: string, private_key: string, project_id: string}  $sa
     * @param  array<int, array<string, mixed>>  $queryParameters
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>, bytes_processed: int, truncated: bool}
     */
    public function executeSelect(array $sa, string $projectId, string $sql, int $maxRows = 10000, array $queryParameters = []): array
    {
        $sql = AnalyticsRules::assertReadOnlySelectSql($sql);
        $cap = min(10000, max(1, $maxRows));
        $token = $this->accessToken($sa);
        $headers = [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];

        // Step 1: Dry-run byte estimate BEFORE real execution.
        $bytesProcessed = $this->dryRun($headers, $projectId, $sql, $queryParameters);
        $maxBytes = (int) config('brain.analytics.bigquery_max_bytes', 1073741824);

        if ($bytesProcessed > $maxBytes) {
            throw new ConnectorException(
                'bigquery_bytes_exceeded',
                sprintf('Query dry-run estimated %s bytes, exceeding the %s byte limit.', number_format($bytesProcessed), number_format($maxBytes)),
                422,
            );
        }

        // Step 2: Execute SELECT with LIMIT cap.
        $pageSize = min($cap, 2000);
        $queryBody = [
            'query' => $sql,
            'useLegacySql' => false,
            'maxResults' => $pageSize,
            'timeoutMs' => (int) config('brain.analytics.bigquery_timeout_ms', 30000),
        ];

        if ($queryParameters !== []) {
            $queryBody['parameterMode'] = 'NAMED';
            $queryBody['queryParameters'] = $queryParameters;
        }

        $res = $this->http->request(
            'POST',
            AnalyticsRules::BIGQUERY_API_BASE.'/projects/'.rawurlencode($projectId).'/queries',
            $headers,
            $queryBody,
        );

        $json = is_array($res['json']) ? $res['json'] : [];
        $jobId = (string) ($json['jobReference']['jobId'] ?? '');
        $location = (string) ($json['jobReference']['location'] ?? '');

        // Poll if jobComplete is false.
        $polls = 0;
        while (($json['jobComplete'] ?? true) === false && $jobId !== '' && $polls < 10) {
            $polls++;
            $qUrl = $this->getQueryResultsUrl($projectId, $jobId, null, $pageSize, $location);
            $res = $this->http->request('GET', $qUrl, $headers);
            $json = is_array($res['json']) ? $res['json'] : [];
        }

        $fields = (array) ($json['schema']['fields'] ?? []);
        $columns = array_map(static fn ($f) => (string) ($f['name'] ?? ''), $fields);
        $rows = $this->decodeRows($columns, (array) ($json['rows'] ?? []), $cap);
        $pageToken = (string) ($json['pageToken'] ?? '');
        $truncated = false;

        // Step 3: getQueryResults pagination.
        $pages = 1;
        while ($pageToken !== '' && $jobId !== '' && count($rows) < $cap && $pages < 20) {
            $pages++;
            $nextUrl = $this->getQueryResultsUrl($projectId, $jobId, $pageToken, min($pageSize, $cap - count($rows)), $location);
            $nextRes = $this->http->request('GET', $nextUrl, $headers);
            $nextJson = is_array($nextRes['json']) ? $nextRes['json'] : [];

            if ($columns === [] && ! empty($nextJson['schema']['fields'])) {
                $columns = array_map(static fn ($f) => (string) ($f['name'] ?? ''), (array) $nextJson['schema']['fields']);
            }

            $remaining = $cap - count($rows);
            $batchRows = $this->decodeRows($columns, (array) ($nextJson['rows'] ?? []), $remaining);
            $rows = array_merge($rows, $batchRows);
            $pageToken = (string) ($nextJson['pageToken'] ?? '');
        }

        if ($pageToken !== '' && count($rows) >= $cap) {
            $truncated = true;
        }

        return [
            'columns' => $columns,
            'rows' => $rows,
            'bytes_processed' => $bytesProcessed,
            'truncated' => $truncated,
        ];
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<int, array<string, mixed>>  $queryParameters
     */
    private function dryRun(array $headers, string $projectId, string $sql, array $queryParameters = []): int
    {
        $queryCfg = [
            'query' => $sql,
            'useLegacySql' => false,
        ];

        if ($queryParameters !== []) {
            $queryCfg['parameterMode'] = 'NAMED';
            $queryCfg['queryParameters'] = $queryParameters;
        }

        $payload = [
            'configuration' => [
                'query' => $queryCfg,
                'dryRun' => true,
            ],
        ];

        $res = $this->http->request(
            'POST',
            AnalyticsRules::BIGQUERY_API_BASE.'/projects/'.rawurlencode($projectId).'/jobs',
            $headers,
            $payload,
        );

        $json = is_array($res['json']) ? $res['json'] : [];
        $bytes = $json['statistics']['totalBytesProcessed']
            ?? $json['statistics']['query']['totalBytesProcessed']
            ?? 0;

        return max(0, (int) $bytes);
    }

    private function getQueryResultsUrl(string $projectId, string $jobId, ?string $pageToken, int $maxResults, string $location): string
    {
        $q = ['maxResults' => max(1, $maxResults)];
        if ($pageToken !== null && $pageToken !== '') {
            $q['pageToken'] = $pageToken;
        }
        if ($location !== '') {
            $q['location'] = $location;
        }

        return AnalyticsRules::BIGQUERY_API_BASE.'/projects/'.rawurlencode($projectId).'/queries/'.rawurlencode($jobId).'?'.http_build_query($q);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  array<int, mixed>  $rawRows
     * @return array<int, array<string, mixed>>
     */
    private function decodeRows(array $columns, array $rawRows, int $cap): array
    {
        $out = [];

        foreach (array_slice($rawRows, 0, $cap) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $cells = (array) ($row['f'] ?? []);
            $assoc = [];

            foreach ($columns as $idx => $name) {
                if ($name !== '') {
                    $assoc[$name] = $cells[$idx]['v'] ?? null;
                }
            }

            $out[] = $assoc;
        }

        return $out;
    }

    /**
     * Exchange RS256 JWT assertion at https://oauth2.googleapis.com/token for readonly scope.
     *
     * @param  array{client_email: string, private_key: string, project_id: string}  $sa
     */
    public function accessToken(array $sa): string
    {
        $pkey = @openssl_pkey_get_private($sa['private_key']);

        if ($pkey === false) {
            throw new ConnectorException('invalid_service_account', 'The BigQuery service account private key could not be loaded.');
        }

        $now = time();
        $header = $this->b64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']) ?: '{}');
        $claims = $this->b64Url(json_encode([
            'iss' => $sa['client_email'],
            'scope' => AnalyticsRules::BIGQUERY_SCOPE,
            'aud' => AnalyticsRules::GOOGLE_TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ]) ?: '{}');

        $sig = '';
        if (! openssl_sign($header.'.'.$claims, $sig, $pkey, OPENSSL_ALGO_SHA256)) {
            throw new ConnectorException('invalid_service_account', 'Failed to sign the BigQuery OAuth JWT assertion.');
        }

        $assertion = $header.'.'.$claims.'.'.$this->b64Url($sig);

        $res = $this->http->request(
            'POST',
            AnalyticsRules::GOOGLE_TOKEN_URL,
            ['Accept' => 'application/json'],
            [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ],
            false,
            15,
            true,
            true,
        );

        $token = (string) ($res['json']['access_token'] ?? '');

        if ($token === '') {
            throw new ConnectorException('auth_failed', 'Google OAuth did not return an access token for BigQuery.');
        }

        return $token;
    }

    /**
     * @param  array<string, mixed>  $conn
     * @param  array{client_email: string, private_key: string, project_id: string}  $sa
     */
    private function projectId(array $conn, array $sa): string
    {
        $override = trim((string) ($conn['account_or_url'] ?? ''));

        return $override !== '' ? $override : $sa['project_id'];
    }

    private function b64Url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
