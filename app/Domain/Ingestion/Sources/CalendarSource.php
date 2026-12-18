<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\GoogleWorkspace\GoogleWorkspaceClient;
use App\Domain\GoogleWorkspace\GoogleWorkspaceException;
use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Microsoft\TextExcerpt;

/**
 * Google Calendar's adapter on the existing ingestion seam: the chosen calendars become one row per EVENT.
 *
 * PRIVACY BY DEFAULT. Private and confidential events are skipped and only COUNTED; cancelled
 * events are skipped and counted. No attendee lists, conference links or attachments are read
 * or stored: summary, start, end, organizer address, location, a bounded description excerpt, link.
 *
 * INCREMENTAL. Per calendar, a syncToken. Checkpoint JSON {v, days_back, calendar_ids, calendars:{id:{token,window_end}}}.
 * Google fixes the time window inside the first sync, so a calendar is read in full again once its
 * window ends within 7 days. A 410 restarts that calendar in full and says so. A cut-short
 * calendar has no token. REMOVALS ARE NOT PROPAGATED: counted only (removedKeys()).
 */
final class CalendarSource implements DataSource
{
    public const HEADERS = ['item_id', 'kind', 'subject', 'sender', 'occurred_at', 'ends_at', 'folder', 'location', 'web_link', 'text', '_src_connection', '_src_key', '_src_account'];
    private const FUTURE_DAYS = 30;

    private ?string $checkpoint = null;
    private bool $stateReset = false;
    /** @var array<int, string> */
    private array $removed = [];
    /** @var array<int, string> */
    private array $notes = [];
    private int $cancelled = 0;
    private int $privateEvents = 0;
    private int $missing = 0;
    public bool $truncated = false;

    /** @param array<string, mixed> $scope {calendar_ids, calendar_names?, days_back} */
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
            sourceType: 'google_calendar',
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 'google_calendar:'.$this->connectionId,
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
            $this->privateEvents > 0 ? $this->privateEvents.' private event'.($this->privateEvents === 1 ? '' : 's') : null,
            $this->cancelled > 0 ? $this->cancelled.' cancelled event'.($this->cancelled === 1 ? '' : 's') : null,
        ]);

        if ($skipped !== []) {
            $parts[] = 'Skipped: '.implode(', ', $skipped).'.';
        }

        if ($this->missing > 0) {
            $parts[] = $this->missing.' selected calendar'.($this->missing === 1 ? ' no longer exists' : 's no longer exist').'.';
        }

        return $parts;
    }

    /** @return array<int, array<string, string>> */
    private function collect(?string $since): array
    {
        $ids = array_values(array_unique(array_map('strval', (array) ($this->scope['calendar_ids'] ?? []))));
        sort($ids);
        $days = (int) ($this->scope['days_back'] ?? 90);
        $state = $this->readState($since, $ids, $days);

        if ($since !== null && $state === null) {
            $this->stateReset = true;
        }

        $max = (int) config('brain.google_workspace.max_events', 1000);
        $rows = [];
        $newState = [];
        $count = 0;

        foreach ($ids as $cid) {
            $left = $max - $count;

            if ($left <= 0) {
                $this->truncated = true;
                break;
            }

            try {
                $res = $this->readCalendar($cid, $state[$cid] ?? null, $days, $left);
            } catch (GoogleWorkspaceException $e) {
                if ($e->errorCode === 'not_found') {
                    $this->missing++;

                    continue;
                }

                throw $e;
            }

            foreach ($res['rows'] as $k => $row) {
                $rows[$k] = $row;
            }

            $count += count($res['rows']);

            if ($res['state'] !== null) {
                $newState[$cid] = $res['state'];
            } else {
                $this->truncated = true;
            }
        }

        if ($this->truncated) {
            $this->notes[] = 'The event limit was reached; the rest is not imported.';
        } else {
            $this->checkpoint = json_encode(['v' => 1, 'days_back' => $days, 'calendar_ids' => $ids, 'calendars' => $newState], JSON_UNESCAPED_SLASHES) ?: null;
        }

        return array_values($rows);
    }

    /**
     * @param  array<int, string>  $ids sorted
     * @return array<string, array{token: string, window_end: int}>|null null = no usable state
     */
    private function readState(?string $since, array $ids, int $days): ?array
    {
        if ($since === null) {
            return null;
        }

        $s = json_decode($since, true);

        if (! is_array($s) || ($s['v'] ?? null) !== 1 || ($s['days_back'] ?? null) !== $days || ($s['calendar_ids'] ?? null) !== $ids || ! is_array($s['calendars'] ?? null)) {
            return null;
        }

        $out = [];

        foreach ($s['calendars'] as $cid => $c) {
            if (is_array($c) && is_string($c['token'] ?? null) && is_int($c['window_end'] ?? null)) {
                $out[(string) $cid] = ['token' => $c['token'], 'window_end' => $c['window_end']];
            }
        }

        return $out;
    }

    /**
     * @param  array{token: string, window_end: int}|null  $state
     * @return array{rows: array<string, array<string, string>>, state: ?array{token: string, window_end: int}}
     */
    private function readCalendar(string $cid, ?array $state, int $days, int $limit): array
    {
        $now = time();
        $reuse = $state !== null && $state['window_end'] > $now + 7 * 86400;

        try {
            return $this->page($cid, $reuse ? $state['token'] : null, $now - $days * 86400, $reuse ? $state['window_end'] : $now + self::FUTURE_DAYS * 86400, $limit);
        } catch (GoogleWorkspaceException $e) {
            if ($e->errorCode !== 'sync_expired' || ! $reuse) {
                throw $e;
            }

            $this->stateReset = true;
            $this->notes[] = 'The saved change token expired; a full resync was done.';

            return $this->page($cid, null, $now - $days * 86400, $now + self::FUTURE_DAYS * 86400, $limit);
        }
    }

    /** @return array{rows: array<string, array<string, string>>, state: ?array{token: string, window_end: int}} */
    private function page(string $cid, ?string $token, int $start, int $end, int $limit): array
    {
        $excerpt = (int) config('brain.google_workspace.text_excerpt_chars', 4000);
        $name = (string) (($this->scope['calendar_names'][$cid] ?? null) ?: $cid);
        $rows = [];
        $page = null;
        $sync = null;

        do {
            $r = $this->google->events($cid, $token, $start, $end, $page);

            foreach ($r['items'] as $e) {
                $id = (string) ($e['id'] ?? '');

                if ($id === '') {
                    continue;
                }

                $key = self::key($cid, $id);

                if (($e['status'] ?? '') === 'cancelled') {
                    $this->cancelled++;
                    $this->removed[] = $key;
                    unset($rows[$key]);
                } elseif (in_array(strtolower((string) ($e['visibility'] ?? 'default')), ['private', 'confidential'], true)) {
                    $this->privateEvents++;
                    unset($rows[$key]);
                } else {
                    $rows[$key] = $this->row($e, $key, $name, $excerpt);
                }
            }

            $page = $r['next'];
            $sync = $r['sync'];

            if ($page !== null && count($rows) >= $limit) {
                return ['rows' => array_slice($rows, 0, $limit, true), 'state' => null];
            }
        } while ($page !== null);

        $over = count($rows) > $limit;

        return ['rows' => array_slice($rows, 0, $limit, true), 'state' => ($over || $sync === null) ? null : ['token' => $sync, 'window_end' => $end]];
    }

    /** @param array<string, mixed> $e @return array<string, string> */
    private function row(array $e, string $key, string $calendar, int $excerpt): array
    {
        $summary = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($e['summary'] ?? '')));
        $location = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($e['location'] ?? '')));
        $end = self::time($e['end'] ?? null);
        $lines = array_filter([
            $location !== '' ? 'Location: '.$location : null,
            $end !== '' ? 'Ends: '.$end : null,
            trim(TextExcerpt::fromHtml((string) ($e['description'] ?? ''))),
        ]);

        return [
            'item_id' => (string) $e['id'],
            'kind' => 'event',
            'subject' => $summary !== '' ? mb_substr($summary, 0, 500) : '(no title)',
            'sender' => mb_substr(trim((string) ($e['organizer']['email'] ?? '')), 0, 320),
            'occurred_at' => self::time($e['start'] ?? null),
            'ends_at' => $end,
            'folder' => $calendar,
            'location' => mb_substr($location, 0, 500),
            'web_link' => (string) ($e['htmlLink'] ?? ''),
            'text' => TextExcerpt::clip(implode("\n", $lines), $excerpt),
            '_src_connection' => $this->connectionId,
            '_src_key' => $key,
            '_src_account' => $this->account,
        ];
    }

    /** {dateTime} with offset, or an all-day {date}: an explicit UTC ISO string. */
    private static function time(mixed $t): string
    {
        if (! is_array($t)) {
            return '';
        }

        $v = (string) ($t['dateTime'] ?? ($t['date'] ?? ''));

        if (trim($v) === '') {
            return '';
        }

        try {
            return (new \DateTimeImmutable($v, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return '';
        }
    }

    /** Natural keys are VARCHAR(191): the pair is hashed when long. */
    public static function key(string $calendarId, string $eventId): string
    {
        $k = $calendarId.'|'.$eventId;

        return strlen($k) <= 180 ? 'evt:'.$k : 'evt:h:'.sha1($k);
    }

    public static function datasetName(string $connectionId): string
    {
        return 'gcal_'.substr(str_replace('-', '', $connectionId), 0, 8).'_items';
    }

    public static function sourceKey(string $connectionId): string
    {
        return substr('google_calendar:'.$connectionId, 0, 190);
    }
}
