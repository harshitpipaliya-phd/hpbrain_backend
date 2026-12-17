<?php

declare(strict_types=1);

namespace App\Domain\HrIdentity;

/**
 * Read-only Darwinbox Employee Master client.
 *
 * - Host MUST match *.darwinbox.in or *.darwinbox.com (HTTPS only).
 * - Validated via NetworkGuard::assertAllowed() + IP pinning inside HrHttpClient.
 * - POST is allowed ONLY to the hard-coded read-only employee-master endpoint
 *   ('/masterapi/employee'). No other write or arbitrary POST paths exist.
 */
final class DarwinboxClient
{
    /** Hard-coded read-only Darwinbox Employee Master Data API path. */
    public const EMPLOYEE_MASTER_PATH = '/masterapi/employee';

    public function __construct(private readonly HrHttpClient $http)
    {
    }

    public function http(): HrHttpClient
    {
        return $this->http;
    }

    /**
     * Tests the Darwinbox employee-master endpoint and returns safe columns + sanitized sample rows.
     *
     * @return array{ok: bool, status: int, columns: array<int, string>, sample: array<int, array<string, string>>, record_count_in_sample: int, allowed_fields: array<int, string>}
     */
    public function testAndPreview(string $baseUrl, string $apiKey, string $datasetKey): array
    {
        $records = $this->fetchEmployees($baseUrl, $apiKey, $datasetKey);
        $columns = HrIdentityRules::extractSafeColumns($records);
        $sample = array_map(
            fn (array $r) => HrIdentityRules::sanitizePreviewRow($r),
            array_slice($records, 0, 5),
        );

        return [
            'ok' => true,
            'status' => $this->http->lastStatus ?? 200,
            'columns' => $columns,
            'sample' => $sample,
            'record_count_in_sample' => count($records),
            'allowed_fields' => HrIdentityRules::DARWINBOX_FIELDS,
        ];
    }

    /**
     * Reads employee directory records exclusively from the hard-coded /masterapi/employee endpoint.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchEmployees(string $baseUrl, string $apiKey, string $datasetKey): array
    {
        if ($apiKey === '' || $datasetKey === '') {
            throw new HrIdentityException('bad_credentials', 'Darwinbox requires both an API key and a dataset/secret key.');
        }

        $parsed = HrIdentityRules::parseDarwinboxUrl($baseUrl);
        $endpoint = $parsed['normalized'].self::EMPLOYEE_MASTER_PATH;

        $res = $this->http->postJson($endpoint, [
            'api_key' => $apiKey,
            'datasetKey' => $datasetKey,
        ]);

        $data = $res['data'];

        if (isset($data['status']) && (int) $data['status'] === 0 && ! empty($data['message'])) {
            throw new HrIdentityException('auth_failed', 'Darwinbox rejected the request or credentials.', 401);
        }

        return $this->extractRecords($data);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    private function extractRecords(array $data): array
    {
        $list = null;

        if (isset($data['employee_data']) && is_array($data['employee_data'])) {
            $list = $data['employee_data'];
        } elseif (isset($data['employees']) && is_array($data['employees'])) {
            $list = $data['employees'];
        } elseif (isset($data['data']) && is_array($data['data'])) {
            $list = $data['data'];
        } elseif (array_is_list($data)) {
            $list = $data;
        }

        if (! is_array($list) || ($list !== [] && ! array_is_list($list))) {
            throw new HrIdentityException('invalid_response_shape', 'Darwinbox did not return an employee list.', 502);
        }

        return array_values(array_filter($list, 'is_array'));
    }
}
