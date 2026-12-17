<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\HrIdentity\DarwinboxClient;
use App\Domain\HrIdentity\EntraClient;
use App\Domain\HrIdentity\HrIdentityRules;
use App\Domain\HrIdentity\OktaClient;
use App\Domain\HrIdentity\WorkdayClient;
use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Microsoft\TextExcerpt;

/**
 * Privacy-first Ingestion adapter for Group 5 HR & Identity Connectors
 * (sourceType: 'workday' | 'darwinbox' | 'okta' | 'entra').
 *
 * Strictly emits ONLY minimal organizational directory fields:
 *   worker_id, display_name, department, job_title, location, status,
 *   hire_date, last_login, member_count, record_type, occurred_at.
 * Emails, phones, compensation, SSN/national IDs, passwords, UPNs, and
 * private profile PII are NEVER read or emitted.
 */
final class HrIdentitySource implements DataSource
{
    public const HEADERS = [
        'record_type',
        'worker_id',
        'display_name',
        'department',
        'job_title',
        'location',
        'status',
        'hire_date',
        'last_login',
        'member_count',
        'occurred_at',
        '_src_connection',
        '_src_key',
        '_src_account',
    ];

    public bool $truncated = false;

    public int $skippedNoId = 0;

    private ?string $checkpoint = null;

    /** @var array<int, string> */
    private array $notes = [];

    /**
     * @param  array<string, mixed>  $conn
     * @param  array<string, mixed>  $secretPayload
     */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $connectionId,
        private readonly string $service,
        private readonly array $conn,
        private readonly array $secretPayload,
        private readonly WorkdayClient $workday,
        private readonly DarwinboxClient $darwinbox,
        private readonly OktaClient $okta,
        private readonly EntraClient $entra,
    ) {
        HrIdentityRules::assertService($this->service);
    }

    public static function sourceKey(string $service, string $connectionId): string
    {
        return substr('hr:'.$service.':'.$connectionId, 0, 190);
    }

    public static function datasetName(string $service, string $connectionId): string
    {
        return 'hr_'.$service.'_'.substr(str_replace('-', '', $connectionId), 0, 8);
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        $rows = $this->collect($sinceCheckpoint);

        return new IngestionBatch(
            tenantId: $this->tenantId,
            sourceKey: self::sourceKey($this->service, $this->connectionId),
            sourceType: $this->service,
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: $this->service.':'.$this->connectionId,
            rowStream: function () use ($rows): \Generator {
                foreach ($rows as $i => $row) {
                    yield $i => $row;
                }
            },
            streamCount: count($rows),
            streamHeaders: self::HEADERS,
            streamSample: array_slice($rows, 0, 5),
        );
    }

    public function resultCheckpoint(): ?string
    {
        return $this->checkpoint;
    }

    /** @return array<int, string> */
    public function notes(): array
    {
        return $this->notes;
    }

    /** @return array<int, array<string, string>> */
    private function collect(?string $sinceCheckpoint): array
    {
        $maxPages = max(1, (int) config('brain.hr_identity.max_pages', 50));
        $maxRecords = max(1, (int) config('brain.hr_identity.max_records_per_sync', 10000));
        $nowIso = gmdate('Y-m-d\TH:i:s\Z');

        return match ($this->service) {
            'workday' => $this->collectWorkday($maxRecords, $nowIso),
            'darwinbox' => $this->collectDarwinbox($maxRecords, $nowIso),
            'okta' => $this->collectOkta($sinceCheckpoint, $maxPages, $maxRecords, $nowIso),
            'entra' => $this->collectEntra($maxPages, $maxRecords, $nowIso),
        };
    }

    /** @return array<int, array<string, string>> */
    private function collectWorkday(int $maxRecords, string $nowIso): array
    {
        $fieldMap = HrIdentityRules::validateFieldMap(
            'workday',
            is_array($this->conn['field_map_json'] ?? null) ? $this->conn['field_map_json'] : [],
            true,
        );

        $records = $this->workday->fetchReport(
            (string) $this->conn['base_url'],
            (string) $this->conn['auth_type'],
            $this->conn['username_or_key'] !== null ? (string) $this->conn['username_or_key'] : null,
            (string) ($this->secretPayload['secret'] ?? ''),
        );

        $rows = [];
        $account = (string) ($this->conn['account_name'] ?? 'workday');

        foreach ($records as $raw) {
            $id = $this->pickField($raw, $fieldMap['worker_id'] ?? '');

            if ($id === '') {
                $this->skippedNoId++;
                continue;
            }

            if (count($rows) >= $maxRecords) {
                $this->truncated = true;
                break;
            }

            $name = $this->pickField($raw, $fieldMap['name'] ?? '');
            $hireDate = $this->pickField($raw, $fieldMap['hire_date'] ?? '');
            $key = 'worker:'.$id;

            $rows[$key] = $this->canonicalRow(
                recordType: 'worker',
                workerId: $id,
                displayName: $name !== '' ? $name : $id,
                department: $this->pickField($raw, $fieldMap['department'] ?? ''),
                jobTitle: $this->pickField($raw, $fieldMap['job_title'] ?? ''),
                location: $this->pickField($raw, $fieldMap['location'] ?? ''),
                status: $this->pickField($raw, $fieldMap['status'] ?? '') ?: 'active',
                hireDate: $hireDate,
                lastLogin: '',
                memberCount: '',
                occurredAt: $hireDate !== '' ? $hireDate : $nowIso,
                srcKey: $key,
                account: $account,
            );
        }

        $this->finalizeSnapshotNotes(count($rows), $maxRecords, $nowIso);

        return array_values($rows);
    }

    /** @return array<int, array<string, string>> */
    private function collectDarwinbox(int $maxRecords, string $nowIso): array
    {
        $fieldMap = HrIdentityRules::validateFieldMap(
            'darwinbox',
            is_array($this->conn['field_map_json'] ?? null) ? $this->conn['field_map_json'] : [],
            true,
        );

        $records = $this->darwinbox->fetchEmployees(
            (string) $this->conn['base_url'],
            (string) ($this->secretPayload['api_key'] ?? ''),
            (string) ($this->secretPayload['dataset_key'] ?? ''),
        );

        $rows = [];
        $account = (string) ($this->conn['account_name'] ?? 'darwinbox');

        foreach ($records as $raw) {
            $id = $this->pickField($raw, $fieldMap['employee_id'] ?? '');

            if ($id === '') {
                $this->skippedNoId++;
                continue;
            }

            if (count($rows) >= $maxRecords) {
                $this->truncated = true;
                break;
            }

            $name = $this->pickField($raw, $fieldMap['name'] ?? '');
            $doj = $this->pickField($raw, $fieldMap['date_of_joining'] ?? '');
            $key = 'worker:'.$id;

            $rows[$key] = $this->canonicalRow(
                recordType: 'worker',
                workerId: $id,
                displayName: $name !== '' ? $name : $id,
                department: $this->pickField($raw, $fieldMap['department'] ?? ''),
                jobTitle: $this->pickField($raw, $fieldMap['designation'] ?? ''),
                location: $this->pickField($raw, $fieldMap['location'] ?? ''),
                status: $this->pickField($raw, $fieldMap['status'] ?? '') ?: 'active',
                hireDate: $doj,
                lastLogin: '',
                memberCount: '',
                occurredAt: $doj !== '' ? $doj : $nowIso,
                srcKey: $key,
                account: $account,
            );
        }

        $this->finalizeSnapshotNotes(count($rows), $maxRecords, $nowIso);

        return array_values($rows);
    }

    /** @return array<int, array<string, string>> */
    private function collectOkta(?string $sinceCheckpoint, int $maxPages, int $maxRecords, string $nowIso): array
    {
        $scope = is_array($this->conn['scope_json'] ?? null) ? $this->conn['scope_json'] : [];
        $syncUsers = array_key_exists('sync_users', $scope) ? (bool) $scope['sync_users'] : true;
        $syncGroups = array_key_exists('sync_groups', $scope) ? (bool) $scope['sync_groups'] : true;

        $state = $sinceCheckpoint ? json_decode($sinceCheckpoint, true) : null;
        $sinceIso = is_array($state) && is_string($state['okta_last_updated'] ?? null) ? $state['okta_last_updated'] : null;

        $token = (string) ($this->secretPayload['token'] ?? '');
        $baseUrl = (string) $this->conn['base_url'];
        $account = (string) ($this->conn['account_name'] ?? 'okta');
        $rows = [];
        $latestUpdated = $sinceIso;

        if ($syncUsers) {
            $usersRes = $this->okta->fetchUsers($baseUrl, $token, $sinceIso, $maxPages, $maxRecords);
            $this->truncated = $this->truncated || $usersRes['truncated'];
            $latestUpdated = $usersRes['latest_updated'];

            foreach ($usersRes['records'] as $u) {
                $key = 'user:'.$u['id'];
                $rows[$key] = $this->canonicalRow(
                    recordType: 'user',
                    workerId: $u['id'],
                    displayName: $u['displayName'] !== '' ? $u['displayName'] : $u['id'],
                    department: $u['department'],
                    jobTitle: $u['title'],
                    location: '',
                    status: $u['status'] !== '' ? $u['status'] : 'unknown',
                    hireDate: '',
                    lastLogin: $u['lastLogin'],
                    memberCount: '',
                    occurredAt: $u['lastLogin'] !== '' ? $u['lastLogin'] : $nowIso,
                    srcKey: $key,
                    account: $account,
                );
            }
        }

        if ($syncGroups && count($rows) < $maxRecords) {
            $groupsRes = $this->okta->fetchGroups($baseUrl, $token, $maxPages, $maxRecords - count($rows));
            $this->truncated = $this->truncated || $groupsRes['truncated'];

            foreach ($groupsRes['records'] as $g) {
                $key = 'group:'.$g['id'];
                $rows[$key] = $this->canonicalRow(
                    recordType: 'group',
                    workerId: $g['id'],
                    displayName: $g['name'] !== '' ? $g['name'] : $g['id'],
                    department: 'Identity Group',
                    jobTitle: '',
                    location: '',
                    status: 'active',
                    hireDate: '',
                    lastLogin: '',
                    memberCount: $g['member_count'],
                    occurredAt: $nowIso,
                    srcKey: $key,
                    account: $account,
                );
            }
        }

        if ($this->truncated) {
            $this->notes[] = 'Record or page cap reached; the remaining records were not read.';
        } else {
            $this->checkpoint = json_encode([
                'v' => 1,
                'okta_last_updated' => $latestUpdated,
                'synced_at' => $nowIso,
            ], JSON_UNESCAPED_SLASHES) ?: null;
        }

        $this->notes[] = count($rows).' Okta directory record(s) read.';

        return array_values($rows);
    }

    /** @return array<int, array<string, string>> */
    private function collectEntra(int $maxPages, int $maxRecords, string $nowIso): array
    {
        $scope = is_array($this->conn['scope_json'] ?? null) ? $this->conn['scope_json'] : [];
        $syncUsers = array_key_exists('sync_users', $scope) ? (bool) $scope['sync_users'] : true;
        $syncGroups = array_key_exists('sync_groups', $scope) ? (bool) $scope['sync_groups'] : true;

        $account = (string) ($this->conn['account_name'] ?? 'Microsoft Entra ID');
        $rows = [];

        if ($syncUsers) {
            $usersRes = $this->entra->fetchUsers(null, $maxPages, $maxRecords);
            $this->truncated = $this->truncated || $usersRes['truncated'];

            foreach ($usersRes['records'] as $u) {
                $key = 'user:'.$u['id'];
                $rows[$key] = $this->canonicalRow(
                    recordType: 'user',
                    workerId: $u['id'],
                    displayName: $u['displayName'] !== '' ? $u['displayName'] : $u['id'],
                    department: $u['department'],
                    jobTitle: $u['jobTitle'],
                    location: '',
                    status: $u['accountEnabled'],
                    hireDate: '',
                    lastLogin: '',
                    memberCount: '',
                    occurredAt: $nowIso,
                    srcKey: $key,
                    account: $account,
                );
            }
        }

        if ($syncGroups && count($rows) < $maxRecords) {
            $groupsRes = $this->entra->fetchGroups(null, $maxPages, $maxRecords - count($rows));
            $this->truncated = $this->truncated || $groupsRes['truncated'];

            foreach ($groupsRes['records'] as $g) {
                $key = 'group:'.$g['id'];
                $rows[$key] = $this->canonicalRow(
                    recordType: 'group',
                    workerId: $g['id'],
                    displayName: $g['displayName'] !== '' ? $g['displayName'] : $g['id'],
                    department: 'Identity Group',
                    jobTitle: '',
                    location: '',
                    status: 'active',
                    hireDate: '',
                    lastLogin: '',
                    memberCount: '',
                    occurredAt: $nowIso,
                    srcKey: $key,
                    account: $account,
                );
            }
        }

        if ($this->truncated) {
            $this->notes[] = 'Record or page cap reached; the remaining records were not read.';
        } else {
            $this->checkpoint = json_encode(['v' => 1, 'synced_at' => $nowIso], JSON_UNESCAPED_SLASHES) ?: null;
        }

        $this->notes[] = count($rows).' Entra ID directory record(s) read.';

        return array_values($rows);
    }

    /** @param array<string, mixed> $raw */
    private function pickField(array $raw, string $column): string
    {
        if ($column === '' || ! array_key_exists($column, $raw)) {
            return '';
        }

        $val = $raw[$column];

        if ($val === null || is_array($val)) {
            return '';
        }

        $str = is_bool($val) ? ($val ? 'active' : 'inactive') : (string) $val;

        return TextExcerpt::clip($str, 255);
    }

    /** @return array<string, string> */
    private function canonicalRow(
        string $recordType,
        string $workerId,
        string $displayName,
        string $department,
        string $jobTitle,
        string $location,
        string $status,
        string $hireDate,
        string $lastLogin,
        string $memberCount,
        string $occurredAt,
        string $srcKey,
        string $account,
    ): array {
        return [
            'record_type' => $recordType,
            'worker_id' => TextExcerpt::clip($workerId, 128),
            'display_name' => TextExcerpt::clip($displayName, 200),
            'department' => TextExcerpt::clip($department, 191),
            'job_title' => TextExcerpt::clip($jobTitle, 191),
            'location' => TextExcerpt::clip($location, 191),
            'status' => TextExcerpt::clip($status, 64),
            'hire_date' => TextExcerpt::clip($hireDate, 64),
            'last_login' => TextExcerpt::clip($lastLogin, 64),
            'member_count' => TextExcerpt::clip($memberCount, 32),
            'occurred_at' => TextExcerpt::clip($occurredAt, 64),
            '_src_connection' => $this->connectionId,
            '_src_key' => TextExcerpt::clip($srcKey, 191),
            '_src_account' => TextExcerpt::clip($account, 191),
        ];
    }

    private function finalizeSnapshotNotes(int $count, int $maxRecords, string $nowIso): void
    {
        if ($this->skippedNoId > 0) {
            $this->notes[] = $this->skippedNoId.' row(s) missing an id were skipped.';
        }

        if ($this->truncated) {
            $this->notes[] = 'Stopped at '.$maxRecords.' record(s) cap.';
        } else {
            $this->checkpoint = json_encode(['v' => 1, 'synced_at' => $nowIso, 'count' => $count], JSON_UNESCAPED_SLASHES) ?: null;
        }

        $this->notes[] = $count.' workforce record(s) read.';
    }
}
