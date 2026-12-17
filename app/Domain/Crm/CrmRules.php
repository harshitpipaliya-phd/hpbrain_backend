<?php

declare(strict_types=1);

namespace App\Domain\Crm;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;

/**
 * Strict allowlists, SSRF host validation, and safe field/object definitions for CRM connectors.
 *
 * Privacy-first: PII fields (email, phone, mobile, street/mailing/billing address, personal contact
 * first/last names) are intentionally excluded from every object's field list.
 */
final class CrmRules
{
    public const SERVICES = ['salesforce', 'hubspot', 'zohocrm'];

    public const SALESFORCE_ENVS = ['login', 'test'];

    public const ZOHO_DCS = ['com', 'in', 'eu', 'com.au', 'jp', 'ca', 'sa'];

    public const DAYS_BACK = [30, 90, 180, 365];

    /** Fixed safe object allowlist per CRM service. */
    public const OBJECTS = [
        'salesforce' => ['Account', 'Contact', 'Opportunity', 'Lead', 'Case'],
        'hubspot' => ['companies', 'contacts', 'deals', 'tickets'],
        'zohocrm' => ['Accounts', 'Contacts', 'Deals', 'Leads'],
    ];

    /** Privacy-first non-PII fields per Salesforce object (for SOQL SELECT). */
    public const SALESFORCE_FIELDS = [
        'Account' => ['Id', 'Name', 'Type', 'Owner.Name', 'AnnualRevenue', 'LastModifiedDate', 'Description'],
        'Contact' => ['Id', 'Title', 'Department', 'Account.Name', 'Owner.Name', 'LastModifiedDate'],
        'Opportunity' => ['Id', 'Name', 'StageName', 'Owner.Name', 'Amount', 'LastModifiedDate', 'Description'],
        'Lead' => ['Id', 'Company', 'Title', 'Status', 'Owner.Name', 'AnnualRevenue', 'LastModifiedDate', 'Description'],
        'Case' => ['Id', 'Subject', 'Status', 'Owner.Name', 'LastModifiedDate', 'Description'],
    ];

    /** Privacy-first non-PII properties per HubSpot CRM v3 object. */
    public const HUBSPOT_PROPERTIES = [
        'companies' => ['name', 'lifecyclestage', 'hubspot_owner_id', 'annualrevenue', 'hs_lastmodifieddate', 'description'],
        'contacts' => ['jobtitle', 'lifecyclestage', 'hubspot_owner_id', 'hs_lastmodifieddate'],
        'deals' => ['dealname', 'dealstage', 'hubspot_owner_id', 'amount', 'hs_lastmodifieddate', 'description'],
        'tickets' => ['subject', 'hs_pipeline_stage', 'hubspot_owner_id', 'hs_lastmodifieddate', 'content'],
    ];

    /** Privacy-first non-PII fields per Zoho CRM v6 module. */
    public const ZOHO_FIELDS = [
        'Accounts' => ['id', 'Account_Name', 'Account_Type', 'Owner', 'Annual_Revenue', 'Modified_Time', 'Description'],
        'Contacts' => ['id', 'Title', 'Department', 'Account_Name', 'Owner', 'Modified_Time'],
        'Deals' => ['id', 'Deal_Name', 'Stage', 'Owner', 'Amount', 'Modified_Time', 'Description'],
        'Leads' => ['id', 'Company', 'Designation', 'Lead_Status', 'Owner', 'Annual_Revenue', 'Modified_Time', 'Description'],
    ];

    public static function assertService(string $service): void
    {
        if (! in_array($service, self::SERVICES, true)) {
            throw new CrmException('unknown_service', 'Unknown CRM service.', 404);
        }
    }

    public static function validateSalesforceEnv(?string $env): string
    {
        $v = $env === null || $env === '' ? 'login' : strtolower(trim($env));

        if (! in_array($v, self::SALESFORCE_ENVS, true)) {
            throw new CrmException('bad_options', 'Salesforce environment must be login or test.');
        }

        return $v;
    }

    public static function validateZohoDc(?string $dc): string
    {
        $v = $dc === null || $dc === '' ? 'com' : strtolower(trim($dc));

        if (! in_array($v, self::ZOHO_DCS, true)) {
            throw new CrmException('bad_options', 'Zoho CRM data centre must be one of: com, in, eu, com.au, jp, ca, sa.');
        }

        return $v;
    }

    public static function salesforceAuthHost(string $env): string
    {
        return self::validateSalesforceEnv($env).'.salesforce.com';
    }

    public static function zohoAuthHost(string $dc): string
    {
        return 'accounts.zoho.'.self::validateZohoDc($dc);
    }

    public static function zohoApiHost(string $dc): string
    {
        return 'www.zohoapis.'.self::validateZohoDc($dc);
    }

    /** @return array<int, string> */
    public static function allowedObjects(string $service): array
    {
        self::assertService($service);

        return self::OBJECTS[$service];
    }

    /**
     * Validates an OAuth-returned or configured API base URL (HTTPS only, no userinfo, no non-443 port,
     * strict vendor host match, and public-only IP via NetworkGuard).
     *
     * @return array{url: string, host: string, ip: string}
     */
    public static function validateInstanceUrl(string $service, string $rawUrl, NetworkGuard $guard): array
    {
        self::assertService($service);
        $trimmed = rtrim(trim($rawUrl), '/');
        $parts = @parse_url($trimmed);

        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || (($parts['path'] ?? '') !== '' && $parts['path'] !== '/')
        ) {
            throw new CrmException('invalid_instance_url', 'The CRM API endpoint URL is not valid.', 422);
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            throw new CrmException('invalid_instance_url', 'The CRM API host is not allowed.', 422);
        }

        $hostValid = match ($service) {
            'salesforce' => preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:salesforce\.com|force\.com|my\.salesforce\.com)$/i', $host) === 1,
            'hubspot' => $host === 'api.hubapi.com',
            'zohocrm' => preg_match('/^www\.zohoapis\.(?:com|in|eu|com\.au|jp|ca|sa)$/i', $host) === 1,
        };

        if (! $hostValid) {
            throw new CrmException('invalid_instance_url', 'The CRM API host does not match an allowed vendor domain.', 422);
        }

        try {
            $ip = $guard->assertAllowed($host, 443);
        } catch (ConnectorException $e) {
            throw new CrmException('invalid_instance_url', $e->getMessage(), 422);
        }

        return ['url' => 'https://'.$host, 'host' => $host, 'ip' => $ip];
    }

    /**
     * Validates a Salesforce queryMore `nextRecordsUrl` against the connection's validated instance URL.
     */
    public static function validateSalesforceNextUrl(string $nextUrl, string $instanceUrl): string
    {
        $nextUrl = trim($nextUrl);
        $instanceHost = strtolower((string) parse_url($instanceUrl, PHP_URL_HOST));

        if ($nextUrl === '' || $instanceHost === '') {
            throw new CrmException('invalid_cursor', 'The Salesforce pagination cursor is empty.', 502);
        }

        if (str_starts_with($nextUrl, '/')) {
            if (str_contains($nextUrl, '..') || str_contains($nextUrl, '@') || str_contains($nextUrl, '://')
                || preg_match('#^/services/data/v\d+\.\d+/query/[A-Za-z0-9._-]+$#', $nextUrl) !== 1) {
                throw new CrmException('invalid_cursor', 'The Salesforce pagination cursor is not valid.', 502);
            }

            return rtrim($instanceUrl, '/').$nextUrl;
        }

        $parts = @parse_url($nextUrl);

        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || strtolower((string) ($parts['host'] ?? '')) !== $instanceHost
        ) {
            throw new CrmException('invalid_cursor', 'The Salesforce pagination cursor points outside the connected instance.', 502);
        }

        $path = (string) ($parts['path'] ?? '');

        if (str_contains($path, '..') || preg_match('#^/services/data/v\d+\.\d+/query/[A-Za-z0-9._-]+$#', $path) !== 1) {
            throw new CrmException('invalid_cursor', 'The Salesforce pagination cursor path is not valid.', 502);
        }

        return 'https://'.$instanceHost.$path.(isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '');
    }

    /** Builds a safe, allowlisted SOQL SELECT query for one Salesforce object. */
    public static function buildSoql(string $object, string $sinceIso): string
    {
        if (! isset(self::SALESFORCE_FIELDS[$object])) {
            throw new CrmException('bad_scope', 'Unsupported Salesforce object.', 422);
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $sinceIso) !== 1) {
            throw new CrmException('bad_cursor', 'Invalid Salesforce checkpoint timestamp.', 422);
        }

        $fields = implode(', ', self::SALESFORCE_FIELDS[$object]);

        return sprintf('SELECT %s FROM %s WHERE LastModifiedDate >= %s ORDER BY LastModifiedDate ASC', $fields, $object, $sinceIso);
    }
}
