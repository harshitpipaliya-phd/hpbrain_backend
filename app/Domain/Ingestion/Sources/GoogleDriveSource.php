<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\GoogleDrive\GoogleDriveClient;
use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;

/**
 * Google Drive's adapter on the existing ingestion seam: one chosen folder (and
 * its sub-folders, bounded by depth and file count) becomes one row per file in
 * the same IngestionBatch every other source produces. Past this file it is the
 * existing pipeline — preview, field map, dedupe, operational records.
 *
 * ONE row per file: id, name, type, modified time, folder path, link, and a
 * bounded plain-text excerpt for Google Docs, Sheets and text files. Binary
 * files (PDF, images) are listed by name and metadata only; their content is
 * not read.
 *
 * Provenance: `_src_connection`, `_src_key` (the Drive file id), `_src_account`.
 * CHECKPOINT: the highest modifiedTime actually read, exposed only after the
 * batch was consumed, so a cut-short read resumes where it stopped.
 */
final class GoogleDriveSource implements DataSource
{
    public const HEADERS = ['file_id', 'name', 'mime_type', 'modified_time', 'folder_path', 'web_link', 'text', '_src_connection', '_src_key', '_src_account'];

    private ?string $highest = null;

    public bool $truncated = false;

    public function __construct(
        private readonly string $tenantId,
        private readonly string $connectionId,
        private readonly string $accessToken,
        private readonly string $folderId,
        private readonly string $folderName,
        private readonly string $account,
        private readonly GoogleDriveClient $drive,
    ) {
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        $files = $this->collect($sinceCheckpoint);
        $excerpt = (int) config('brain.google_drive.text_excerpt_chars', 4000);

        $stream = function () use ($files, $excerpt): \Generator {
            $this->highest = null;

            foreach ($files as $i => $f) {
                $row = $this->shape($f, $this->drive->text($this->accessToken, $f, $excerpt) ?? '');
                $this->highest = (string) $f['modifiedTime'];

                yield $i => $row;
            }
        };

        return new IngestionBatch(
            tenantId: $this->tenantId,
            sourceKey: self::sourceKey($this->connectionId),
            sourceType: 'google_drive',
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 'gdrive:'.$this->connectionId,
            rowStream: $stream,
            streamCount: count($files),
            streamHeaders: self::HEADERS,
            streamSample: array_map(fn (array $f) => $this->shape($f, ''), array_slice($files, 0, 5)),
        );
    }

    public function resultCheckpoint(): ?string
    {
        return $this->highest;
    }

    /** @return array<int, array<string, mixed>> files ordered oldest-modified first */
    private function collect(?string $since): array
    {
        $max = (int) config('brain.google_drive.max_files', 2000);
        $depthMax = (int) config('brain.google_drive.max_folder_depth', 3);
        $queue = [[$this->folderId, $this->folderName, 0]];
        $seen = [$this->folderId => true];
        $files = [];

        while ($queue !== []) {
            [$id, $path, $depth] = array_shift($queue);

            foreach ($this->drive->files($this->accessToken, $id) as $f) {
                if ($since !== null && (string) ($f['modifiedTime'] ?? '') < $since) {
                    continue;
                }

                $f['_path'] = $path;
                $files[] = $f;
            }

            if ($depth < $depthMax) {
                foreach ($this->drive->folders($this->accessToken, $id) as $sub) {
                    if (! isset($seen[$sub['id']])) {
                        $seen[$sub['id']] = true;
                        $queue[] = [$sub['id'], $path.' / '.$sub['name'], $depth + 1];
                    }
                }
            }

            if (count($files) >= $max) {
                break;
            }
        }

        usort($files, fn (array $a, array $b) => strcmp((string) $a['modifiedTime'], (string) $b['modifiedTime']));
        $this->truncated = count($files) > $max;

        return array_slice($files, 0, $max);
    }

    /** @param array<string, mixed> $f @return array<string, string> */
    private function shape(array $f, string $text): array
    {
        return [
            'file_id' => (string) $f['id'],
            'name' => (string) ($f['name'] ?? ''),
            'mime_type' => (string) ($f['mimeType'] ?? ''),
            'modified_time' => (string) ($f['modifiedTime'] ?? ''),
            'folder_path' => (string) ($f['_path'] ?? ''),
            'web_link' => (string) ($f['webViewLink'] ?? ''),
            'text' => $text,
            '_src_connection' => $this->connectionId,
            '_src_key' => 'file:'.$f['id'],
            '_src_account' => $this->account,
        ];
    }

    public static function datasetName(string $connectionId): string
    {
        return 'gdrive_'.substr(str_replace('-', '', $connectionId), 0, 8).'_files';
    }

    public static function sourceKey(string $connectionId): string
    {
        return substr('gdrive:'.$connectionId, 0, 190);
    }
}
