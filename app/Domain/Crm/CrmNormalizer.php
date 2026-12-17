<?php

declare(strict_types=1);

namespace App\Domain\Crm;

use App\Domain\Microsoft\TextExcerpt;

/**
 * Privacy-first normalizer for Salesforce, HubSpot, and Zoho CRM records.
 *
 * Maps vendor-specific fields into the minimal schema:
 *   id, object_type, name_or_title, stage_or_status, owner, amount, occurred_at, description_excerpt
 * plus provenance fields (_src_connection, _src_key, _src_account).
 *
 * Email, phone, address, and raw personal contact names are NEVER stored.
 */
final class CrmNormalizer
{
    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, string>|null  null when the record has no id
     */
    public static function normalize(
        string $service,
        string $objectType,
        array $raw,
        string $connectionId,
        string $accountLabel,
        int $excerptLimit = 2000,
    ): ?array {
        $mapped = match ($service) {
            'salesforce' => self::fromSalesforce($objectType, $raw, $excerptLimit),
            'hubspot' => self::fromHubSpot($objectType, $raw, $excerptLimit),
            'zohocrm' => self::fromZoho($objectType, $raw, $excerptLimit),
            default => null,
        };

        if ($mapped === null || $mapped['id'] === '') {
            return null;
        }

        $key = $service.':'.$objectType.':'.$mapped['id'];

        return [
            'id' => $mapped['id'],
            'object_type' => $objectType,
            'name_or_title' => $mapped['name_or_title'] !== '' ? $mapped['name_or_title'] : $objectType.' #'.$mapped['id'],
            'stage_or_status' => $mapped['stage_or_status'],
            'owner' => $mapped['owner'],
            'amount' => $mapped['amount'],
            'occurred_at' => $mapped['occurred_at'],
            'description_excerpt' => $mapped['description_excerpt'],
            '_src_connection' => $connectionId,
            '_src_key' => $key,
            '_src_account' => $accountLabel,
        ];
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array{id: string, name_or_title: string, stage_or_status: string, owner: string, amount: string, occurred_at: string, description_excerpt: string}
     */
    private static function fromSalesforce(string $obj, array $r, int $limit): array
    {
        $id = self::str($r['Id'] ?? '');
        $owner = is_array($r['Owner'] ?? null) ? self::str($r['Owner']['Name'] ?? '') : self::str($r['Owner'] ?? '');
        $acctName = is_array($r['Account'] ?? null) ? self::str($r['Account']['Name'] ?? '') : '';

        $nameOrTitle = match ($obj) {
            'Account' => self::str($r['Name'] ?? ''),
            'Contact' => self::firstNonEmpty([self::str($r['Title'] ?? ''), self::str($r['Department'] ?? ''), $acctName]),
            'Opportunity' => self::str($r['Name'] ?? ''),
            'Lead' => self::joinNonEmpty([self::str($r['Company'] ?? ''), self::str($r['Title'] ?? '')], ' — '),
            'Case' => self::str($r['Subject'] ?? ''),
            default => '',
        };

        $stage = match ($obj) {
            'Account' => self::str($r['Type'] ?? ''),
            'Contact' => self::str($r['Department'] ?? ''),
            'Opportunity' => self::str($r['StageName'] ?? ''),
            'Lead', 'Case' => self::str($r['Status'] ?? ''),
            default => '',
        };

        $amount = match ($obj) {
            'Account', 'Lead' => self::amount($r['AnnualRevenue'] ?? null),
            'Opportunity' => self::amount($r['Amount'] ?? null),
            default => '',
        };

        return [
            'id' => $id,
            'name_or_title' => self::clipLine($nameOrTitle, 255),
            'stage_or_status' => self::clipLine($stage, 120),
            'owner' => self::clipLine($owner, 150),
            'amount' => $amount,
            'occurred_at' => self::isoDate($r['LastModifiedDate'] ?? null),
            'description_excerpt' => self::excerpt($r['Description'] ?? '', $limit),
        ];
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array{id: string, name_or_title: string, stage_or_status: string, owner: string, amount: string, occurred_at: string, description_excerpt: string}
     */
    private static function fromHubSpot(string $obj, array $r, int $limit): array
    {
        $id = self::str($r['id'] ?? '');
        $p = is_array($r['properties'] ?? null) ? $r['properties'] : $r;

        $nameOrTitle = match ($obj) {
            'companies' => self::str($p['name'] ?? ''),
            'contacts' => self::str($p['jobtitle'] ?? ''),
            'deals' => self::str($p['dealname'] ?? ''),
            'tickets' => self::str($p['subject'] ?? ''),
            default => '',
        };

        $stage = match ($obj) {
            'companies', 'contacts' => self::str($p['lifecyclestage'] ?? ''),
            'deals' => self::str($p['dealstage'] ?? ''),
            'tickets' => self::str($p['hs_pipeline_stage'] ?? ''),
            default => '',
        };

        $amount = match ($obj) {
            'companies' => self::amount($p['annualrevenue'] ?? null),
            'deals' => self::amount($p['amount'] ?? null),
            default => '',
        };

        $desc = $obj === 'tickets' ? ($p['content'] ?? '') : ($p['description'] ?? '');
        $modified = $p['hs_lastmodifieddate'] ?? ($r['updatedAt'] ?? null);

        return [
            'id' => $id,
            'name_or_title' => self::clipLine($nameOrTitle, 255),
            'stage_or_status' => self::clipLine($stage, 120),
            'owner' => self::clipLine(self::str($p['hubspot_owner_id'] ?? ''), 150),
            'amount' => $amount,
            'occurred_at' => self::isoDate($modified),
            'description_excerpt' => self::excerpt($desc, $limit),
        ];
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array{id: string, name_or_title: string, stage_or_status: string, owner: string, amount: string, occurred_at: string, description_excerpt: string}
     */
    private static function fromZoho(string $obj, array $r, int $limit): array
    {
        $id = self::str($r['id'] ?? '');
        $owner = is_array($r['Owner'] ?? null) ? self::str($r['Owner']['name'] ?? ($r['Owner']['id'] ?? '')) : self::str($r['Owner'] ?? '');
        $acctName = is_array($r['Account_Name'] ?? null) ? self::str($r['Account_Name']['name'] ?? '') : self::str($r['Account_Name'] ?? '');

        $nameOrTitle = match ($obj) {
            'Accounts' => $acctName,
            'Contacts' => self::firstNonEmpty([self::str($r['Title'] ?? ''), self::str($r['Department'] ?? ''), $acctName]),
            'Deals' => self::str($r['Deal_Name'] ?? ''),
            'Leads' => self::joinNonEmpty([self::str($r['Company'] ?? ''), self::str($r['Designation'] ?? '')], ' — '),
            default => '',
        };

        $stage = match ($obj) {
            'Accounts' => self::str($r['Account_Type'] ?? ''),
            'Contacts' => self::str($r['Department'] ?? ''),
            'Deals' => self::str($r['Stage'] ?? ''),
            'Leads' => self::str($r['Lead_Status'] ?? ''),
            default => '',
        };

        $amount = match ($obj) {
            'Accounts', 'Leads' => self::amount($r['Annual_Revenue'] ?? null),
            'Deals' => self::amount($r['Amount'] ?? null),
            default => '',
        };

        return [
            'id' => $id,
            'name_or_title' => self::clipLine($nameOrTitle, 255),
            'stage_or_status' => self::clipLine($stage, 120),
            'owner' => self::clipLine($owner, 150),
            'amount' => $amount,
            'occurred_at' => self::isoDate($r['Modified_Time'] ?? null),
            'description_excerpt' => self::excerpt($r['Description'] ?? '', $limit),
        ];
    }

    public static function isoDate(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }

        if (is_numeric($v)) {
            $num = (int) $v;
            // HubSpot timestamps are often epoch milliseconds (> 1e12).
            $sec = $num > 99999999999 ? intdiv($num, 1000) : $num;

            return $sec > 0 ? gmdate('Y-m-d\TH:i:s\Z', $sec) : '';
        }

        if (! is_string($v)) {
            return '';
        }

        $ts = strtotime(trim($v));

        return $ts !== false ? gmdate('Y-m-d\TH:i:s\Z', $ts) : '';
    }

    private static function excerpt(mixed $v, int $limit): string
    {
        if (! is_scalar($v)) {
            return '';
        }

        return TextExcerpt::clip(TextExcerpt::fromHtml((string) $v), $limit);
    }

    private static function clipLine(string $s, int $max): string
    {
        return TextExcerpt::clip($s, $max);
    }

    private static function amount(mixed $v): string
    {
        if ($v === null || $v === '' || ! is_numeric($v)) {
            return '';
        }

        $num = (float) $v;

        return is_finite($num) ? rtrim(rtrim(number_format($num, 2, '.', ''), '0'), '.') : '';
    }

    private static function str(mixed $v): string
    {
        return is_scalar($v) ? trim((string) $v) : '';
    }

    /** @param array<int, string> $vals */
    private static function firstNonEmpty(array $vals): string
    {
        foreach ($vals as $v) {
            if ($v !== '') {
                return $v;
            }
        }

        return '';
    }

    /** @param array<int, string> $vals */
    private static function joinNonEmpty(array $vals, string $sep): string
    {
        return implode($sep, array_values(array_filter($vals, fn ($v) => $v !== '')));
    }
}
