<?php

declare(strict_types=1);

namespace App\Domain\HrIdentity;

/**
 * Read-only Workday REST / RaaS custom-report client.
 *
 * - HTTPS only, host MUST match *.workday.com or *.myworkday.com.
 * - Validated via NetworkGuard::assertAllowed() + IP pinning inside HrHttpClient.
 * - Supports Basic (ISU username + password) or Bearer token authentication.
 * - GET only; extracts columns for mapping preview and filters PII from samples.
 */
final class WorkdayClient
{
    public function __construct(private readonly HrHttpClient $http)
    {
    }

    public function http(): HrHttpClient
    {
        return $this->http;
    }

    /**
     * Fetches the custom report and returns safe columns + sanitized sample rows for mapping.
     *
     * @return array{ok: bool, status: int, columns: array<int, string>, sample: array<int, array<string, string>>, record_count_in_sample: int, allowed_fields: array<int, string>}
     */
    public function testAndPreview(string $url, string $authType, ?string $username, string $secret): array
    {
        $records = $this->fetchReport($url, $authType, $username, $secret);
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
            'allowed_fields' => HrIdentityRules::WORKDAY_FIELDS,
        ];
    }

    /**
     * Fetches all rows from the tenant's Workday REST/RaaS custom-report URL.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchReport(string $url, string $authType, ?string $username, string $secret): array
    {
        $parsed = HrIdentityRules::parseWorkdayUrl($url);
        $headers = $this->authHeaders($authType, $username, $secret);

        $res = $this->http->get($parsed['normalized'], $headers);

        return $this->extractRecords($res['data']);
    }

    /** @return array<string, string> */
    private function authHeaders(string $authType, ?string $username, string $secret): array
    {
        if ($authType === 'basic') {
            $user = trim((string) $username);

            if ($user === '' || $secret === '') {
                throw new HrIdentityException('bad_credentials', 'Workday Basic authentication requires an ISU username and password.');
            }

            return ['Authorization' => 'Basic '.base64_encode($user.':'.$secret)];
        }

        if ($authType === 'bearer') {
            if ($secret === '') {
                throw new HrIdentityException('bad_credentials', 'Workday Bearer authentication requires a token.');
            }

            return ['Authorization' => 'Bearer '.$secret];
        }

        throw new HrIdentityException('bad_auth_type', 'Workday supports basic or bearer authentication.');
    }

    /**
     * Supports Workday RaaS JSON (`Report_Entry`), wrapped lists (`data`, `value`, `records`), or root arrays.
     *
     * @param  array<mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    private function extractRecords(array $data): array
    {
        $list = null;

        if (isset($data['Report_Entry']) && is_array($data['Report_Entry'])) {
            $list = $data['Report_Entry'];
        } elseif (isset($data['data']) && is_array($data['data'])) {
            $list = $data['data'];
        } elseif (isset($data['value']) && is_array($data['value'])) {
            $list = $data['value'];
        } elseif (isset($data['records']) && is_array($data['records'])) {
            $list = $data['records'];
        } elseif (array_is_list($data)) {
            $list = $data;
        }

        if (! is_array($list) || ($list !== [] && ! array_is_list($list))) {
            throw new HrIdentityException('invalid_report_shape', 'Workday report did not return a JSON list (expected Report_Entry array).', 502);
        }

        return array_values(array_filter($list, 'is_array'));
    }
}
