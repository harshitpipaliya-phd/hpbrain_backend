<?php

declare(strict_types=1);

namespace App\Domain\EnterpriseSystems;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\Microsoft\TextExcerpt;

/**
 * Pure validation, allow-lists, safe OData $metadata XML parsing (XXE-hardened),
 * and column/value sanitization for SAP OData, Odoo JSON-RPC, and ServiceNow Table API.
 */
final class EnterpriseSystemRules
{
    public const SERVICES = ['sap', 'odoo', 'servicenow'];

    public const MAX_SELECTIONS = 20;

    private const FORBIDDEN_HEADERS = [
        'host', 'content-length', 'content-type', 'transfer-encoding', 'connection', 'upgrade', 'te', 'trailer', 'expect',
        'keep-alive', 'proxy-authorization', 'proxy-connection', 'proxy-authenticate', 'cookie', 'set-cookie', 'origin', 'referer',
        'forwarded', 'x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto', 'x-real-ip', 'via', 'accept-encoding', 'range',
        'user-agent', 'authorization',
    ];

    /** Fixed read-only Odoo model allow-list and strictly allow-listed fields per model. */
    public const ODOO_MODELS = [
        'res.partner' => [
            'label' => 'Contacts & Partners',
            'fields' => ['id', 'name', 'email', 'phone', 'is_company', 'company_name', 'city', 'country_id', 'active', 'write_date'],
        ],
        'crm.lead' => [
            'label' => 'CRM Leads & Opportunities',
            'fields' => ['id', 'name', 'type', 'stage_id', 'user_id', 'partner_id', 'expected_revenue', 'probability', 'priority', 'date_deadline', 'write_date'],
        ],
        'sale.order' => [
            'label' => 'Sales Orders',
            'fields' => ['id', 'name', 'state', 'partner_id', 'user_id', 'date_order', 'amount_total', 'currency_id', 'write_date'],
        ],
        'project.task' => [
            'label' => 'Project Tasks',
            'fields' => ['id', 'name', 'project_id', 'user_ids', 'stage_id', 'priority', 'date_deadline', 'state', 'write_date'],
        ],
        'hr.employee' => [
            'label' => 'Employees (directory fields only)',
            'fields' => ['id', 'name', 'department_id', 'job_title', 'write_date'],
        ],
        'account.move' => [
            'label' => 'Accounting Entries (header fields only)',
            'fields' => ['id', 'name', 'move_type', 'state', 'partner_id', 'invoice_date', 'date', 'amount_total', 'currency_id', 'payment_state', 'write_date'],
        ],
    ];

    /** Fixed read-only ServiceNow table allow-list and restricted sysparm_fields per table. */
    public const SERVICENOW_TABLES = [
        'incident' => [
            'label' => 'Incidents',
            'fields' => ['sys_id', 'number', 'short_description', 'state', 'priority', 'severity', 'category', 'assignment_group', 'assigned_to', 'opened_at', 'closed_at', 'sys_updated_on'],
        ],
        'change_request' => [
            'label' => 'Change Requests',
            'fields' => ['sys_id', 'number', 'short_description', 'type', 'state', 'priority', 'risk', 'assignment_group', 'assigned_to', 'start_date', 'end_date', 'sys_updated_on'],
        ],
        'problem' => [
            'label' => 'Problems',
            'fields' => ['sys_id', 'number', 'short_description', 'state', 'priority', 'assignment_group', 'assigned_to', 'opened_at', 'closed_at', 'sys_updated_on'],
        ],
        'sys_user' => [
            'label' => 'Users (directory fields only)',
            'fields' => ['sys_id', 'name', 'department', 'title', 'sys_updated_on'],
        ],
        'cmdb_ci' => [
            'label' => 'Configuration Items (CMDB)',
            'fields' => ['sys_id', 'name', 'sys_class_name', 'operational_status', 'install_status', 'environment', 'department', 'support_group', 'sys_updated_on'],
        ],
    ];

    public static function assertService(string $service): string
    {
        $s = strtolower(trim($service));

        if (! in_array($s, self::SERVICES, true)) {
            throw new ConnectorException('unknown_service', 'Unknown enterprise system connector.', 404);
        }

        return $s;
    }

    /** @return array{scheme: string, host: string, port: int, path: string}|string */
    public static function parseBaseUrl(string $url): array|string
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > 500 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return 'Enter a valid https URL.';
        }

        $p = parse_url($url);

        if ($p === false || ! isset($p['scheme'], $p['host'])) {
            return 'Enter a valid https URL, for example https://tenant.example.com.';
        }

        if (strtolower($p['scheme']) !== 'https') {
            return 'Only https:// URLs are allowed.';
        }

        if (isset($p['user']) || isset($p['pass']) || str_contains(explode('/', substr($url, 8), 2)[0], '@')) {
            return 'The URL must not contain a username or password. Use the authentication fields instead.';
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

    public static function normaliseBaseUrl(string $url): string
    {
        $p = self::parseBaseUrl($url);

        return is_array($p) ? 'https://'.$p['host'].($p['port'] !== 443 ? ':'.$p['port'] : '').$p['path'] : trim($url);
    }

    public static function serviceNowHostIssue(string $host): ?string
    {
        $host = strtolower(trim($host));
        $allow = config('brain.enterprise_systems.allow_custom_servicenow_hosts', false);

        if ($allow === true) {
            return null;
        }

        if (is_array($allow) && in_array($host, array_map('strtolower', array_map('strval', $allow)), true)) {
            return null;
        }

        if (! preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*\.service-now\.com$/i', $host)) {
            return 'ServiceNow instance URLs must use a *.service-now.com domain unless an administrator allowlists a custom host.';
        }

        return null;
    }

    public static function assertServiceNowHost(string $host): void
    {
        if (($issue = self::serviceNowHostIssue($host)) !== null) {
            throw new ConnectorException('invalid_servicenow_host', $issue, 422);
        }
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

    public static function isValidSapIdentifier(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_.]{0,127}$/', $name) === 1;
    }

    public static function isSensitiveColumn(string $name): bool
    {
        $l = strtolower(trim($name));

        if ($l === '' || str_starts_with($l, '__')) {
            return true;
        }

        return preg_match('/(pass(word|wd)?|secret|token|api_?key|private_?key|credential|auth_?(key|token|secret)?|salt|hash|pin|ssn|social_?security|bank_?(account|number|routing)?|iban|swift|routing_?num|card_?num|cvv|salary|compensation)/i', $l) === 1;
    }

    /**
     * Safely parses SAP OData v2/v4 $metadata XML without external entity resolution (XXE-hardened).
     *
     * @return array{odata_version: 'v2'|'v4', entity_sets: array<int, array{name: string, entity_type: string, keys: array<int, string>, properties: array<int, array{name: string, type: string, is_date: bool}>, date_properties: array<int, string>}>}
     *
     * @throws ConnectorException
     */
    public static function parseODataMetadata(string $xml): array
    {
        $xml = trim($xml);

        if ($xml === '') {
            throw new ConnectorException('sap_invalid_metadata', 'SAP returned an empty $metadata response.', 502);
        }

        // Reject any DOCTYPE or ENTITY declarations upfront to prevent XXE/billion-laughs attacks.
        if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            throw new ConnectorException('sap_xxe_rejected', 'SAP metadata XML was rejected because DOCTYPE/ENTITY declarations are forbidden.', 502);
        }

        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $dom = new \DOMDocument('1.0', 'UTF-8');
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOBLANKS);

            if (! $ok || $dom->doctype !== null) {
                throw new ConnectorException('sap_invalid_metadata', 'SAP returned invalid or unsafe $metadata XML.', 502);
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }

        $version = 'v4';
        $root = $dom->documentElement;

        if ($root !== null) {
            $vAttr = $root->getAttribute('Version');
            if ($vAttr !== '' && str_starts_with($vAttr, '1.')) {
                $version = 'v2';
            }
            foreach ($dom->getElementsByTagName('*') as $el) {
                if ($el->localName === 'DataServices' && $el->hasAttributeNS('http://schemas.microsoft.com/ado/2007/08/dataservices/metadata', 'DataServiceVersion')) {
                    $dsv = $el->getAttributeNS('http://schemas.microsoft.com/ado/2007/08/dataservices/metadata', 'DataServiceVersion');
                    if (str_starts_with($dsv, '2.') || str_starts_with($dsv, '1.')) {
                        $version = 'v2';
                    }
                }
            }
        }

        // Index EntityTypes by both full qualified name and local name.
        $types = [];
        foreach ($dom->getElementsByTagName('*') as $node) {
            if ($node->localName !== 'EntityType') {
                continue;
            }
            $typeName = $node->getAttribute('Name');
            if ($typeName === '') {
                continue;
            }

            $schemaNs = '';
            if ($node->parentNode instanceof \DOMElement && $node->parentNode->localName === 'Schema') {
                $schemaNs = $node->parentNode->getAttribute('Namespace');
            }

            $keys = [];
            $props = [];
            $dateProps = [];

            foreach ($node->childNodes as $child) {
                if (! $child instanceof \DOMElement) {
                    continue;
                }
                if ($child->localName === 'Key') {
                    foreach ($child->childNodes as $pref) {
                        if ($pref instanceof \DOMElement && $pref->localName === 'PropertyRef') {
                            $k = $pref->getAttribute('Name');
                            if ($k !== '' && ! self::isSensitiveColumn($k)) {
                                $keys[] = $k;
                            }
                        }
                    }
                } elseif ($child->localName === 'Property') {
                    $pName = $child->getAttribute('Name');
                    $pType = $child->getAttribute('Type');
                    if ($pName === '' || ! self::isValidSapIdentifier($pName) || self::isSensitiveColumn($pName)) {
                        continue;
                    }
                    $isDate = in_array($pType, ['Edm.DateTime', 'Edm.DateTimeOffset', 'Edm.Date'], true);
                    $props[] = ['name' => $pName, 'type' => $pType ?: 'Edm.String', 'is_date' => $isDate];
                    if ($isDate) {
                        $dateProps[] = $pName;
                    }
                }
            }

            $meta = ['keys' => $keys, 'properties' => $props, 'date_properties' => $dateProps];
            $types[$typeName] = $meta;
            if ($schemaNs !== '') {
                $types[$schemaNs.'.'.$typeName] = $meta;
            }
        }

        $sets = [];
        $seen = [];

        foreach ($dom->getElementsByTagName('*') as $node) {
            if ($node->localName !== 'EntitySet') {
                continue;
            }
            $name = $node->getAttribute('Name');
            $etype = $node->getAttribute('EntityType');
            if ($name === '' || ! self::isValidSapIdentifier($name) || isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $shortType = str_contains($etype, '.') ? substr($etype, strrpos($etype, '.') + 1) : $etype;
            $typeInfo = $types[$etype] ?? $types[$shortType] ?? ['keys' => [], 'properties' => [], 'date_properties' => []];

            $sets[] = [
                'name' => $name,
                'entity_type' => $etype,
                'keys' => $typeInfo['keys'],
                'properties' => $typeInfo['properties'],
                'date_properties' => $typeInfo['date_properties'],
            ];
        }

        return ['odata_version' => $version, 'entity_sets' => array_slice($sets, 0, 200)];
    }

    /** Formats a scalar or Odoo/ServiceNow nested reference value into a bounded safe string. */
    public static function formatValue(mixed $value, int $max = 4000): string
    {
        if ($value === null || $value === false) {
            return $value === false ? 'false' : '';
        }

        if ($value === true) {
            return 'true';
        }

        if (is_scalar($value)) {
            return TextExcerpt::clip((string) $value, $max);
        }

        if (is_array($value)) {
            // Odoo Many2one tuple: [id, "Display Name"]
            if (array_is_list($value) && count($value) === 2 && is_scalar($value[0]) && is_string($value[1])) {
                return TextExcerpt::clip($value[1], $max);
            }

            // ServiceNow reference object: {"display_value": "...", "value": "..."} or {"link": "...", "value": "..."}
            if (array_key_exists('display_value', $value) && is_scalar($value['display_value'])) {
                return TextExcerpt::clip((string) $value['display_value'], $max);
            }
            if (array_key_exists('value', $value) && is_scalar($value['value'])) {
                return TextExcerpt::clip((string) $value['value'], $max);
            }

            return TextExcerpt::clip((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), $max);
        }

        return '';
    }

    public static function greaterWatermark(string $a, string $b): bool
    {
        $ta = strtotime($a);
        $tb = strtotime($b);

        if ($ta !== false && $tb !== false && $ta !== $tb) {
            return $ta > $tb;
        }

        return strcmp($a, $b) > 0;
    }

    public static function boundedKey(string $key): string
    {
        return strlen($key) > 190 ? substr($key, 0, 120).':'.sha1($key) : $key;
    }
}
