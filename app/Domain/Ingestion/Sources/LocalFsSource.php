<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Storage\LocalFsGuard;
use App\Domain\Storage\TextFilePolicy;

/**
 * Local File System adapter on the existing ingestion seam (sourceType 'localfs').
 *
 * - Reads only inside an administrator-allowlisted root directory and verified relative subpath.
 * - Re-checks realpath containment on the chosen directory AND on every file before reading.
 * - Text-like files (txt, md, csv, json, html, xml, log, <= 2 MB) are indexed by bounded
 *   excerpt via TextExcerpt; PDF/Office/binary/oversized files are indexed by metadata only.
 * - Incremental checkpoint: JSON {v, root, subpath, seen: {relPath: {mtime, size}}}.
 */
final class LocalFsSource implements DataSource
{
    public const HEADERS = [
        'file_path', 'name', 'extension', 'mime_type', 'size', 'last_modified',
        'root', 'text', '_src_connection', '_src_key', '_src_account',
    ];

    private ?string $checkpoint = null;

    private bool $stateReset = false;

    public bool $truncated = false;

    public int $unchangedCount = 0;

    public int $removedCount = 0;

    public int $skippedSymlinks = 0;

    /** @var array<int, string> */
    private array $notes = [];

    /** @param array<string, mixed> $config {root, subpath?} */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $connectionId,
        private readonly LocalFsGuard $guard,
        private readonly array $config,
    ) {
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        $rootName = (string) ($this->config['root'] ?? '');
        $subpath = (string) ($this->config['subpath'] ?? '');
        $resolved = $this->guard->resolveDirectory($rootName, $subpath);

        $files = $this->collect($resolved, $sinceCheckpoint);
        $maxFileBytes = (int) config('brain.storage.max_file_bytes', 2 * 1024 * 1024);
        $excerptChars = (int) config('brain.storage.text_excerpt_chars', 4000);
        $realRoot = $resolved['real_root'];
        $rootLabel = $this->rootLabel();

        $stream = function () use ($files, $realRoot, $maxFileBytes, $excerptChars, $rootLabel): \Generator {
            foreach ($files as $i => $f) {
                $text = $this->excerptFor($realRoot, $f, $maxFileBytes, $excerptChars);
                yield $i => $this->shape($f, $rootLabel, $text);
            }
        };

        return new IngestionBatch(
            tenantId: $this->tenantId,
            sourceKey: self::sourceKey($this->connectionId),
            sourceType: 'localfs',
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 'localfs:'.$rootLabel,
            rowStream: $stream,
            streamCount: count($files),
            streamHeaders: self::HEADERS,
            streamSample: array_map(fn (array $f) => $this->shape($f, $rootLabel, ''), array_slice($files, 0, 5)),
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

    private function rootLabel(): string
    {
        $root = (string) ($this->config['root'] ?? '');
        $sub = trim((string) ($this->config['subpath'] ?? ''), '/');

        return $sub !== '' ? $root.'/'.$sub : $root;
    }

    /**
     * @param  array{root_name: string, subpath: string, real_root: string, real_dir: string}  $resolved
     * @return array<int, array{rel_path: string, real_path: string, name: string, size: int, mtime: int}>
     */
    private function collect(array $resolved, ?string $since): array
    {
        $maxFiles = (int) config('brain.local_fs.max_files', config('brain.storage.max_objects', 2000));
        $scan = $this->guard->scanDirectory($resolved['real_root'], $resolved['real_dir'], $maxFiles);

        $this->truncated = $scan['truncated'];
        $this->skippedSymlinks = $scan['skipped_symlinks'];

        if ($this->skippedSymlinks > 0) {
            $this->notes[] = 'Skipped '.$this->skippedSymlinks.' symlink(s) resolving outside the allowed root.';
        }

        if ($this->truncated) {
            $this->notes[] = 'Stopped at the limit of '.number_format($maxFiles).' files per sync; the rest were not read.';
        }

        $prevSeen = $this->readState($since, $resolved['root_name'], $resolved['subpath']);

        if ($since !== null && $prevSeen === null) {
            $this->stateReset = true;
            $prevSeen = [];
        }
        $prevSeen ??= [];

        $changed = [];
        $newSeen = [];

        foreach ($scan['files'] as $f) {
            $rel = $f['rel_path'];
            $newSeen[$rel] = ['mtime' => $f['mtime'], 'size' => $f['size']];

            $prev = $prevSeen[$rel] ?? null;

            if (is_array($prev) && ($prev['mtime'] ?? null) === $f['mtime'] && ($prev['size'] ?? null) === $f['size']) {
                $this->unchangedCount++;
                continue;
            }

            $changed[] = $f;
        }

        if (! $this->truncated) {
            foreach (array_keys($prevSeen) as $oldPath) {
                if (! isset($newSeen[$oldPath])) {
                    $this->removedCount++;
                }
            }

            if ($this->removedCount > 0) {
                $this->notes[] = $this->removedCount.' removed locally (kept in Brain; removals are not propagated).';
            }

            $this->checkpoint = json_encode([
                'v' => 1,
                'root' => $resolved['root_name'],
                'subpath' => $resolved['subpath'],
                'seen' => $newSeen,
            ], JSON_UNESCAPED_SLASHES) ?: null;
        }

        if ($changed === [] && $this->unchangedCount > 0) {
            $this->notes[] = 'No new or modified files since last sync ('.$this->unchangedCount.' unchanged).';
        }

        return $changed;
    }

    /** @return array<string, array{mtime: int, size: int}>|null */
    private function readState(?string $since, string $root, string $subpath): ?array
    {
        if ($since === null) {
            return [];
        }

        $s = json_decode($since, true);

        if (! is_array($s) || ($s['v'] ?? null) !== 1 || ($s['root'] ?? null) !== $root || ($s['subpath'] ?? null) !== $subpath) {
            return null;
        }

        $seen = [];
        foreach ((array) ($s['seen'] ?? []) as $k => $v) {
            if (is_string($k) && is_array($v) && is_int($v['mtime'] ?? null) && is_int($v['size'] ?? null)) {
                $seen[$k] = ['mtime' => $v['mtime'], 'size' => $v['size']];
            }
        }

        return $seen;
    }

    /** @param array{rel_path: string, real_path: string, name: string, size: int, mtime: int} $file */
    private function excerptFor(string $realRoot, array $file, int $maxFileBytes, int $excerptChars): string
    {
        if (! TextFilePolicy::isTextLike($file['name']) || $file['size'] <= 0 || $file['size'] > $maxFileBytes) {
            return '';
        }

        $body = $this->guard->readSafeFile($realRoot, $file['real_path'], $maxFileBytes);

        if ($body === '') {
            return '';
        }

        return TextFilePolicy::excerpt($body, $file['name'], $excerptChars);
    }

    /** @param array{rel_path: string, real_path: string, name: string, size: int, mtime: int} $file @return array<string, string|int> */
    private function shape(array $file, string $rootLabel, string $text): array
    {
        return [
            'file_path' => $file['rel_path'],
            'name' => $file['name'],
            'extension' => TextFilePolicy::extension($file['name']),
            'mime_type' => TextFilePolicy::guessMime($file['name']),
            'size' => $file['size'],
            'last_modified' => gmdate('Y-m-d\TH:i:s\Z', $file['mtime']),
            'root' => $rootLabel,
            'text' => $text,
            '_src_connection' => $this->connectionId,
            '_src_key' => self::fileKey($file['rel_path']),
            '_src_account' => $rootLabel,
        ];
    }

    public static function fileKey(string $relPath): string
    {
        return strlen($relPath) <= 180 ? 'file:'.$relPath : 'file:h:'.sha1($relPath);
    }

    public static function datasetName(string $connectionId): string
    {
        return 'localfs_'.substr(str_replace('-', '', $connectionId), 0, 8).'_files';
    }

    public static function sourceKey(string $connectionId): string
    {
        return substr('localfs:'.$connectionId, 0, 190);
    }
}
