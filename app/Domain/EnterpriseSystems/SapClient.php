<?php

declare(strict_types=1);

namespace App\Domain\EnterpriseSystems;

use App\Domain\DatabaseConnector\ConnectorException;

/**
 * Read-only SAP Gateway / S/4HANA OData v2/v4 client.
 *
 * Uses GET only via EnterpriseSystemHttpClient, parses $metadata with XXE-hardened
 * DOMDocument (LIBXML_NONET), and strips sensitive columns (password/secret/token/etc.).
 */
final class SapClient
{
    public function __construct(private readonly EnterpriseSystemHttpClient $http)
    {
    }

    public function http(): EnterpriseSystemHttpClient
    {
        return $this->http;
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array{odata_version: 'v2'|'v4', entity_sets: array<int, array<string, mixed>>}
     */
    public function discover(array $conn, string $secret): array
    {
        $res = $this->http->get(
            'sap',
            (string) $conn['base_url'],
            '/$metadata',
            [],
            $this->authHeaders($conn, $secret),
            'application/xml, text/xml',
            false,
        );

        return EnterpriseSystemRules::parseODataMetadata($res['body']);
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array<string, mixed>
     */
    public function test(array $conn, string $secret): array
    {
        $meta = $this->discover($conn, $secret);
        $sets = $meta['entity_sets'];
        $cfg = (array) ($conn['config_json'] ?? []);
        $picked = array_values(array_filter(array_map('strval', (array) ($cfg['entity_sets'] ?? []))));
        $first = $picked[0] ?? ($sets[0]['name'] ?? null);
        $sample = [];

        if (is_string($first) && $first !== '' && EnterpriseSystemRules::isValidSapIdentifier($first)) {
            $page = $this->fetchPage($conn, $secret, $first, 3, 0, null, null, $meta['odata_version']);
            $sample = $page['records'];
        }

        return [
            'ok' => true,
            'status' => $this->http->lastStatus ?? 200,
            'odata_version' => $meta['odata_version'],
            'entity_set_count' => count($sets),
            'sample' => $sample,
        ];
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array{records: array<int, array<string, string>>, has_more: bool}
     */
    public function fetchPage(
        array $conn,
        string $secret,
        string $entitySet,
        int $top,
        int $skip,
        ?string $watermarkField = null,
        ?string $since = null,
        string $odataVersion = 'v4',
    ): array {
        if (! EnterpriseSystemRules::isValidSapIdentifier($entitySet)) {
            throw new ConnectorException('sap_bad_entity_set', 'The SAP entity set name is not valid.');
        }

        $query = [
            '$top' => max(1, min($top, 500)),
            '$skip' => max(0, $skip),
        ];

        if ($odataVersion === 'v2') {
            $query['$format'] = 'json';
        }

        if ($watermarkField !== null && $watermarkField !== '') {
            if (! EnterpriseSystemRules::isValidSapIdentifier($watermarkField) || EnterpriseSystemRules::isSensitiveColumn($watermarkField)) {
                throw new ConnectorException('sap_bad_watermark', 'The SAP modified-date property name is not valid.');
            }

            $query['$orderby'] = $watermarkField.' asc';

            if ($since !== null && $since !== '') {
                $literal = $this->odataDateFilterLiteral($since, $odataVersion);
                if ($literal !== null) {
                    $query['$filter'] = $watermarkField.' gt '.$literal;
                }
            }
        }

        $res = $this->http->get(
            'sap',
            (string) $conn['base_url'],
            '/'.rawurlencode($entitySet),
            $query,
            $this->authHeaders($conn, $secret),
            'application/json',
            true,
        );

        $rawList = $this->extractRecords($res['json']);
        $records = [];

        foreach ($rawList as $item) {
            if (! is_array($item)) {
                continue;
            }
            $clean = [];
            foreach ($item as $k => $v) {
                $col = (string) $k;
                if (EnterpriseSystemRules::isSensitiveColumn($col)) {
                    continue;
                }
                if (is_array($v) && isset($v['__deferred'])) {
                    continue;
                }
                $clean[$col] = EnterpriseSystemRules::formatValue($v);
            }
            $records[] = $clean;
        }

        $hasMore = count($rawList) >= $query['$top'] && ($this->hasNextLink($res['json']) || count($rawList) === $query['$top']);

        return ['records' => $records, 'has_more' => $hasMore];
    }

    /** @param array<string, mixed> $conn @return array<string, string> */
    private function authHeaders(array $conn, string $secret): array
    {
        $authType = (string) ($conn['auth_type'] ?? 'basic');

        if ($authType === 'api_key_header') {
            $header = (string) ($conn['auth_header_name'] ?? '');
            if ($header !== '' && EnterpriseSystemRules::headerName($header) === null) {
                return [$header => $secret];
            }

            throw new ConnectorException('bad_auth_header', 'The SAP API key header name is not valid.');
        }

        $user = (string) ($conn['username'] ?? '');

        return ['Authorization' => 'Basic '.base64_encode($user.':'.$secret)];
    }

    /** @return array<int, mixed> */
    private function extractRecords(mixed $json): array
    {
        if (! is_array($json)) {
            return [];
        }

        if (isset($json['value']) && is_array($json['value'])) {
            return array_values($json['value']);
        }

        if (isset($json['d']['results']) && is_array($json['d']['results'])) {
            return array_values($json['d']['results']);
        }

        if (isset($json['d']) && is_array($json['d']) && array_is_list($json['d'])) {
            return $json['d'];
        }

        return array_is_list($json) ? $json : [];
    }

    private function hasNextLink(mixed $json): bool
    {
        if (! is_array($json)) {
            return false;
        }

        return isset($json['@odata.nextLink']) || isset($json['d']['__next']);
    }

    private function odataDateFilterLiteral(string $since, string $odataVersion): ?string
    {
        $ts = strtotime($since);

        if ($ts === false) {
            return null;
        }

        $iso = gmdate('Y-m-d\TH:i:s', $ts);

        return $odataVersion === 'v2' ? "datetime'{$iso}'" : $iso.'Z';
    }
}
