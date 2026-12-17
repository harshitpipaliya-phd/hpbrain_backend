<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\GoogleWorkspace\GoogleWorkspaceClient;
use App\Domain\GoogleWorkspace\GoogleWorkspaceException;
use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Microsoft\TextExcerpt;

/**
 * Gmail's adapter on the existing ingestion seam: the chosen labels become one row per MESSAGE.
 *
 * PRIVACY BY DEFAULT. Drafts, spam and trash are skipped (counted). No attachments and no
 * recipient lists are read or stored: only sender (name and address), subject, time, labels,
 * link and a bounded plain-text excerpt (text/plain parts; HTML only if there is nothing else).
 *
 * INCREMENTAL. The checkpoint is JSON {v, days_back, label_ids, history_id}. A different
 * days_back or label set discards it (full resync). history.list from that id adds/updates
 * messages; a 404 (expired history) restarts in full and says so. A run cut short by the
 * message limit saves no checkpoint. REMOVALS ARE NOT PROPAGATED: counted only (removedKeys()).
 *
 * Provenance: `_src_connection`, `_src_key` ('msg:<id>'), `_src_account`.
 */
final class GmailSource implements DataSource
{
    public const HEADERS = ['item_id', 'kind', 'subject', 'sender', 'occurred_at', 'labels', 'web_link', 'text', '_src_connection', '_src_key', '_src_account'];

    private ?string $checkpoint = null;
    private bool $stateReset = false;
    /** @var array<int, string> */
    private array $removed = [];
    /** @var array<int, string> */
    private array $notes = [];
    private int $drafts = 0;
    private int $spamTrash = 0;
    public bool $truncated = false;

    /** @param array<string, mixed> $scope {label_ids, label_names?, days_back} */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $connectionId,
        private readonly GoogleWorkspaceClient $google,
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
            sourceType: 'gmail',
            syncType: $sinceCheckpoint === null || $this->stateReset ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 'gmail:'.$this->connectionId,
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
    public function removedKeys(): array
    {
        return array_values(array_unique($this->removed));
    }

    /** @return array<int, string> */
    public function notes(): array
    {
        $parts = $this->notes;
        $skipped = array_filter([
            $this->drafts > 0 ? $this->drafts.' draft'.($this->drafts === 1 ? '' : 's') : null,
            $this->spamTrash > 0 ? $this->spamTrash.' spam/trash message'.($this->spamTrash === 1 ? '' : 's') : null,
        ]);

        if ($skipped !== []) {
            $parts[] = 'Skipped: '.implode(', ', $skipped).'.';
        }

        return $parts;
    }

    /** @return array<int, array<string, string>> */
    private function collect(?string $since): array
    {
        $labelIds = array_values(array_unique(array_map('strval', (array) ($this->scope['label_ids'] ?? []))));
        sort($labelIds);
        $days = (int) ($this->scope['days_back'] ?? 90);
        $max = (int) config('brain.google_workspace.max_messages', 2000);
        $historyId = $this->readState($since, $labelIds, $days);

        if ($since !== null && $historyId === null) {
            $this->stateReset = true;
        }

        $rows = [];
        $newHistory = null;

        if ($historyId !== null) {
            try {
                [$rows, $newHistory] = $this->incremental($historyId, $labelIds, $days, $max);
            } catch (GoogleWorkspaceException $e) {
                if ($e->errorCode !== 'history_expired') {
                    throw $e;
                }

                $this->stateReset = true;
                $this->notes[] = 'The saved change marker expired; a full resync was done.';
                $this->removed = [];
                $rows = [];
                $this->drafts = $this->spamTrash = 0;
                $this->truncated = false;
            }
        }

        if ($historyId === null || $this->stateReset) {
            [$rows, $newHistory] = $this->full($labelIds, $days, $max);
        }

        if ($this->truncated) {
            $this->notes[] = 'The message limit was reached; the rest is not imported.';
        } elseif ($newHistory !== null) {
            $this->checkpoint = json_encode(['v' => 1, 'days_back' => $days, 'label_ids' => $labelIds, 'history_id' => $newHistory], JSON_UNESCAPED_SLASHES) ?: null;
        }

        return array_values($rows);
    }

    /** @param array<int, string> $labelIds sorted */
    private function readState(?string $since, array $labelIds, int $days): ?string
    {
        if ($since === null) {
            return null;
        }

        $s = json_decode($since, true);

        if (! is_array($s) || ($s['v'] ?? null) !== 1 || ($s['days_back'] ?? null) !== $days || ($s['label_ids'] ?? null) !== $labelIds
            || ! is_string($s['history_id'] ?? null) || $s['history_id'] === '') {
            return null;
        }

        return $s['history_id'];
    }

    /**
     * @param  array<int, string>  $labelIds
     * @return array{0: array<string, array<string, string>>, 1: ?string}
     */
    private function full(array $labelIds, int $days, int $max): array
    {
        $history = $this->google->historyId();   // BEFORE listing: anything that changes meanwhile is picked up by the next incremental sync
        $ids = [];

        foreach ($labelIds as $label) {
            $page = null;

            do {
                $r = $this->google->listMessages($label, $days, $page);

                foreach ($r['ids'] as $id) {
                    $ids[$id] = true;
                }

                $page = $r['next'];

                if (count($ids) > $max) {
                    $this->truncated = true;
                    $page = null;
                }
            } while ($page !== null);
        }

        $rows = [];

        foreach (array_slice(array_keys($ids), 0, $max) as $id) {
            $m = $this->google->message((string) $id);

            if ($m !== null) {
                $this->classify($m, $labelIds, $days, false, $rows);
            }
        }

        return [$rows, $history];
    }

    /**
     * @param  array<int, string>  $labelIds
     * @return array{0: array<string, array<string, string>>, 1: ?string}
     */
    private function incremental(string $historyId, array $labelIds, int $days, int $max): array
    {
        $touched = [];
        $latest = $historyId;
        $page = null;

        do {
            $r = $this->google->history($historyId, $page);

            foreach ($r['added'] as $id) {
                $touched[$id] = true;
            }

            foreach ($r['deleted'] as $id) {
                $this->removed[] = self::key($id);
                unset($touched[$id]);
            }

            $latest = $r['history_id'] ?? $latest;
            $page = $r['next'];

            if (count($touched) > $max) {
                $this->truncated = true;
                break;
            }
        } while ($page !== null);

        $rows = [];

        foreach (array_keys($touched) as $id) {
            $id = (string) $id;
            $m = $this->google->message($id);

            if ($m === null) {
                $this->removed[] = self::key($id);
            } else {
                $this->classify($m, $labelIds, $days, true, $rows);
            }
        }

        return [$rows, $latest];
    }

    /**
     * @param  array<string, mixed>  $m
     * @param  array<int, string>  $labelIds
     * @param  array<string, array<string, string>>  $rows
     */
    private function classify(array $m, array $labelIds, int $days, bool $incremental, array &$rows): void
    {
        $id = (string) ($m['id'] ?? '');

        if ($id === '') {
            return;
        }

        $key = self::key($id);
        $labels = array_values(array_filter((array) ($m['labelIds'] ?? []), 'is_string'));

        if (in_array('DRAFT', $labels, true)) {
            $this->drafts++;
        } elseif (array_intersect(['SPAM', 'TRASH'], $labels) !== []) {
            $this->spamTrash++;
            $this->removed[] = $key;   // was it imported earlier? it stays, and the removal is reported
        } elseif ($incremental && array_intersect($labelIds, $labels) === []) {
            $this->removed[] = $key;   // no longer carries a chosen label
        } elseif ($incremental && (int) ($m['internalDate'] ?? 0) / 1000 < time() - $days * 86400) {
            return;                    // outside the chosen window
        } else {
            $rows[$key] = $this->row($m, $key, $labels);
        }
    }

    /** @param array<string, mixed> $m @param array<int, string> $labels @return array<string, string> */
    private function row(array $m, string $key, array $labels): array
    {
        $headers = [];

        foreach ((array) ($m['payload']['headers'] ?? []) as $h) {
            if (is_array($h) && isset($h['name'])) {
                $headers[strtolower((string) $h['name'])] = (string) ($h['value'] ?? '');
            }
        }

        $excerpt = (int) config('brain.google_workspace.text_excerpt_chars', 4000);
        $body = self::bodyText((array) ($m['payload'] ?? []));
        $text = TextExcerpt::clip($body !== '' ? $body : html_entity_decode((string) ($m['snippet'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $excerpt);
        $ms = (int) ($m['internalDate'] ?? 0);
        $subject = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $headers['subject'] ?? '') ?? '');

        return [
            'item_id' => (string) $m['id'],
            'kind' => 'email',
            'subject' => $subject !== '' ? mb_substr($subject, 0, 500) : '(no subject)',
            'sender' => self::person($headers['from'] ?? ''),
            'occurred_at' => $ms > 0 ? gmdate('Y-m-d\TH:i:s\Z', intdiv($ms, 1000)) : '',
            'labels' => implode(', ', array_map(fn (string $l) => (string) (($this->scope['label_names'][$l] ?? null) ?: $l), array_values(array_intersect($labels, (array) ($this->scope['label_ids'] ?? []))))),
            'web_link' => 'https://mail.google.com/mail/u/0/#all/'.rawurlencode((string) $m['id']),
            'text' => $text,
            '_src_connection' => $this->connectionId,
            '_src_key' => $key,
            '_src_account' => $this->account,
        ];
    }

    /** Plain text of the message: text/plain parts (never attachments); HTML (stripped) only when no plain text exists. @param array<string, mixed> $payload */
    private static function bodyText(array $payload): string
    {
        $plain = [];
        $html = [];
        self::walk($payload, $plain, $html, 0);

        return trim($plain !== [] ? implode("\n", $plain) : TextExcerpt::fromHtml(implode("\n", $html)));
    }

    /** @param array<string, mixed> $part @param array<int, string> $plain @param array<int, string> $html */
    private static function walk(array $part, array &$plain, array &$html, int $depth): void
    {
        if ($depth > 8) {
            return;
        }

        $mime = strtolower((string) ($part['mimeType'] ?? ''));
        $data = $part['body']['data'] ?? null;

        if (($part['filename'] ?? '') === '' && is_string($data) && $data !== '') {
            $raw = base64_decode(strtr($data, '-_', '+/'), false);

            if ($raw !== false) {
                if ($mime === 'text/plain') {
                    $plain[] = $raw;
                } elseif ($mime === 'text/html') {
                    $html[] = $raw;
                }
            }
        }

        foreach ((array) ($part['parts'] ?? []) as $child) {
            if (is_array($child)) {
                self::walk($child, $plain, $html, $depth + 1);
            }
        }
    }

    /** "Name <address>", or whichever half exists. */
    private static function person(string $from): string
    {
        $from = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $from) ?? '');

        if (preg_match('/^(.*?)<([^<>]+)>\s*$/', $from, $m) === 1) {
            $name = trim($m[1], " \t\"'");
            $addr = trim($m[2]);

            return $name !== '' && $name !== $addr ? $name.' <'.$addr.'>' : $addr;
        }

        return mb_substr($from, 0, 320);
    }

    public static function key(string $id): string
    {
        return strlen($id) <= 180 ? 'msg:'.$id : 'msg:h:'.sha1($id);
    }

    public static function datasetName(string $connectionId): string
    {
        return 'gmail_'.substr(str_replace('-', '', $connectionId), 0, 8).'_items';
    }

    public static function sourceKey(string $connectionId): string
    {
        return substr('gmail:'.$connectionId, 0, 190);
    }
}
