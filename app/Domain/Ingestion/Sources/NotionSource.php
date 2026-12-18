<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\AtlassianNotion\AtlassianNotionException;
use App\Domain\AtlassianNotion\AtlassianText;
use App\Domain\AtlassianNotion\NotionClient;
use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;

/**
 * Notion adapter on the existing ingestion seam (`sourceType = 'notion'`).
 *
 * Indexes ticked pages and databases (up to 20 selected items):
 * - Page title, properties summary, and block text excerpt (paragraph, heading_1/2/3,
 *   bulleted_list_item, numbered_list_item, to_do), capped at 4000 characters.
 * - Incremental by `last_edited_time` (per-scope state JSON `{v: 1, item_ids, latest_edited_time}`).
 */
final class NotionSource implements DataSource
{
    public const HEADERS = [
        'page_id',
        'title',
        'parent_type',
        'parent_id',
        'properties_summary',
        'excerpt',
        'url',
        'last_edited_time',
        'created_time',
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

    /** @param array<string, mixed> $scope {items: array<int, array{id: string, type: string, title?: string}>} */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $connectionId,
        private readonly NotionClient $notion,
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
            sourceType: 'notion',
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 'notion:'.$this->connectionId,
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
            $parts[] = $this->inaccessible.' Notion item'.($this->inaccessible === 1 ? '' : 's').' could not be read (share them with the integration).';
        }

        return $parts;
    }

    /** @return array<int, array<string, string>> */
    private function collect(?string $since): array
    {
        $items = array_values(array_filter((array) ($this->scope['items'] ?? []), 'is_array'));
        $itemIds = array_values(array_unique(array_map(fn ($i) => (string) ($i['id'] ?? ''), $items)));
        sort($itemIds);

        $latestSaved = $this->readLatest($since, $itemIds);

        if ($since !== null && $latestSaved === null) {
            $this->stateReset = true;
        }

        $maxPages = (int) config('brain.atlassian_notion.notion.max_pages', 500);
        $maxChars = (int) config('brain.atlassian_notion.notion.text_excerpt_chars', 4000);
        $rows = [];
        $newestEdited = $latestSaved;

        foreach ($items as $item) {
            if (count($rows) >= $maxPages) {
                $this->truncated = true;
                break;
            }

            $id = (string) ($item['id'] ?? '');
            $type = (string) ($item['type'] ?? 'page');

            if ($id === '') {
                continue;
            }

            try {
                if ($type === 'database') {
                    $this->collectDatabase($id, $latestSaved, $newestEdited, $maxPages, $maxChars, $rows);
                } else {
                    $page = $this->notion->page($id);
                    $this->processPage($page, $latestSaved, $newestEdited, $maxChars, $rows);
                }
            } catch (AtlassianNotionException $e) {
                if (in_array($e->errorCode, ['forbidden', 'not_found'], true)) {
                    $this->inaccessible++;
                    continue;
                }

                throw $e;
            }
        }

        if ($this->truncated) {
            $this->notes[] = 'The Notion page limit was reached; the rest was not imported.';
        } elseif ($newestEdited !== null) {
            $this->checkpoint = json_encode([
                'v' => 1,
                'item_ids' => $itemIds,
                'latest_edited_time' => $newestEdited,
            ], JSON_UNESCAPED_SLASHES) ?: null;
        }

        return array_values($rows);
    }

    /** @param array<int, string> $itemIds sorted */
    private function readLatest(?string $since, array $itemIds): ?string
    {
        if ($since === null) {
            return null;
        }

        $s = json_decode($since, true);

        if (! is_array($s) || ($s['v'] ?? null) !== 1 || ($s['item_ids'] ?? null) !== $itemIds) {
            return null;
        }

        $ts = $s['latest_edited_time'] ?? null;

        return is_string($ts) && $ts !== '' ? $ts : null;
    }

    /** @param array<string, array<string, string>> $rows */
    private function collectDatabase(string $dbId, ?string $latestSaved, ?string &$newestEdited, int $maxPages, int $maxChars, array &$rows): void
    {
        $cursor = null;

        for ($p = 0; $p < 20; $p++) {
            $res = $this->notion->databasePages($dbId, $cursor, $latestSaved);

            foreach ($res['results'] as $page) {
                $this->processPage($page, $latestSaved, $newestEdited, $maxChars, $rows);

                if (count($rows) >= $maxPages) {
                    $this->truncated = true;

                    return;
                }
            }

            if (! $res['has_more'] || $res['next_cursor'] === null) {
                return;
            }

            $cursor = $res['next_cursor'];
        }
    }

    /**
     * @param  array<string, mixed>  $page
     * @param  array<string, array<string, string>>  $rows
     */
    private function processPage(array $page, ?string $latestSaved, ?string &$newestEdited, int $maxChars, array &$rows): void
    {
        $pageId = (string) ($page['id'] ?? '');

        if ($pageId === '' || ! empty($page['archived']) || ! empty($page['in_trash'])) {
            return;
        }

        $lastEdited = (string) ($page['last_edited_time'] ?? '');

        if ($lastEdited !== '' && ($newestEdited === null || strcmp($lastEdited, $newestEdited) > 0)) {
            $newestEdited = $lastEdited;
        }

        if ($latestSaved !== null && $lastEdited !== '' && strcmp($lastEdited, $latestSaved) <= 0) {
            return;
        }

        $excerpt = $this->readBlockExcerpt($pageId, $maxChars);
        $title = AtlassianText::notionTitle($page);
        $props = AtlassianText::notionPropertiesSummary((array) ($page['properties'] ?? []), 600);
        $parent = (array) ($page['parent'] ?? []);
        $parentType = (string) ($parent['type'] ?? 'workspace');
        $parentId = (string) ($parent[$parentType] ?? '');
        $key = 'page:'.strtolower($pageId);

        $rows[$key] = [
            'page_id' => strtolower($pageId),
            'title' => $title,
            'parent_type' => $parentType,
            'parent_id' => $parentId,
            'properties_summary' => $props,
            'excerpt' => $excerpt,
            'url' => (string) ($page['url'] ?? ''),
            'last_edited_time' => $lastEdited,
            'created_time' => (string) ($page['created_time'] ?? ''),
            '_src_connection' => $this->connectionId,
            '_src_key' => $key,
            '_src_account' => $this->account,
        ];
    }

    private function readBlockExcerpt(string $pageId, int $maxChars): string
    {
        $chunks = [];
        $totalLen = 0;
        $cursor = null;

        for ($p = 0; $p < 10; $p++) {
            $res = $this->notion->blockChildren($pageId, $cursor);
            $part = AtlassianText::notionBlocksExcerpt($res['results']);

            if ($part !== '') {
                $chunks[] = $part;
                $totalLen += mb_strlen($part);

                if ($totalLen >= $maxChars) {
                    break;
                }
            }

            if (! $res['has_more'] || $res['next_cursor'] === null) {
                break;
            }

            $cursor = $res['next_cursor'];
        }

        return AtlassianText::clip(implode("\n", $chunks), $maxChars);
    }

    public static function datasetName(string $connectionId): string
    {
        return 'notion_'.substr(str_replace('-', '', $connectionId), 0, 8).'_pages';
    }

    public static function sourceKey(string $connectionId): string
    {
        return substr('notion:'.$connectionId, 0, 190);
    }
}
