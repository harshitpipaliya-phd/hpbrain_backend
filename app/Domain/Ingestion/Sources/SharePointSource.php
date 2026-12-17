<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Microsoft\MicrosoftException;
use App\Domain\Microsoft\MicrosoftGraphClient;
use App\Domain\Microsoft\TextExcerpt;

/**
 * SharePoint's adapter on the existing ingestion seam: one chosen document
 * library (optionally one folder inside it) becomes one row per FILE in the same
 * IngestionBatch every other source produces.
 *
 * DELTA. The first run reads the drive's delta from the root; the final
 * @odata.deltaLink is the checkpoint, so later runs receive only what changed.
 * Business drives support delta only from the ROOT, so a folder scope is applied
 * by filtering: an item is in scope when its parent folder is the chosen folder
 * or inside it. Graph often OMITS parentReference.path in delta results, so
 * membership is tracked by folder ids (the in-scope folder set is part of the
 * checkpoint) and the path prefix is used as well whenever Graph does send it.
 *
 * REMOVALS ARE NOT PROPAGATED. Items Graph reports as deleted are only COUNTED
 * (removedKeys()); the records already in the Brain stay.
 *
 * TEXT only for text-like files (txt, md, csv, json, html/htm, xml, log) up to
 * 2 MB; Word/Excel/PowerPoint/PDF/images are listed by name and details only.
 *
 * Provenance: `_src_connection`, `_src_key` ('item:<id>'), `_src_account`.
 * CHECKPOINT = JSON {v, drive_id, folder_id, delta_link, folders}, exposed by
 * resultCheckpoint() only when the whole delta was read (not truncated).
 */
class SharePointSource implements DataSource
{
    /** The ingestion source type; OneDriveSource reuses this reader on the user's own drive. */
    public const TYPE = 'sharepoint';
    public const HEADERS = ['item_id', 'name', 'mime_type', 'modified_time', 'folder_path', 'web_link', 'text', 'size', '_src_connection', '_src_key', '_src_account'];
    private const TEXT_EXT = ['txt', 'md', 'csv', 'json', 'html', 'htm', 'xml', 'log'];
    /** Folder ids kept in the checkpoint; beyond this the checkpoint is dropped (full read next time) rather than made wrong. */
    private const MAX_TRACKED_FOLDERS = 5000;

    private ?string $checkpoint = null;
    private bool $stateReset = false;

    /** @var array<int, string> */
    private array $removed = [];

    /** @var array<int, string> */
    private array $notes = [];

    public bool $truncated = false;

    /** @param array<string, mixed> $scope {site_id, drive_id, folder_id?, folder_path?} */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $connectionId,
        private readonly MicrosoftGraphClient $graph,
        private readonly array $scope,
        private readonly string $account,
    ) {
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        $files = $this->collect($sinceCheckpoint);
        $excerpt = (int) config('brain.microsoft.text_excerpt_chars', 4000);
        $driveId = (string) $this->scope['drive_id'];

        $stream = function () use ($files, $excerpt, $driveId): \Generator {
            foreach ($files as $i => $f) {
                yield $i => $this->shape($f, $this->text($driveId, $f, $excerpt));
            }
        };

        return new IngestionBatch(
            tenantId: $this->tenantId,
            sourceKey: static::sourceKey($this->connectionId),
            sourceType: static::TYPE,
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: static::TYPE.':'.$this->connectionId,
            rowStream: $stream,
            streamCount: count($files),
            streamHeaders: self::HEADERS,
            streamSample: array_map(fn (array $f) => $this->shape($f, ''), array_slice($files, 0, 5)),
        );
    }

    /** The checkpoint to persist after a clean write, or null (none this run). */
    public function resultCheckpoint(): ?string
    {
        return $this->checkpoint;
    }

    /** True when saved delta state was discarded this run (expired or no longer applicable): the stored one must not be kept. */
    public function stateWasReset(): bool
    {
        return $this->stateReset;
    }

    /** @return array<int, string> natural keys Graph reported as deleted (not propagated) */
    public function removedKeys(): array
    {
        return $this->removed;
    }

    /** @return array<int, string> honest one-line notes for last_sync_message (removals are added by the service) */
    public function notes(): array
    {
        return $this->notes;
    }

    /** @return array<int, array<string, mixed>> in-scope files, oldest-modified first */
    private function collect(?string $since): array
    {
        $state = $this->readState($since);
        $link = $state['delta_link'] ?? null;
        $known = $state['folders'] ?? [];

        try {
            $read = $this->readDelta($link);
        } catch (MicrosoftException $e) {
            if ($e->errorCode !== 'delta_expired' || $link === null) {
                throw $e;
            }

            // 410 Gone: Graph no longer honours the saved cursor. Start over from the root.
            $this->stateReset = true;
            $this->notes[] = 'The saved change token expired; a full resync was done.';
            $known = [];
            $read = $this->readDelta(null);
        }

        if ($since !== null && $state === []) {
            $this->stateReset = true;   // the saved state did not fit this scope: it was not used
        }

        $folderId = $this->scope['folder_id'] ?? null;
        $folderId = is_string($folderId) && $folderId !== '' ? $folderId : null;
        $scopePath = is_string($this->scope['folder_path'] ?? null) && $this->scope['folder_path'] !== '' ? '/'.trim((string) $this->scope['folder_path'], '/') : null;
        $inScope = $folderId === null ? null : $this->folderSet($read['folders'], $known, $folderId, $scopePath);

        $files = [];

        foreach ($read['files'] as $f) {
            $parentPath = MicrosoftGraphClient::pathOf($f['parentReference']['path'] ?? null);

            if ($inScope !== null && ! $this->within((string) ($f['parentReference']['id'] ?? ''), $parentPath, $inScope, $scopePath)) {
                continue;
            }

            $f['_path'] = $parentPath ?? '';
            $files[] = $f;
        }

        foreach ($read['removed'] as $id) {
            $this->removed[] = self::itemKey($id);
        }

        usort($files, fn (array $a, array $b) => strcmp((string) ($a['lastModifiedDateTime'] ?? ''), (string) ($b['lastModifiedDateTime'] ?? '')));
        $max = (int) config('brain.microsoft.max_files', 2000);

        if ($read['truncated'] || count($files) > $max) {
            $this->truncated = true;
            $this->notes[] = 'Only the first '.$max.' files were read (limit reached); the rest are not imported.';
            $files = array_slice($files, 0, $max);
        } elseif ($read['delta'] !== null) {
            $folders = $inScope === null ? [] : array_keys($inScope);

            if (count($folders) <= self::MAX_TRACKED_FOLDERS) {
                $this->checkpoint = json_encode([
                    'v' => 1, 'drive_id' => (string) $this->scope['drive_id'], 'folder_id' => $folderId,
                    'delta_link' => $read['delta'], 'folders' => $folders,
                ], JSON_UNESCAPED_SLASHES) ?: null;
            } else {
                $this->notes[] = 'The chosen folder has too many sub-folders to track changes; each sync re-reads it in full.';
            }
        }

        return $files;
    }

    /**
     * Saved state, only when it belongs to exactly this drive and folder; otherwise [].
     *
     * @return array<string, mixed>
     */
    private function readState(?string $since): array
    {
        if ($since === null) {
            return [];
        }

        $s = json_decode($since, true);
        $folder = $this->scope['folder_id'] ?? null;
        $folder = is_string($folder) && $folder !== '' ? $folder : null;

        if (! is_array($s) || ($s['v'] ?? null) !== 1 || ($s['drive_id'] ?? null) !== ($this->scope['drive_id'] ?? null)
            || ($s['folder_id'] ?? null) !== $folder || ! is_string($s['delta_link'] ?? null)) {
            return [];
        }

        return ['delta_link' => $s['delta_link'], 'folders' => array_values(array_filter((array) ($s['folders'] ?? []), 'is_string'))];
    }

    /**
     * Pages through a delta. Every link followed is re-validated (https + graph.microsoft.com).
     *
     * @return array{files: array<int, array<string, mixed>>, folders: array<int, array<string, mixed>>, removed: array<int, string>, delta: ?string, truncated: bool}
     */
    private function readDelta(?string $link): array
    {
        $driveId = MicrosoftGraphClient::safeId((string) $this->scope['drive_id'], 'drive id');
        $url = $link ?? '/drives/'.$driveId.'/root/delta';
        $query = $link === null ? ['$select' => 'id,name,size,file,folder,deleted,parentReference,lastModifiedDateTime,webUrl', '$top' => 200] : [];
        $max = (int) config('brain.microsoft.max_files', 2000);
        $rawCap = ($this->scope['folder_id'] ?? null) ? $max * 5 : $max;
        $out = ['files' => [], 'folders' => [], 'removed' => [], 'delta' => null, 'truncated' => false];
        $seenFiles = [];

        do {
            $page = $this->graph->deltaPage($url, $query);
            $query = [];

            foreach ($page['items'] as $item) {
                $id = (string) ($item['id'] ?? '');

                if ($id === '') {
                    continue;
                }

                if (isset($item['deleted'])) {
                    $out['removed'][] = $id;
                } elseif (isset($item['folder'])) {
                    $out['folders'][$id] = $item;
                } elseif (isset($item['file'])) {
                    $seenFiles[$id] = $item;   // a later page's version of the same item wins
                }
            }

            $url = $page['next'];
            $out['delta'] = $page['delta'];

            if ($url !== null && count($seenFiles) >= $rawCap) {
                $out['truncated'] = true;
                $out['delta'] = null;
                break;
            }
        } while ($url !== null);

        $out['files'] = array_values($seenFiles);
        $out['folders'] = array_values($out['folders']);

        return $out;
    }

    /**
     * Ids of the folders inside the chosen one. Starts from the saved set minus every folder
     * this round re-reported (they may have moved), then adds round folders whose parent is in
     * the set (by id, or by path prefix when Graph sent the path) until nothing changes.
     *
     * @param  array<int, array<string, mixed>>  $round
     * @param  array<int, string>  $known
     * @return array<string, true>
     */
    private function folderSet(array $round, array $known, string $chosen, ?string $scopePath): array
    {
        $roundIds = array_flip(array_map(fn (array $f) => (string) $f['id'], $round));
        $set = [$chosen => true];

        foreach ($known as $id) {
            if (! isset($roundIds[$id])) {
                $set[$id] = true;
            }
        }

        do {
            $grew = false;

            foreach ($round as $f) {
                $id = (string) $f['id'];

                if (! isset($set[$id]) && $this->within((string) ($f['parentReference']['id'] ?? ''), MicrosoftGraphClient::pathOf($f['parentReference']['path'] ?? null), $set, $scopePath)) {
                    $set[$id] = true;
                    $grew = true;
                }
            }
        } while ($grew);

        return $set;
    }

    /** @param array<string, true> $set */
    private function within(string $parentId, ?string $parentPath, array $set, ?string $scopePath): bool
    {
        if ($parentId !== '' && isset($set[$parentId])) {
            return true;
        }

        return $scopePath !== null && $parentPath !== null && ($parentPath === $scopePath || str_starts_with($parentPath, $scopePath.'/'));
    }

    /** @param array<string, mixed> $f */
    private function text(string $driveId, array $f, int $excerpt): string
    {
        $name = (string) ($f['name'] ?? '');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mime = (string) ($f['file']['mimeType'] ?? '');

        if (! in_array($ext, self::TEXT_EXT, true) && ! str_starts_with($mime, 'text/')) {
            return '';
        }

        if ((int) ($f['size'] ?? 0) > MicrosoftGraphClient::MAX_DOWNLOAD_BYTES) {
            return '';
        }

        try {
            $body = $this->graph->download($driveId, (string) $f['id']);
        } catch (MicrosoftException $e) {
            if ($e->errorCode === 'bad_id') {
                return '';   // an id we will not put in a URL: listed without text
            }

            throw $e;
        }

        if ($body === null) {
            return '';
        }

        $isHtml = in_array($ext, ['html', 'htm'], true) || $mime === 'text/html';

        return TextExcerpt::clip($isHtml ? TextExcerpt::fromHtml($body) : $body, $excerpt);
    }

    /** @param array<string, mixed> $f @return array<string, string|int> */
    private function shape(array $f, string $text): array
    {
        return [
            'item_id' => (string) $f['id'],
            'name' => (string) ($f['name'] ?? ''),
            'mime_type' => (string) ($f['file']['mimeType'] ?? ''),
            'modified_time' => (string) ($f['lastModifiedDateTime'] ?? ''),
            'folder_path' => (string) ($f['_path'] ?? ''),
            'web_link' => (string) ($f['webUrl'] ?? ''),
            'text' => $text,
            'size' => (int) ($f['size'] ?? 0),
            '_src_connection' => $this->connectionId,
            '_src_key' => self::itemKey((string) $f['id']),
            '_src_account' => $this->account,
        ];
    }

    /** Natural keys are VARCHAR(191): an unusually long id is hashed rather than rejected. */
    public static function itemKey(string $id): string
    {
        return strlen($id) <= 180 ? 'item:'.$id : 'item:h:'.sha1($id);
    }

    public static function datasetName(string $connectionId): string
    {
        return 'sharepoint_'.substr(str_replace('-', '', $connectionId), 0, 8).'_files';
    }

    public static function sourceKey(string $connectionId): string
    {
        return substr('sharepoint:'.$connectionId, 0, 190);
    }
}
