<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Microsoft\MicrosoftException;
use App\Domain\Microsoft\MicrosoftGraphClient;
use App\Domain\Microsoft\TextExcerpt;

/**
 * Outlook's adapter on the existing ingestion seam: the chosen mail folders (and
 * optionally the calendar) become one row per MESSAGE or EVENT.
 *
 * PRIVACY BY DEFAULT. Messages marked private or confidential, and drafts, are
 * skipped and only COUNTED; private events likewise; cancelled events are
 * skipped and counted. No attachments and no recipient lists are read or stored:
 * only the sender (name and address), subject, time, folder, link and a bounded
 * plain-text excerpt. Skipped items that were imported earlier stay in the Brain.
 *
 * DELTA. Each folder has its own delta link; the calendar has one more. The
 * checkpoint is JSON {v, days_back, include_calendar, folder_ids, links, calendar}.
 * If days_back or the folder set differs from the saved state, the WHOLE state is
 * discarded (full resync). A folder whose read was cut short has no link, so it is
 * read in full next time. The calendar window is fixed inside its delta link, so
 * the calendar is re-read in full once that window ends within 7 days.
 *
 * REMOVALS ARE NOT PROPAGATED: counted only (removedKeys()).
 *
 * Provenance: `_src_connection`, `_src_key` ('msg:<id>' / 'evt:<id>'), `_src_account`.
 */
final class OutlookSource implements DataSource
{
    public const HEADERS = ['item_id', 'kind', 'subject', 'sender', 'occurred_at', 'folder', 'web_link', 'text', '_src_connection', '_src_key', '_src_account'];
    private const MAIL_SELECT = 'id,subject,from,receivedDateTime,webLink,bodyPreview,body,sensitivity,isDraft,parentFolderId';
    private const EVENT_SELECT = 'subject,start,end,organizer,location,bodyPreview,webLink,sensitivity,isCancelled';
    private const FUTURE_DAYS = 30;

    private ?string $checkpoint = null;
    private bool $stateReset = false;

    /** @var array<int, string> */
    private array $removed = [];

    /** @var array<int, string> */
    private array $notes = [];

    private int $sensitive = 0;
    private int $drafts = 0;
    private int $cancelled = 0;
    private int $privateEvents = 0;
    private int $missingFolders = 0;
    public bool $truncated = false;

    /** @param array<string, mixed> $scope {folder_ids, folder_names?, include_calendar, days_back} */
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
        $rows = $this->collect($sinceCheckpoint);

        return new IngestionBatch(
            tenantId: $this->tenantId,
            sourceKey: self::sourceKey($this->connectionId),
            sourceType: 'outlook',
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 'outlook:'.$this->connectionId,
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
        return $this->removed;
    }

    /** @return array<int, string> */
    public function notes(): array
    {
        $parts = $this->notes;
        $skipped = array_filter([
            $this->sensitive > 0 ? $this->sensitive.' private/confidential message'.($this->sensitive === 1 ? '' : 's') : null,
            $this->drafts > 0 ? $this->drafts.' draft'.($this->drafts === 1 ? '' : 's') : null,
            $this->privateEvents > 0 ? $this->privateEvents.' private event'.($this->privateEvents === 1 ? '' : 's') : null,
            $this->cancelled > 0 ? $this->cancelled.' cancelled event'.($this->cancelled === 1 ? '' : 's') : null,
        ]);

        if ($skipped !== []) {
            $parts[] = 'Skipped: '.implode(', ', $skipped).'.';
        }

        if ($this->missingFolders > 0) {
            $parts[] = $this->missingFolders.' selected folder'.($this->missingFolders === 1 ? ' no longer exists' : 's no longer exist').'.';
        }

        return $parts;
    }

    /** @return array<int, array<string, string>> */
    private function collect(?string $since): array
    {
        $folderIds = array_values(array_unique(array_map('strval', (array) ($this->scope['folder_ids'] ?? []))));
        sort($folderIds);
        $days = (int) ($this->scope['days_back'] ?? 90);
        $calendar = (bool) ($this->scope['include_calendar'] ?? false);
        $state = $this->readState($since, $folderIds, $days);

        if ($since !== null && $state === []) {
            $this->stateReset = true;   // days_back or the folder set changed (or the state is unreadable): start over
        }

        $links = $state['links'] ?? [];
        $maxMail = (int) config('brain.microsoft.max_messages', 2000);
        $rows = [];
        $newLinks = [];
        $mailCount = 0;

        foreach ($folderIds as $fid) {
            $left = $maxMail - $mailCount;

            if ($left <= 0) {
                $this->truncated = true;
                break;
            }

            try {
                $res = $this->readFolder($fid, $links[$fid] ?? null, $days, $left);
            } catch (MicrosoftException $e) {
                if ($e->errorCode === 'not_found') {
                    $this->missingFolders++;
                    continue;
                }

                throw $e;
            }

            foreach ($res['rows'] as $key => $row) {
                $rows[$key] = $row;
            }

            $mailCount += count($res['rows']);

            if ($res['delta'] !== null) {
                $newLinks[$fid] = $res['delta'];
            } else {
                $this->truncated = true;
            }
        }

        $calendarState = null;

        if ($calendar) {
            $res = $this->readCalendar($state['calendar'] ?? null, $days);

            foreach ($res['rows'] as $key => $row) {
                $rows[$key] = $row;
            }

            $calendarState = $res['state'];

            if ($calendarState === null) {
                $this->truncated = true;
            }
        }

        if ($this->truncated) {
            $this->notes[] = 'The item limit was reached; the rest is not imported.';
        } else {
            $this->checkpoint = json_encode([
                'v' => 1, 'days_back' => $days, 'include_calendar' => $calendar, 'folder_ids' => $folderIds,
                'links' => $newLinks, 'calendar' => $calendarState,
            ], JSON_UNESCAPED_SLASHES) ?: null;
        }

        return array_values($rows);
    }

    /**
     * @param  array<int, string>  $folderIds sorted
     * @return array<string, mixed>
     */
    private function readState(?string $since, array $folderIds, int $days): array
    {
        if ($since === null) {
            return [];
        }

        $s = json_decode($since, true);

        if (! is_array($s) || ($s['v'] ?? null) !== 1 || ($s['days_back'] ?? null) !== $days || ($s['folder_ids'] ?? null) !== $folderIds) {
            return [];
        }

        $links = array_filter((array) ($s['links'] ?? []), 'is_string');
        $calendar = is_array($s['calendar'] ?? null) ? $s['calendar'] : null;

        return ['links' => $links, 'calendar' => ($this->scope['include_calendar'] ?? false) ? $calendar : null];
    }

    /**
     * @return array{rows: array<string, array<string, string>>, delta: ?string}
     */
    private function readFolder(string $folderId, ?string $link, int $days, int $limit): array
    {
        $safe = MicrosoftGraphClient::safeId($folderId, 'folder id');
        $name = (string) (($this->scope['folder_names'][$folderId] ?? null) ?: $folderId);

        try {
            return $this->pageMail($safe, $link, $days, $limit, $name);
        } catch (MicrosoftException $e) {
            if ($e->errorCode !== 'delta_expired' || $link === null) {
                throw $e;
            }

            $this->stateReset = true;
            $this->notes[] = 'The saved change token expired; a full resync was done.';

            return $this->pageMail($safe, null, $days, $limit, $name);
        }
    }

    /** @return array{rows: array<string, array<string, string>>, delta: ?string} */
    private function pageMail(string $folderId, ?string $link, int $days, int $limit, string $folderName): array
    {
        $url = $link ?? '/me/mailFolders/'.$folderId.'/messages/delta';
        $query = $link === null ? [
            '$select' => self::MAIL_SELECT,
            '$filter' => 'receivedDateTime ge '.gmdate('Y-m-d\TH:i:s\Z', time() - $days * 86400),
        ] : [];
        $headers = ['Prefer' => 'outlook.body-content-type="text", odata.maxpagesize=50'];
        $excerpt = (int) config('brain.microsoft.text_excerpt_chars', 4000);
        $rows = [];
        $delta = null;

        do {
            $page = $this->graph->deltaPage($url, $query, $headers);
            $query = [];

            foreach ($page['items'] as $m) {
                $id = (string) ($m['id'] ?? '');

                if ($id === '') {
                    continue;
                }

                $key = self::key('msg', $id);

                if (array_key_exists('@removed', $m)) {
                    $this->removed[] = $key;
                    unset($rows[$key]);
                } elseif (($m['isDraft'] ?? false) === true) {
                    $this->drafts++;
                } elseif (in_array(strtolower((string) ($m['sensitivity'] ?? 'normal')), ['private', 'confidential'], true)) {
                    $this->sensitive++;
                } else {
                    $rows[$key] = $this->mailRow($m, $key, $folderName, $excerpt);
                }
            }

            $url = $page['next'];
            $delta = $page['delta'];

            if ($url !== null && count($rows) >= $limit) {
                return ['rows' => array_slice($rows, 0, $limit, true), 'delta' => null];   // cut short: no link, so next time reads it in full
            }
        } while ($url !== null);

        return ['rows' => array_slice($rows, 0, $limit, true), 'delta' => count($rows) > $limit ? null : $delta];
    }

    /**
     * @param  array<string, mixed>|null  $state {link, window_end}
     * @return array{rows: array<string, array<string, string>>, state: ?array<string, string>}
     */
    private function readCalendar(?array $state, int $days): array
    {
        $now = time();
        $reuse = is_array($state) && is_string($state['link'] ?? null) && (int) ($state['window_end'] ?? 0) > $now + 7 * 86400;
        $windowEnd = $reuse ? (int) $state['window_end'] : $now + self::FUTURE_DAYS * 86400;

        try {
            return $this->pageCalendar($reuse ? (string) $state['link'] : null, $now - $days * 86400, $windowEnd);
        } catch (MicrosoftException $e) {
            if ($e->errorCode !== 'delta_expired' || ! $reuse) {
                throw $e;
            }

            $this->stateReset = true;
            $this->notes[] = 'The saved change token expired; a full resync was done.';

            return $this->pageCalendar(null, $now - $days * 86400, $now + self::FUTURE_DAYS * 86400);
        }
    }

    /** @return array{rows: array<string, array<string, string>>, state: ?array<string, mixed>} */
    private function pageCalendar(?string $link, int $start, int $end): array
    {
        $url = $link ?? '/me/calendarView/delta';
        $query = $link === null ? [
            'startDateTime' => gmdate('Y-m-d\TH:i:s\Z', $start), 'endDateTime' => gmdate('Y-m-d\TH:i:s\Z', $end),
            '$select' => self::EVENT_SELECT,
        ] : [];
        $headers = ['Prefer' => 'outlook.body-content-type="text", outlook.timezone="UTC", odata.maxpagesize=50'];
        $max = (int) config('brain.microsoft.max_events', 1000);
        $excerpt = (int) config('brain.microsoft.text_excerpt_chars', 4000);
        $rows = [];
        $delta = null;

        do {
            $page = $this->graph->deltaPage($url, $query, $headers);
            $query = [];

            foreach ($page['items'] as $e) {
                $id = (string) ($e['id'] ?? '');

                if ($id === '') {
                    continue;
                }

                $key = self::key('evt', $id);

                if (array_key_exists('@removed', $e)) {
                    $this->removed[] = $key;
                    unset($rows[$key]);
                } elseif (($e['isCancelled'] ?? false) === true) {
                    $this->cancelled++;
                } elseif (strtolower((string) ($e['sensitivity'] ?? 'normal')) === 'private') {
                    $this->privateEvents++;
                } else {
                    $rows[$key] = $this->eventRow($e, $key, $excerpt);
                }
            }

            $url = $page['next'];
            $delta = $page['delta'];

            if ($url !== null && count($rows) >= $max) {
                return ['rows' => array_slice($rows, 0, $max, true), 'state' => null];
            }
        } while ($url !== null);

        $truncated = count($rows) > $max;

        return [
            'rows' => array_slice($rows, 0, $max, true),
            'state' => ($truncated || $delta === null) ? null : ['link' => $delta, 'window_end' => $end],
        ];
    }

    /** @param array<string, mixed> $m @return array<string, string> */
    private function mailRow(array $m, string $key, string $folder, int $excerpt): array
    {
        $body = (string) ($m['body']['content'] ?? '');
        $text = TextExcerpt::clip($body !== '' ? $body : (string) ($m['bodyPreview'] ?? ''), $excerpt);

        return [
            'item_id' => (string) $m['id'],
            'kind' => 'email',
            'subject' => trim((string) ($m['subject'] ?? '')) !== '' ? (string) $m['subject'] : '(no subject)',
            'sender' => self::person($m['from']['emailAddress'] ?? null),
            'occurred_at' => (string) ($m['receivedDateTime'] ?? ''),
            'folder' => $folder,
            'web_link' => (string) ($m['webLink'] ?? ''),
            'text' => $text,
            '_src_connection' => $this->connectionId,
            '_src_key' => $key,
            '_src_account' => $this->account,
        ];
    }

    /** @param array<string, mixed> $e @return array<string, string> */
    private function eventRow(array $e, string $key, int $excerpt): array
    {
        $location = trim((string) ($e['location']['displayName'] ?? ''));
        $end = self::utc($e['end']['dateTime'] ?? null);
        $lines = array_filter([
            $location !== '' ? 'Location: '.$location : null,
            $end !== '' ? 'Ends: '.$end : null,
            trim((string) ($e['bodyPreview'] ?? '')),
        ]);

        return [
            'item_id' => (string) $e['id'],
            'kind' => 'event',
            'subject' => trim((string) ($e['subject'] ?? '')) !== '' ? (string) $e['subject'] : '(no subject)',
            'sender' => self::person($e['organizer']['emailAddress'] ?? null),
            'occurred_at' => self::utc($e['start']['dateTime'] ?? null),
            'folder' => 'Calendar',
            'web_link' => (string) ($e['webLink'] ?? ''),
            'text' => TextExcerpt::clip(implode("\n", $lines), $excerpt),
            '_src_connection' => $this->connectionId,
            '_src_key' => $key,
            '_src_account' => $this->account,
        ];
    }

    /** "Name <address>", or whichever half exists. Nothing else about a person is kept. */
    private static function person(mixed $emailAddress): string
    {
        if (! is_array($emailAddress)) {
            return '';
        }

        $name = trim((string) ($emailAddress['name'] ?? ''));
        $addr = trim((string) ($emailAddress['address'] ?? ''));

        return $name !== '' && $addr !== '' && $name !== $addr ? $name.' <'.$addr.'>' : ($addr !== '' ? $addr : $name);
    }

    /** Graph returns event times in the requested zone (UTC) without an offset: make it an explicit UTC ISO string. */
    private static function utc(mixed $dateTime): string
    {
        if (! is_string($dateTime) || trim($dateTime) === '') {
            return '';
        }

        try {
            return (new \DateTimeImmutable($dateTime, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return '';
        }
    }

    /** Natural keys are VARCHAR(191): an unusually long id is hashed rather than rejected. */
    private static function key(string $prefix, string $id): string
    {
        return strlen($id) <= 180 ? $prefix.':'.$id : $prefix.':h:'.sha1($id);
    }

    public static function datasetName(string $connectionId): string
    {
        return 'outlook_'.substr(str_replace('-', '', $connectionId), 0, 8).'_items';
    }

    public static function sourceKey(string $connectionId): string
    {
        return substr('outlook:'.$connectionId, 0, 190);
    }
}
