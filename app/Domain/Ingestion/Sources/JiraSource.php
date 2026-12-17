<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\AtlassianNotion\AtlassianClient;
use App\Domain\AtlassianNotion\AtlassianText;
use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;

/**
 * Jira Cloud adapter on the existing ingestion seam (`sourceType = 'jira'`).
 *
 * Searches issues across up to 10 selected projects via JQL (`updated >= checkpoint` when incremental),
 * indexing key, summary, status, assignee display name, priority, labels, description excerpt,
 * and recent comments excerpt (all bounded).
 */
final class JiraSource implements DataSource
{
    public const HEADERS = [
        'issue_key',
        'project_key',
        'summary',
        'status',
        'issue_type',
        'priority',
        'assignee',
        'labels',
        'description_excerpt',
        'comments_excerpt',
        'updated_at',
        'url',
        '_src_connection',
        '_src_key',
        '_src_account',
    ];

    private ?string $checkpoint = null;
    private bool $stateReset = false;

    /** @var array<int, string> */
    private array $notes = [];
    public bool $truncated = false;

    /** @param array<string, mixed> $scope {site_id, site_url?, project_keys} */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $connectionId,
        private readonly AtlassianClient $atlassian,
        private readonly array $scope,
        private readonly string $account,
    ) {
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        $rows = $this->collect($sinceCheckpoint);

        return new IngestionBatch(
            tenantId: $this->tenantId,
            sourceKey: self::sourceKey($this->connectionId),
            sourceType: 'jira',
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 'jira:'.$this->connectionId,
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

    public function stateWasReset(): bool
    {
        return $this->stateReset;
    }

    /** @return array<int, string> */
    public function notes(): array
    {
        return $this->notes;
    }

    /** @return array<int, array<string, string>> */
    private function collect(?string $since): array
    {
        $siteId = (string) ($this->scope['site_id'] ?? '');
        $siteUrl = rtrim((string) ($this->scope['site_url'] ?? ''), '/');
        $keys = array_values(array_unique(array_map(fn ($k) => AtlassianClient::safeProjectKey((string) $k), (array) ($this->scope['project_keys'] ?? []))));
        sort($keys);

        if ($keys === []) {
            return [];
        }

        $latestSaved = $this->readLatest($since, $siteId, $keys);

        if ($since !== null && $latestSaved === null) {
            $this->stateReset = true;
        }

        $jql = 'project IN ("'.implode('", "', $keys).'")';

        if ($latestSaved !== null && ($ts = strtotime($latestSaved)) !== false) {
            $jql .= ' AND updated >= "'.gmdate('Y-m-d H:i', $ts).'"';
        }

        $jql .= ' ORDER BY updated ASC';

        $maxIssues = (int) config('brain.atlassian_notion.jira.max_issues', 1000);
        $maxDescChars = (int) config('brain.atlassian_notion.jira.description_excerpt_chars', 2000);
        $maxCommentChars = (int) config('brain.atlassian_notion.jira.comments_excerpt_chars', 2000);

        $rows = [];
        $newestUpdated = $latestSaved;
        $nextPageToken = null;
        $startAt = 0;

        for ($p = 0; $p < 50; $p++) {
            $res = $this->atlassian->jiraSearchIssues($siteId, $jql, $nextPageToken, $startAt);

            foreach ($res['issues'] as $issue) {
                $issueKey = (string) ($issue['key'] ?? '');

                if ($issueKey === '') {
                    continue;
                }

                $fields = (array) ($issue['fields'] ?? []);
                $updatedAt = (string) ($fields['updated'] ?? '');

                if ($updatedAt !== '' && ($newestUpdated === null || strcmp($updatedAt, $newestUpdated) > 0)) {
                    $newestUpdated = $updatedAt;
                }

                if ($latestSaved !== null && $updatedAt !== '' && strcmp($updatedAt, $latestSaved) <= 0) {
                    continue;
                }

                $labels = array_values(array_filter(array_map('strval', (array) ($fields['labels'] ?? []))));
                $descRaw = AtlassianText::adfToPlainText($fields['description'] ?? '');
                $commentsExcerpt = $this->commentsExcerpt((array) ($fields['comment']['comments'] ?? []), $maxCommentChars);
                $srcKey = 'issue:'.$siteId.':'.$issueKey;

                $rows[$srcKey] = [
                    'issue_key' => $issueKey,
                    'project_key' => (string) ($fields['project']['key'] ?? explode('-', $issueKey)[0]),
                    'summary' => AtlassianText::label((string) ($fields['summary'] ?? $issueKey)),
                    'status' => (string) ($fields['status']['name'] ?? ''),
                    'issue_type' => (string) ($fields['issuetype']['name'] ?? ''),
                    'priority' => (string) ($fields['priority']['name'] ?? ''),
                    'assignee' => AtlassianText::label((string) ($fields['assignee']['displayName'] ?? '')),
                    'labels' => implode(', ', $labels),
                    'description_excerpt' => AtlassianText::clip($descRaw, $maxDescChars),
                    'comments_excerpt' => $commentsExcerpt,
                    'updated_at' => $updatedAt,
                    'url' => $siteUrl !== '' ? $siteUrl.'/browse/'.$issueKey : '',
                    '_src_connection' => $this->connectionId,
                    '_src_key' => $srcKey,
                    '_src_account' => $this->account,
                ];

                if (count($rows) >= $maxIssues) {
                    $this->truncated = true;
                    break 2;
                }
            }

            if ($res['is_last'] || $res['issues'] === []) {
                break;
            }

            if ($res['next_page_token'] !== null) {
                $nextPageToken = $res['next_page_token'];
            } else {
                $startAt += count($res['issues']);
            }
        }

        if ($this->truncated) {
            $this->notes[] = 'The Jira issue limit was reached; the rest was not imported.';
        } elseif ($newestUpdated !== null) {
            $this->checkpoint = json_encode([
                'v' => 1,
                'site_id' => $siteId,
                'project_keys' => $keys,
                'latest_updated' => $newestUpdated,
            ], JSON_UNESCAPED_SLASHES) ?: null;
        }

        return array_values($rows);
    }

    /** @param array<int, string> $keys sorted */
    private function readLatest(?string $since, string $siteId, array $keys): ?string
    {
        if ($since === null) {
            return null;
        }

        $s = json_decode($since, true);

        if (! is_array($s) || ($s['v'] ?? null) !== 1 || ($s['site_id'] ?? null) !== $siteId || ($s['project_keys'] ?? null) !== $keys) {
            return null;
        }

        $ts = $s['latest_updated'] ?? null;

        return is_string($ts) && $ts !== '' ? $ts : null;
    }

    /** @param array<int, mixed> $comments */
    private function commentsExcerpt(array $comments, int $maxChars): string
    {
        $recent = array_slice($comments, -5);
        $lines = [];

        foreach ($recent as $c) {
            if (! is_array($c)) {
                continue;
            }

            $author = AtlassianText::label((string) ($c['author']['displayName'] ?? 'User'));
            $body = trim(AtlassianText::adfToPlainText($c['body'] ?? ''));

            if ($body !== '') {
                $lines[] = $author.': '.$body;
            }
        }

        return AtlassianText::clip(implode("\n", $lines), $maxChars);
    }

    public static function datasetName(string $connectionId): string
    {
        return 'jira_'.substr(str_replace('-', '', $connectionId), 0, 8).'_issues';
    }

    public static function sourceKey(string $connectionId): string
    {
        return substr('jira:'.$connectionId, 0, 190);
    }
}
