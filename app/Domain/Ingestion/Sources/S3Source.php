<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Storage\S3Client;
use App\Domain\Storage\TextFilePolicy;

/**
 * Amazon S3 adapter on the existing ingestion seam (sourceType 's3').
 *
 * - Lists objects via ListObjectsV2 up to `config('brain.storage.max_objects', 2000)`.
 * - Text-like files (txt, md, csv, json, html, xml, log, <= 2 MB) are fetched with GetObject
 *   and indexed with a bounded plain-text excerpt via TextExcerpt; PDF/Office/binary files or
 *   files larger than 2 MB are indexed by metadata only.
 * - Incremental checkpoint: JSON {v, bucket, prefix, seen: {key: {lm, etag}}}. Only objects
 *   whose LastModified or ETag changed are fetched and emitted; when truncated by the object
 *   cap, no checkpoint is returned so the next sync does not skip unread objects.
 */
final class S3Source implements DataSource
{
    public const HEADERS = [
        'object_key', 'name', 'extension', 'mime_type', 'size', 'etag',
        'last_modified', 'bucket', 'text', '_src_connection', '_src_key', '_src_account',
    ];

    private ?string $checkpoint = null;

    private bool $stateReset = false;

    public bool $truncated = false;

    public int $unchangedCount = 0;

    public int $removedCount = 0;

    /** @var array<int, string> */
    private array $notes = [];

    /** @param array<string, mixed> $config {bucket, region, prefix?, endpoint?} */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $connectionId,
        private readonly S3Client $s3,
        private readonly array $config,
        private readonly string $accessKeyId,
        private readonly string $secretAccessKey,
    ) {
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        $objects = $this->collect($sinceCheckpoint);
        $maxFileBytes = (int) config('brain.storage.max_file_bytes', 2 * 1024 * 1024);
        $excerptChars = (int) config('brain.storage.text_excerpt_chars', 4000);
        $bucket = (string) ($this->config['bucket'] ?? '');

        $stream = function () use ($objects, $maxFileBytes, $excerptChars): \Generator {
            foreach ($objects as $i => $obj) {
                $text = $this->excerptFor($obj, $maxFileBytes, $excerptChars);
                yield $i => $this->shape($obj, $text);
            }
        };

        return new IngestionBatch(
            tenantId: $this->tenantId,
            sourceKey: self::sourceKey($this->connectionId),
            sourceType: 's3',
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 's3:'.$bucket,
            rowStream: $stream,
            streamCount: count($objects),
            streamHeaders: self::HEADERS,
            streamSample: array_map(fn (array $o) => $this->shape($o, ''), array_slice($objects, 0, 5)),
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

    /** @return array<int, array{key: string, last_modified: string, etag: string, size: int}> */
    private function collect(?string $since): array
    {
        $bucket = (string) ($this->config['bucket'] ?? '');
        $prefix = ltrim((string) ($this->config['prefix'] ?? ''), '/');
        $maxObjects = (int) config('brain.storage.max_objects', 2000);

        $prevSeen = $this->readState($since, $bucket, $prefix);

        if ($since !== null && $prevSeen === null) {
            $this->stateReset = true;
            $prevSeen = [];
        }
        $prevSeen ??= [];

        $allObjects = [];
        $token = null;

        do {
            $page = $this->s3->listObjectsV2(
                $this->config,
                $this->accessKeyId,
                $this->secretAccessKey,
                $prefix !== '' ? $prefix : null,
                $token,
            );

            foreach ($page['objects'] as $obj) {
                // Skip zero-byte S3 folder placeholder keys.
                if (str_ends_with($obj['key'], '/')) {
                    continue;
                }

                $allObjects[] = $obj;

                if (count($allObjects) >= $maxObjects) {
                    $this->truncated = true;
                    break 2;
                }
            }

            if ($page['is_truncated'] && $page['next_token'] === null) {
                break;
            }

            $token = $page['is_truncated'] ? $page['next_token'] : null;
        } while ($token !== null);

        if ($this->truncated) {
            $this->notes[] = 'Stopped at the limit of '.number_format($maxObjects).' objects per sync; the rest were not read.';
        }

        $changed = [];
        $newSeen = [];

        foreach ($allObjects as $obj) {
            $key = $obj['key'];
            $newSeen[$key] = ['lm' => $obj['last_modified'], 'etag' => $obj['etag']];

            $prev = $prevSeen[$key] ?? null;

            if (is_array($prev) && ($prev['lm'] ?? null) === $obj['last_modified'] && ($prev['etag'] ?? null) === $obj['etag']) {
                $this->unchangedCount++;
                continue;
            }

            $changed[] = $obj;
        }

        if (! $this->truncated) {
            foreach (array_keys($prevSeen) as $oldKey) {
                if (! isset($newSeen[$oldKey])) {
                    $this->removedCount++;
                }
            }

            if ($this->removedCount > 0) {
                $this->notes[] = $this->removedCount.' removed upstream (kept in Brain; removals are not propagated).';
            }

            $this->checkpoint = json_encode([
                'v' => 1,
                'bucket' => $bucket,
                'prefix' => $prefix,
                'seen' => $newSeen,
            ], JSON_UNESCAPED_SLASHES) ?: null;
        }

        if ($changed === [] && $this->unchangedCount > 0) {
            $this->notes[] = 'No new or modified objects since last sync ('.$this->unchangedCount.' unchanged).';
        }

        return $changed;
    }

    /** @return array<string, array{lm: string, etag: string}>|null */
    private function readState(?string $since, string $bucket, string $prefix): ?array
    {
        if ($since === null) {
            return [];
        }

        $s = json_decode($since, true);

        if (! is_array($s) || ($s['v'] ?? null) !== 1 || ($s['bucket'] ?? null) !== $bucket || ($s['prefix'] ?? null) !== $prefix) {
            return null;
        }

        $seen = [];
        foreach ((array) ($s['seen'] ?? []) as $k => $v) {
            if (is_string($k) && is_array($v) && is_string($v['lm'] ?? null) && is_string($v['etag'] ?? null)) {
                $seen[$k] = ['lm' => $v['lm'], 'etag' => $v['etag']];
            }
        }

        return $seen;
    }

    /** @param array{key: string, last_modified: string, etag: string, size: int} $obj */
    private function excerptFor(array $obj, int $maxFileBytes, int $excerptChars): string
    {
        $name = basename($obj['key']);

        if (! TextFilePolicy::isTextLike($name) || $obj['size'] <= 0 || $obj['size'] > $maxFileBytes) {
            return '';
        }

        $body = $this->s3->getObject(
            $this->config,
            $this->accessKeyId,
            $this->secretAccessKey,
            $obj['key'],
            $maxFileBytes,
        );

        if ($body === null || $body === '') {
            return '';
        }

        return TextFilePolicy::excerpt($body, $name, $excerptChars);
    }

    /** @param array{key: string, last_modified: string, etag: string, size: int} $obj @return array<string, string|int> */
    private function shape(array $obj, string $text): array
    {
        $key = $obj['key'];
        $name = basename($key);

        if ($name === '') {
            $name = $key;
        }

        $bucket = (string) ($this->config['bucket'] ?? '');

        return [
            'object_key' => $key,
            'name' => $name,
            'extension' => TextFilePolicy::extension($name),
            'mime_type' => TextFilePolicy::guessMime($name),
            'size' => $obj['size'],
            'etag' => $obj['etag'],
            'last_modified' => $obj['last_modified'],
            'bucket' => $bucket,
            'text' => $text,
            '_src_connection' => $this->connectionId,
            '_src_key' => self::objectKey($key),
            '_src_account' => $bucket,
        ];
    }

    public static function objectKey(string $key): string
    {
        return strlen($key) <= 180 ? 'obj:'.$key : 'obj:h:'.sha1($key);
    }

    public static function datasetName(string $connectionId): string
    {
        return 's3_'.substr(str_replace('-', '', $connectionId), 0, 8).'_files';
    }

    public static function sourceKey(string $connectionId): string
    {
        return substr('s3:'.$connectionId, 0, 190);
    }
}
