<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\AtlassianNotion\AtlassianClient;
use App\Domain\AtlassianNotion\AtlassianNotionException;
use App\Domain\AtlassianNotion\AtlassianText;
use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;

/**
 * Confluence Cloud adapter on the existing ingestion seam (`sourceType = 'confluence'`).
 *
 * Reads pages via Confluence REST v2 from the selected spaces (up to 10), converts
 * `body.storage` HTML via TextExcerpt::fromHtml + clip (4000 chars), and tracks incremental
 * checkpoints by version number and modified timestamp.
 */
final class ConfluenceSource implements DataSource
{
    public const HEADERS = [
        'page_id',
        'space_id',
        'space_name',
        'title',
        'status',
        'version',
        'author_id',
        'modified_at',
        'url',
        'body_excerpt',
        '_src_connection',
        '_src_key',
        '_src_account',
    ];

    private ?string $checkpoint = null;
    private bool $stateReset = false;

    /** @var array<int, string> */
    private array $notes = [];
    private int $inaccessible = 0;
    public bool $truncated = false;

    /** @param array<string, mixed> $scope {site_id, site_url?, space_ids, space_names?} */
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
            sourceType: 'confluence',
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 'confluence:'.$this->connectionId,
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
        $parts = $this->notes;

        if ($this->inaccessible > 0) {
            $parts[] = $this->inaccessible.' Confluence space'.($this->inaccessible === 1 ? '' : 's').' could not be read.';
        }

        return $parts;
    }

    /** @return array<int, array<string, string>> */
    private function collect(?string $since): array
    {
        $siteId = (string) ($this->scope['site_id'] ?? '');
        $siteUrl = rtrim((string) ($this->scope['site_url'] ?? ''), '/');
        $spaceIds = array_values(array_unique(array_map('strval', (array) ($this->scope['space_ids'] ?? []))));
        sort($spaceIds);
        $spaceNames = (array) ($this->scope['space_names'] ?? []);

        $state = $this->readState($since, $siteId, $spaceIds);

        if ($since !== null && $state === []) {
            $this->stateReset = true;
        }

        $latestSaved = $state['latest_modified'] ?? null;
        $savedVersions = $state['versions'] ?? [];
        $maxPages = (int) config('brain.atlassian_notion.confluence.max_pages', 1000);
        $maxChars = (int) config('brain.atlassian_notion.confluence.text_excerpt_chars', 4000);

        $rows = [];
        $newestModified = $latestSaved;
        $newVersions = $savedVersions;

        foreach ($spaceIds as $sid) {
            if (count($rows) >= $maxPages) {
                $this->truncated = true;
                break;
            }

            $sname = (string) ($spaceNames[$sid] ?? $sid);

            try {
                $this->collectSpace($siteId, $siteUrl, $sid, $sname, $latestSaved, $savedVersions, $newestModified, $newVersions, $maxPages, $maxChars, $rows);
            } catch (AtlassianNotionException $e) {
                if (in_array($e->errorCode, ['forbidden', 'not_found'], true)) {
                    $this->inaccessible++;
                    continue;
                }

                throw $e;
            }
        }

        if ($this->truncated) {
            $this->notes[] = 'The Confluence page limit was reached; the rest was not imported.';
        } elseif ($newestModified !== null || $newVersions !== []) {
            $this->checkpoint = json_encode([
                'v' => 1,
                'site_id' => $siteId,
                'space_ids' => $spaceIds,
                'latest_modified' => $newestModified,
                'versions' => array_slice($newVersions, -2000, null, true),
            ], JSON_UNESCAPED_SLASHES) ?: null;
        }

        return array_values($rows);
    }

    /**
     * @param  array<int, string>  $spaceIds sorted
     * @return array{latest_modified?: string, versions?: array<string, int>}
     */
    private function readState(?string $since, string $siteId, array $spaceIds): array
    {
        if ($since === null) {
            return [];
        }

        $s = json_decode($since, true);

        if (! is_array($s) || ($s['v'] ?? null) !== 1 || ($s['site_id'] ?? null) !== $siteId || ($s['space_ids'] ?? null) !== $spaceIds) {
            return [];
        }

        $versions = [];

        foreach ((array) ($s['versions'] ?? []) as $pid => $ver) {
            if (is_numeric($ver)) {
                $versions[(string) $pid] = (int) $ver;
            }
        }

        return [
            'latest_modified' => is_string($s['latest_modified'] ?? null) && $s['latest_modified'] !== '' ? $s['latest_modified'] : null,
            'versions' => $versions,
        ];
    }

    /**
     * @param  array<string, int>  $savedVersions
     * @param  array<string, int>  $newVersions
     * @param  array<string, array<string, string>>  $rows
     */
    private function collectSpace(
        string $siteId,
        string $siteUrl,
        string $spaceId,
        string $spaceName,
        ?string $latestSaved,
        array $savedVersions,
        ?string &$newestModified,
        array &$newVersions,
        int $maxPages,
        int $maxChars,
        array &$rows,
    ): void {
        $cursor = null;

        for ($p = 0; $p < 50; $p++) {
            $res = $this->atlassian->confluenceSpacePages($siteId, $spaceId, $cursor);
            $stopSpace = false;

            foreach ($res['results'] as $page) {
                $pid = (string) ($page['id'] ?? '');

                if ($pid === '') {
                    continue;
                }

                $version = (int) ($page['version']['number'] ?? 1);
                $modifiedAt = (string) ($page['version']['createdAt'] ?? ($page['createdAt'] ?? ''));

                if ($modifiedAt !== '' && ($newestModified === null || strcmp($modifiedAt, $newestModified) > 0)) {
                    $newestModified = $modifiedAt;
                }

                $knownVersion = $savedVersions[$pid] ?? 0;
                $unchangedByTime = $latestSaved !== null && $modifiedAt !== '' && strcmp($modifiedAt, $latestSaved) <= 0;
                $unchangedByVer = $knownVersion > 0 && $version <= $knownVersion;

                if ($unchangedByTime && ($unchangedByVer || $knownVersion === 0)) {
                    $stopSpace = true;
                    continue;
                }

                $newVersions[$pid] = $version;
                $html = (string) ($page['body']['storage']['value'] ?? '');
                $excerpt = AtlassianText::htmlExcerpt($html, $maxChars);
                $webui = (string) ($page['_links']['webui'] ?? '');
                $url = $siteUrl !== '' && $webui !== '' ? $siteUrl.'/wiki'.$webui : '';
                $key = 'page:'.$siteId.':'.$pid;

                $rows[$key] = [
                    'page_id' => $pid,
                    'space_id' => $spaceId,
                    'space_name' => $spaceName,
                    'title' => AtlassianText::label((string) ($page['title'] ?? $pid)),
                    'status' => (string) ($page['status'] ?? 'current'),
                    'version' => (string) $version,
                    'author_id' => (string) ($page['version']['authorId'] ?? ($page['authorId'] ?? '')),
                    'modified_at' => $modifiedAt,
                    'url' => $url,
                    'body_excerpt' => $excerpt,
                    '_src_connection' => $this->connectionId,
                    '_src_key' => $key,
                    '_src_account' => $this->account,
                ];

                if (count($rows) >= $maxPages) {
                    $this->truncated = true;

                    return;
                }
            }

            if ($stopSpace || $res['next_cursor'] === null) {
                return;
            }

            $cursor = $res['next_cursor'];
        }
    }

    public static function datasetName(string $connectionId): string
    {
        return 'confluence_'.substr(str_replace('-', '', $connectionId), 0, 8).'_pages';
    }

    public static function sourceKey(string $connectionId): string
    {
        return substr('confluence:'.$connectionId, 0, 190);
    }
}
