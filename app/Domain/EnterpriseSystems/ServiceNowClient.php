<?php

declare(strict_types=1);

namespace App\Domain\EnterpriseSystems;

use App\Domain\DatabaseConnector\ConnectorException;

/**
 * Read-only ServiceNow Table API client (/api/now/table/{table}).
 *
 * Enforces *.service-now.com host matching (unless operator allowlist config permits),
 * fixed safe table list, and restricted sysparm_fields per table.
 */
final class ServiceNowClient
{
    public function __construct(private readonly EnterpriseSystemHttpClient $http)
    {
    }

    public function http(): EnterpriseSystemHttpClient
    {
        return $this->http;
    }

    /**
     * Checks connectivity and returns the fixed safe ServiceNow table catalog.
     *
     * @param  array<string, mixed>  $conn
     * @return array{tables: array<int, array{name: string, label: string, fields: array<int, string>}>}
     */
    public function discover(array $conn, string $secret): array
    {
        $cfg = (array) ($conn['config_json'] ?? []);
        $picked = array_values(array_filter(array_map('strval', (array) ($cfg['tables'] ?? []))));
        $probe = isset($picked[0]) && array_key_exists($picked[0], EnterpriseSystemRules::SERVICENOW_TABLES)
            ? $picked[0]
            : 'incident';

        $this->fetchTablePage($conn, $secret, $probe, 1, 0, null);

        $tables = [];
        foreach (EnterpriseSystemRules::SERVICENOW_TABLES as $name => $meta) {
            $tables[] = [
                'name' => $name,
                'label' => $meta['label'],
                'fields' => $meta['fields'],
            ];
        }

        return ['tables' => $tables];
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array<string, mixed>
     */
    public function test(array $conn, string $secret): array
    {
        $cfg = (array) ($conn['config_json'] ?? []);
        $picked = array_values(array_filter(array_map('strval', (array) ($cfg['tables'] ?? []))));
        $table = isset($picked[0]) && array_key_exists($picked[0], EnterpriseSystemRules::SERVICENOW_TABLES)
            ? $picked[0]
            : 'incident';

        $sample = $this->fetchTablePage($conn, $secret, $table, 3, 0, null);

        return [
            'ok' => true,
            'status' => $this->http->lastStatus ?? 200,
            'table' => $table,
            'sample' => $sample,
        ];
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array<int, array<string, string>>
     */
    public function fetchTablePage(
        array $conn,
        string $secret,
        string $table,
        int $limit,
        int $offset,
        ?string $since = null,
    ): array {
        if (! array_key_exists($table, EnterpriseSystemRules::SERVICENOW_TABLES)) {
            throw new ConnectorException('disallowed_table', 'ServiceNow table "'.$table.'" is not on the read-only allow-list.');
        }

        $allowedFields = EnterpriseSystemRules::SERVICENOW_TABLES[$table]['fields'];
        $sysparmQuery = 'ORDERBYsys_updated_on';

        if ($since !== null && $since !== '') {
            $ts = strtotime($since);
            if ($ts !== false) {
                $sysparmQuery = 'sys_updated_on>'.gmdate('Y-m-d H:i:s', $ts).'^ORDERBYsys_updated_on';
            }
        }

        $res = $this->http->get(
            'servicenow',
            (string) $conn['base_url'],
            '/api/now/table/'.rawurlencode($table),
            [
                'sysparm_fields' => implode(',', $allowedFields),
                'sysparm_limit' => max(1, min($limit, 500)),
                'sysparm_offset' => max(0, $offset),
                'sysparm_display_value' => 'true',
                'sysparm_query' => $sysparmQuery,
            ],
            $this->authHeaders($conn, $secret),
            'application/json',
            true,
        );

        $rawList = isset($res['json']['result']) && is_array($res['json']['result'])
            ? $res['json']['result']
            : [];

        $records = [];

        foreach ($rawList as $item) {
            if (! is_array($item)) {
                continue;
            }

            $clean = [];
            foreach ($allowedFields as $field) {
                if (array_key_exists($field, $item)) {
                    $clean[$field] = EnterpriseSystemRules::formatValue($item[$field]);
                }
            }

            if ($clean !== []) {
                $records[] = $clean;
            }
        }

        return $records;
    }

    /** @param array<string, mixed> $conn @return array<string, string> */
    private function authHeaders(array $conn, string $secret): array
    {
        $user = (string) ($conn['username'] ?? '');

        return ['Authorization' => 'Basic '.base64_encode($user.':'.$secret)];
    }
}
