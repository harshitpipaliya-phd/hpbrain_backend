<?php

declare(strict_types=1);

namespace App\Domain\CatalogLineageGithub;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\Microsoft\TextExcerpt;

/**
 * Read-only dbt Cloud Administrative & Discovery API adapter.
 *
 * Host must match cloud.getdbt.com or *.getdbt.com over HTTPS.
 * Reads projects, jobs, runs (status & duration), and Discovery API models
 * (descriptions + test results). Metadata only — never reads warehouse table rows.
 */
final class DbtCloudAdapter
{
    private const STATUS_MAP = [
        1 => 'queued',
        2 => 'starting',
        3 => 'running',
        10 => 'success',
        20 => 'error',
        30 => 'cancelled',
    ];

    public function __construct(private readonly ClgHttpClient $http)
    {
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array<string, mixed>
     */
    public function test(array $conn, string $token): array
    {
        $base = $this->baseUrl($conn);
        $accounts = $this->listAccounts($base, $token);

        if ($accounts === []) {
            throw new ConnectorException('dbt_no_accounts', 'No dbt Cloud accounts were returned for this token.');
        }

        $cfgAccountId = isset($conn['config_json']['account_id']) && is_numeric($conn['config_json']['account_id'])
            ? (int) $conn['config_json']['account_id']
            : null;
        $accountId = $cfgAccountId ?? (int) ($accounts[0]['id'] ?? 0);
        $projects = $accountId > 0 ? $this->listProjects($base, $token, $accountId) : [];

        return [
            'ok' => true,
            'status' => 200,
            'accounts' => array_map(fn ($a) => ['id' => $a['id'] ?? null, 'name' => $a['name'] ?? null], array_slice($accounts, 0, 10)),
            'projects' => array_map(fn ($p) => ['id' => $p['id'] ?? null, 'name' => $p['name'] ?? null], array_slice($projects, 0, 20)),
            'sample' => array_slice(array_map(fn ($p) => [
                'id' => (string) ($p['id'] ?? ''),
                'name' => (string) ($p['name'] ?? ''),
                'state' => (string) ($p['state'] ?? 'active'),
            ], $projects), 0, 3),
        ];
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array{accounts: array<int, array<string, mixed>>, projects: array<int, array<string, mixed>>}
     */
    public function discover(array $conn, string $token): array
    {
        $base = $this->baseUrl($conn);
        $accounts = $this->listAccounts($base, $token);
        $cfgAccountId = isset($conn['config_json']['account_id']) && is_numeric($conn['config_json']['account_id'])
            ? (int) $conn['config_json']['account_id']
            : null;
        $accountId = $cfgAccountId ?? (int) ($accounts[0]['id'] ?? 0);
        $projects = $accountId > 0 ? $this->listProjects($base, $token, $accountId) : [];

        return [
            'accounts' => array_map(fn ($a) => ['id' => (int) ($a['id'] ?? 0), 'name' => (string) ($a['name'] ?? '')], $accounts),
            'projects' => array_map(fn ($p) => ['id' => (int) ($p['id'] ?? 0), 'name' => (string) ($p['name'] ?? '')], $projects),
        ];
    }

    /**
     * @param  array<string, mixed>  $conn
     * @param  array<string, mixed>|null  $checkpoint
     * @return array{rows: array<int, array<string, string>>, checkpoint: ?array<string, mixed>, truncated: bool, notes: array<int, string>}
     */
    public function fetch(array $conn, string $token, ?array $checkpoint): array
    {
        $base = $this->baseUrl($conn);
        $cfg = (array) ($conn['config_json'] ?? []);
        $accounts = $this->listAccounts($base, $token);

        if ($accounts === []) {
            throw new ConnectorException('dbt_no_accounts', 'No dbt Cloud accounts were accessible with this token.');
        }

        $targetAccountId = isset($cfg['account_id']) && is_numeric($cfg['account_id'])
            ? (int) $cfg['account_id']
            : (int) ($accounts[0]['id'] ?? 0);

        $accountName = (string) ($accounts[0]['name'] ?? 'account-'.$targetAccountId);
        foreach ($accounts as $a) {
            if ((int) ($a['id'] ?? 0) === $targetAccountId) {
                $accountName = (string) ($a['name'] ?? $accountName);
                break;
            }
        }

        $maxRecords = (int) config('brain.clg_connectors.max_records_per_sync', 10000);
        $maxPages = (int) config('brain.clg_connectors.max_pages', 50);
        $excerptMax = (int) config('brain.clg_connectors.excerpt_chars', 4000);
        $sinceFinished = isset($checkpoint['last_run_finished_at']) && is_string($checkpoint['last_run_finished_at'])
            ? $checkpoint['last_run_finished_at']
            : null;
        $highestFinished = $sinceFinished;

        $rows = [];
        $truncated = false;
        $notes = [];
        $connId = (string) $conn['id'];

        $addRow = function (array $row) use (&$rows, &$truncated, &$notes, $maxRecords): bool {
            if (count($rows) >= $maxRecords && ! isset($rows[$row['_src_key']])) {
                $truncated = true;
                $notes[] = 'Stopped at the limit of '.number_format($maxRecords).' dbt metadata records.';

                return false;
            }

            $rows[$row['_src_key']] = $row;

            return true;
        };

        $projects = $this->listProjects($base, $token, $targetAccountId);
        $projectFilter = array_values(array_filter(array_map('intval', (array) ($cfg['project_ids'] ?? []))));

        foreach ($projects as $p) {
            $pid = (int) ($p['id'] ?? 0);
            if ($projectFilter !== [] && ! in_array($pid, $projectFilter, true)) {
                continue;
            }
            $pname = (string) ($p['name'] ?? 'project-'.$pid);
            if (! $addRow([
                'kind' => 'project',
                'dbt_id' => (string) $pid,
                'name' => mb_substr($pname, 0, 255),
                'state' => (string) ($p['state'] ?? 'active'),
                'category' => 'dbt:project',
                'owner' => '',
                'duration_seconds' => '',
                'test_summary' => '',
                'text' => TextExcerpt::clip((string) ($p['description'] ?? ''), $excerptMax),
                'occurred_at' => $this->toMysqlDate($p['updated_at'] ?? $p['created_at'] ?? null),
                'subject_ref' => mb_substr('dbt:project:'.$pname, 0, 191),
                '_src_connection' => $connId,
                '_src_key' => 'dbt:project:'.$pid,
                '_src_account' => $accountName,
            ])) {
                break;
            }
        }

        $jobs = $this->listJobs($base, $token, $targetAccountId);
        $environmentIds = [];

        foreach ($jobs as $j) {
            $jid = (int) ($j['id'] ?? 0);
            $pid = (int) ($j['project_id'] ?? 0);
            if ($projectFilter !== [] && ! in_array($pid, $projectFilter, true)) {
                continue;
            }
            if (! empty($j['environment_id'])) {
                $environmentIds[(int) $j['environment_id']] = true;
            }
            $jname = (string) ($j['name'] ?? 'job-'.$jid);
            if (! $addRow([
                'kind' => 'job',
                'dbt_id' => (string) $jid,
                'name' => mb_substr($jname, 0, 255),
                'state' => ((int) ($j['state'] ?? 1)) === 1 ? 'active' : 'inactive',
                'category' => 'dbt:job',
                'owner' => '',
                'duration_seconds' => '',
                'test_summary' => '',
                'text' => TextExcerpt::clip((string) ($j['description'] ?? implode(' ; ', (array) ($j['execute_steps'] ?? []))), $excerptMax),
                'occurred_at' => $this->toMysqlDate($j['updated_at'] ?? $j['created_at'] ?? null),
                'subject_ref' => mb_substr('dbt:job:'.$jname, 0, 191),
                '_src_connection' => $connId,
                '_src_key' => 'dbt:job:'.$jid,
                '_src_account' => $accountName,
            ])) {
                break;
            }
        }

        // Paginate runs (incremental by finished_at)
        $offset = 0;
        $limit = 50;
        $pages = 0;

        while ($pages < $maxPages && ! $truncated) {
            $res = $this->http->request(
                'GET',
                $base.'/api/v2/accounts/'.$targetAccountId.'/runs/',
                ['Authorization' => 'Token '.$token],
                null,
                ['limit' => $limit, 'offset' => $offset, 'order_by' => '-finished_at'],
            );
            $pages++;
            $runs = is_array($res['data']['data'] ?? null) ? $res['data']['data'] : [];

            if ($runs === []) {
                break;
            }

            $stopEarly = false;

            foreach ($runs as $r) {
                if (! is_array($r)) {
                    continue;
                }

                $rid = (int) ($r['id'] ?? 0);
                $pid = (int) ($r['project_id'] ?? 0);
                if ($projectFilter !== [] && ! in_array($pid, $projectFilter, true)) {
                    continue;
                }

                $finishedRaw = is_string($r['finished_at'] ?? null) ? $r['finished_at'] : null;

                if ($sinceFinished !== null && $finishedRaw !== null && strcmp($finishedRaw, $sinceFinished) <= 0) {
                    $stopEarly = true;
                    break;
                }

                if ($finishedRaw !== null && ($highestFinished === null || strcmp($finishedRaw, $highestFinished) > 0)) {
                    $highestFinished = $finishedRaw;
                }

                $statusCode = (int) ($r['status'] ?? 0);
                $statusLabel = self::STATUS_MAP[$statusCode] ?? (string) ($r['status_humanized'] ?? 'unknown');
                $durationSec = isset($r['duration_seconds']) ? (string) (int) $r['duration_seconds']
                    : (is_string($r['duration_humanized'] ?? null) ? $r['duration_humanized'] : '');

                if (! $addRow([
                    'kind' => 'run',
                    'dbt_id' => (string) $rid,
                    'name' => 'Run #'.$rid.' (job '.($r['job_definition_id'] ?? '').')',
                    'state' => $statusLabel,
                    'category' => 'dbt:run',
                    'owner' => '',
                    'duration_seconds' => $durationSec,
                    'test_summary' => '',
                    'text' => TextExcerpt::clip((string) ($r['status_message'] ?? 'Duration: '.$durationSec.'s'), $excerptMax),
                    'occurred_at' => $this->toMysqlDate($finishedRaw ?? $r['created_at'] ?? null),
                    'subject_ref' => 'dbt:run:'.$rid,
                    '_src_connection' => $connId,
                    '_src_key' => 'dbt:run:'.$rid,
                    '_src_account' => $accountName,
                ])) {
                    break 2;
                }
            }

            if ($stopEarly || count($runs) < $limit) {
                break;
            }

            $offset += count($runs);
        }

        // Discovery API: models (descriptions + test results)
        if (! $truncated && $environmentIds !== []) {
            $discoveryUrl = $this->discoveryUrl($base);

            foreach (array_keys($environmentIds) as $envId) {
                if ($truncated) {
                    break;
                }

                $models = $this->queryDiscoveryModels($discoveryUrl, $token, (int) $envId);

                foreach ($models as $m) {
                    $uniqueId = (string) ($m['uniqueId'] ?? '');
                    if ($uniqueId === '') {
                        continue;
                    }

                    $tests = is_array($m['tests'] ?? null) ? $m['tests'] : [];
                    $passed = 0;
                    $failed = 0;
                    foreach ($tests as $t) {
                        $tStatus = strtolower((string) ($t['status'] ?? ''));
                        if ($tStatus === 'pass') {
                            $passed++;
                        } elseif (in_array($tStatus, ['fail', 'error'], true)) {
                            $failed++;
                        }
                    }

                    $testSummary = $tests === [] ? 'no_tests' : sprintf('%d pass, %d fail (%d total)', $passed, $failed, count($tests));
                    $modelState = $failed > 0 ? 'test_failed' : (string) ($m['status'] ?? 'success');

                    if (! $addRow([
                        'kind' => 'model',
                        'dbt_id' => $uniqueId,
                        'name' => mb_substr((string) ($m['name'] ?? $uniqueId), 0, 255),
                        'state' => $modelState,
                        'category' => 'dbt:model',
                        'owner' => mb_substr((string) ($m['meta']['owner'] ?? ''), 0, 191),
                        'duration_seconds' => isset($m['executionTime']) ? (string) $m['executionTime'] : '',
                        'test_summary' => $testSummary,
                        'text' => TextExcerpt::clip(trim((string) ($m['description'] ?? '')."\nTests: ".$testSummary), $excerptMax),
                        'occurred_at' => $this->toMysqlDate($m['runGeneratedAt'] ?? null),
                        'subject_ref' => mb_substr($uniqueId, 0, 191),
                        '_src_connection' => $connId,
                        '_src_key' => 'dbt:model:'.$uniqueId,
                        '_src_account' => $accountName,
                    ])) {
                        break;
                    }
                }
            }
        }

        $nextCp = $highestFinished !== null ? ['last_run_finished_at' => $highestFinished] : $checkpoint;

        return [
            'rows' => array_values($rows),
            'checkpoint' => $truncated ? $checkpoint : $nextCp,
            'truncated' => $truncated,
            'notes' => $notes,
        ];
    }

    /** @param array<string, mixed> $conn */
    private function baseUrl(array $conn): string
    {
        $url = (string) ($conn['base_url'] ?? 'https://cloud.getdbt.com');

        if (($err = ClgRules::validateDbtUrl($url)) !== null) {
            throw new ConnectorException('clg_bad_url', $err);
        }

        return rtrim($url, '/');
    }

    private function discoveryUrl(string $adminBaseUrl): string
    {
        $host = strtolower((string) parse_url($adminBaseUrl, PHP_URL_HOST));

        if (str_starts_with($host, 'metadata.')) {
            return 'https://'.$host.'/graphql';
        }

        return 'https://metadata.'.$host.'/graphql';
    }

    /** @return array<int, array<string, mixed>> */
    private function listAccounts(string $base, string $token): array
    {
        $res = $this->http->request('GET', $base.'/api/v2/accounts/', ['Authorization' => 'Token '.$token]);

        return is_array($res['data']['data'] ?? null) ? $res['data']['data'] : [];
    }

    /** @return array<int, array<string, mixed>> */
    private function listProjects(string $base, string $token, int $accountId): array
    {
        $res = $this->http->request('GET', $base.'/api/v2/accounts/'.$accountId.'/projects/', ['Authorization' => 'Token '.$token]);

        return is_array($res['data']['data'] ?? null) ? $res['data']['data'] : [];
    }

    /** @return array<int, array<string, mixed>> */
    private function listJobs(string $base, string $token, int $accountId): array
    {
        $res = $this->http->request('GET', $base.'/api/v2/accounts/'.$accountId.'/jobs/', ['Authorization' => 'Token '.$token]);

        return is_array($res['data']['data'] ?? null) ? $res['data']['data'] : [];
    }

    /** @return array<int, array<string, mixed>> */
    private function queryDiscoveryModels(string $discoveryUrl, string $token, int $environmentId): array
    {
        $query = 'query($envId: BigInt!, $first: Int) { environment(id: $envId) { applied { models(first: $first) { edges { node { uniqueId name description status executionTime runGeneratedAt meta tests { name status } } } } } } }';

        try {
            $res = $this->http->request(
                'POST',
                $discoveryUrl,
                [
                    'Authorization' => 'Bearer '.$token,
                    'Content-Type' => 'application/json',
                ],
                ['query' => $query, 'variables' => ['envId' => $environmentId, 'first' => 100]],
            );
        } catch (ConnectorException $e) {
            // Discovery API may not be provisioned on all dbt plans; keep Admin API metadata without failing the sync.
            if (in_array($e->errorCode, ['clg_not_found', 'clg_auth_failed'], true)) {
                return [];
            }

            throw $e;
        }

        $edges = $res['data']['data']['environment']['applied']['models']['edges'] ?? [];

        if (! is_array($edges)) {
            return [];
        }

        $models = [];
        foreach ($edges as $edge) {
            if (is_array($edge['node'] ?? null)) {
                $models[] = $edge['node'];
            }
        }

        return $models;
    }

    private function toMysqlDate(mixed $iso): string
    {
        if (! is_string($iso) || trim($iso) === '') {
            return '';
        }

        $ts = strtotime($iso);

        return $ts !== false ? gmdate('Y-m-d H:i:s', $ts) : '';
    }
}
