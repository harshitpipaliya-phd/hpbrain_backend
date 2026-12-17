<?php

declare(strict_types=1);

namespace App\Domain\EnterpriseSystems;

use App\Domain\DatabaseConnector\ConnectorException;

/**
 * Read-only Odoo JSON-RPC client (/jsonrpc).
 *
 * Only invokes common.authenticate and object.execute_kw(..., 'search_read', ...)
 * against the fixed safe model allow-list (EnterpriseSystemRules::ODOO_MODELS).
 */
final class OdooClient
{
    public function __construct(private readonly EnterpriseSystemHttpClient $http)
    {
    }

    public function http(): EnterpriseSystemHttpClient
    {
        return $this->http;
    }

    /** @param array<string, mixed> $conn */
    public function authenticate(array $conn, string $apiKey): int
    {
        $cfg = (array) ($conn['config_json'] ?? []);
        $database = trim((string) ($cfg['database'] ?? ''));
        $username = trim((string) ($conn['username'] ?? ''));

        if ($database === '' || $username === '' || $apiKey === '') {
            throw new ConnectorException('credentials_missing', 'Odoo database, username, and API key are required.');
        }

        $res = $this->http->postOdooJsonRpc((string) $conn['base_url'], [
            'jsonrpc' => '2.0',
            'method' => 'call',
            'params' => [
                'service' => 'common',
                'method' => 'authenticate',
                'args' => [$database, $username, $apiKey, (object) []],
            ],
            'id' => 1,
        ]);

        $uid = $res['result'];

        if (! is_int($uid) || $uid <= 0) {
            throw new ConnectorException('auth_failed', 'Odoo rejected the database, username, or API key.', 502);
        }

        return $uid;
    }

    /**
     * Authenticates and returns the safe allow-listed Odoo models and their allowed fields.
     *
     * @param  array<string, mixed>  $conn
     * @return array{uid: int, models: array<int, array{name: string, label: string, fields: array<int, string>}>}
     */
    public function discover(array $conn, string $apiKey): array
    {
        $uid = $this->authenticate($conn, $apiKey);
        $models = [];

        foreach (EnterpriseSystemRules::ODOO_MODELS as $name => $meta) {
            $models[] = [
                'name' => $name,
                'label' => $meta['label'],
                'fields' => $meta['fields'],
            ];
        }

        return ['uid' => $uid, 'models' => $models];
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array<string, mixed>
     */
    public function test(array $conn, string $apiKey): array
    {
        $uid = $this->authenticate($conn, $apiKey);
        $cfg = (array) ($conn['config_json'] ?? []);
        $picked = array_values(array_filter(array_map('strval', (array) ($cfg['models'] ?? []))));
        $first = $picked[0] ?? 'res.partner';

        if (! array_key_exists($first, EnterpriseSystemRules::ODOO_MODELS)) {
            $first = 'res.partner';
        }

        $sample = $this->searchRead($conn, $apiKey, $uid, $first, 3, 0, null);

        return [
            'ok' => true,
            'status' => $this->http->lastStatus ?? 200,
            'uid' => $uid,
            'model' => $first,
            'sample' => $sample,
        ];
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array<int, array<string, string>>
     */
    public function searchRead(
        array $conn,
        string $apiKey,
        int $uid,
        string $model,
        int $limit,
        int $offset,
        ?string $since = null,
    ): array {
        if (! array_key_exists($model, EnterpriseSystemRules::ODOO_MODELS)) {
            throw new ConnectorException('disallowed_model', 'Odoo model "'.$model.'" is not on the read-only allow-list.');
        }

        $cfg = (array) ($conn['config_json'] ?? []);
        $database = trim((string) ($cfg['database'] ?? ''));
        $allowedFields = EnterpriseSystemRules::ODOO_MODELS[$model]['fields'];
        $domain = [];

        if ($since !== null && $since !== '') {
            $ts = strtotime($since);
            if ($ts !== false) {
                $domain[] = ['write_date', '>', gmdate('Y-m-d H:i:s', $ts)];
            }
        }

        $res = $this->http->postOdooJsonRpc((string) $conn['base_url'], [
            'jsonrpc' => '2.0',
            'method' => 'call',
            'params' => [
                'service' => 'object',
                'method' => 'execute_kw',
                'args' => [
                    $database,
                    $uid,
                    $apiKey,
                    $model,
                    'search_read',
                    [$domain],
                    [
                        'fields' => $allowedFields,
                        'limit' => max(1, min($limit, 500)),
                        'offset' => max(0, $offset),
                        'order' => 'write_date asc, id asc',
                    ],
                ],
            ],
            'id' => 2,
        ]);

        $rawList = is_array($res['result']) ? $res['result'] : [];
        $records = [];

        foreach ($rawList as $item) {
            if (! is_array($item)) {
                continue;
            }

            $clean = [];
            // Defense-in-depth: strictly retain only allow-listed fields for this model.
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
}
