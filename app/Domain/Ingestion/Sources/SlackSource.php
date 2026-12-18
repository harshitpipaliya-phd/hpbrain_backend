<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Microsoft\TextExcerpt;
use App\Domain\Slack\SlackClient;
use App\Domain\Slack\SlackException;
use App\Domain\Slack\SlackText;

/**
 * Slack's adapter on the existing ingestion seam: the chosen PUBLIC channels become one row per MESSAGE
 * (thread replies included).
 *
 * PRIVACY BY DEFAULT. Only public channels the admin ticked, only message text (Slack markup turned into
 * plain text, bounded), the author's id and name, the time and a link. Files, attachments, DMs and private
 * channels are never read. Join/leave/system messages, bot messages, deleted messages and empty messages are
 * skipped and only COUNTED.
 *
 * INCREMENTAL. State is JSON {v, days_back, channel_ids, latest:{channel: ts}}. A channel is re-read from
 * (its latest ts minus the edit window) so recent edits are re-upserted by natural key (channel + ts) instead
 * of duplicated. Edits older than that window, and deletions at any age, are NOT observable incrementally.
 * If days_back or the channel set differs from the saved state, the whole state is discarded (full resync).
 * A cut-short run (message limit) saves no state, so the next run reads the same window again.
 *
 * Provenance: `_src_connection`, `_src_key` ('msg:<channel>:<ts>'), `_src_account` (workspace name).
 */
final class SlackSource implements DataSource
{
    public const HEADERS = ['message_id', 'channel_id', 'channel_name', 'user_id', 'user_name', 'thread_ts', 'kind', 'occurred_at', 'permalink', 'text', '_src_connection', '_src_key', '_src_account'];
    /** System messages Slack posts into a channel: counted, never imported. */
    private const NOISE = ['channel_join', 'channel_leave', 'channel_topic', 'channel_purpose', 'channel_name', 'channel_archive', 'channel_unarchive', 'pinned_item', 'unpinned_item', 'group_join', 'group_leave', 'bot_add', 'bot_remove', 'reminder_add', 'sh_room_created', 'sh_room_shared'];
    private const DELETED = ['tombstone', 'message_deleted', 'channel_deleted'];

    private ?string $checkpoint = null;
    private bool $stateReset = false;

    /** @var array<int, string> */
    private array $notes = [];

    private int $system = 0;
    private int $bots = 0;
    private int $deleted = 0;
    private int $empty = 0;
    private int $inaccessible = 0;
    public bool $truncated = false;

    /** @var array<string, string> */
    private array $names = [];
    private int $lookups = 0;
    private bool $namesOff = false;
    private int $threads = 0;
    private bool $threadsCapped = false;

    /** @param array<string, mixed> $scope {channel_ids, channel_names?, days_back} */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $connectionId,
        private readonly SlackClient $slack,
        private readonly array $scope,
        private readonly string $account,
        private readonly string $teamId = '',
    ) {
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        $rows = $this->collect($sinceCheckpoint);

        return new IngestionBatch(
            tenantId: $this->tenantId,
            sourceKey: self::sourceKey($this->connectionId),
            sourceType: 'slack',
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 'slack:'.$this->connectionId,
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
        $skipped = array_filter([
            $this->system > 0 ? $this->system.' join/leave/system message'.($this->system === 1 ? '' : 's') : null,
            $this->bots > 0 ? $this->bots.' bot message'.($this->bots === 1 ? '' : 's') : null,
            $this->deleted > 0 ? $this->deleted.' deleted' : null,
            $this->empty > 0 ? $this->empty.' without text' : null,
        ]);

        if ($skipped !== []) {
            $parts[] = 'Skipped: '.implode(', ', $skipped).'.';
        }

        if ($this->inaccessible > 0) {
            $parts[] = $this->inaccessible.' channel'.($this->inaccessible === 1 ? '' : 's').' not readable (add the app to the channel).';
        }

        return $parts;
    }

    /** @return array<int, array<string, string>> */
    private function collect(?string $since): array
    {
        $ids = array_values(array_unique(array_map('strval', (array) ($this->scope['channel_ids'] ?? []))));
        sort($ids);
        $days = (int) ($this->scope['days_back'] ?? 90);
        $state = $this->readState($since, $ids, $days);

        if ($since !== null && $state === []) {
            $this->stateReset = true;
        }

        $latest = $state['latest'] ?? [];
        $max = (int) config('brain.slack.max_messages', 5000);
        $window = (int) config('brain.slack.edit_window_seconds', 86400);
        $floor = time() - $days * 86400;
        $rows = [];
        $newLatest = [];

        foreach ($ids as $cid) {
            if (count($rows) >= $max) {
                $this->truncated = true;
                break;
            }

            $stored = isset($latest[$cid]) && is_string($latest[$cid]) && SlackText::validTs($latest[$cid]) ? $latest[$cid] : null;
            $oldest = $stored !== null ? self::minus($stored, $window, $floor) : sprintf('%d.000000', $floor);
            $name = (string) (($this->scope['channel_names'][$cid] ?? null) ?: $cid);

            try {
                $seen = $this->readChannel($cid, $name, $stored, $oldest, $max, $rows);
            } catch (SlackException $e) {
                if (in_array($e->errorCode, ['not_in_channel', 'not_found'], true)) {
                    $this->inaccessible++;

                    if ($stored !== null) {
                        $newLatest[$cid] = $stored;
                    }

                    continue;
                }

                throw $e;
            }

            $best = $seen;

            if ($stored !== null && ($best === null || strcmp(self::norm($stored), self::norm($best)) > 0)) {
                $best = $stored;
            }

            if ($best !== null) {
                $newLatest[$cid] = $best;
            }
        }

        if ($this->truncated) {
            $this->notes[] = 'The message limit was reached; the rest is not imported.';
        } else {
            $this->checkpoint = json_encode(['v' => 1, 'days_back' => $days, 'channel_ids' => $ids, 'latest' => $newLatest], JSON_UNESCAPED_SLASHES) ?: null;
        }

        return array_values($rows);
    }

    /**
     * @param  array<int, string>  $ids sorted
     * @return array<string, mixed>
     */
    private function readState(?string $since, array $ids, int $days): array
    {
        if ($since === null) {
            return [];
        }

        $s = json_decode($since, true);

        if (! is_array($s) || ($s['v'] ?? null) !== 1 || ($s['days_back'] ?? null) !== $days || ($s['channel_ids'] ?? null) !== $ids) {
            return [];
        }

        return ['latest' => array_filter((array) ($s['latest'] ?? []), 'is_string')];
    }

    /**
     * Reads one channel into $rows; returns the newest ts seen (including skipped messages) or null.
     *
     * @param  array<string, array<string, string>>  $rows
     */
    private function readChannel(string $cid, string $cname, ?string $stored, string $oldest, int $max, array &$rows): ?string
    {
        $cursor = '';
        $newest = null;
        $maxThreads = (int) config('brain.slack.max_threads', 100);
        $pages = 0;

        do {
            $page = $this->slack->history($cid, $oldest, $cursor);

            foreach ($page['messages'] as $m) {
                $ts = (string) ($m['ts'] ?? '');

                if (! SlackText::validTs($ts)) {
                    continue;
                }

                if ($newest === null || strcmp(self::norm($ts), self::norm($newest)) > 0) {
                    $newest = $ts;
                }

                $this->addMessage($cid, $cname, $m, false, $rows);

                $replyCount = (int) ($m['reply_count'] ?? 0);
                $threadTs = (string) ($m['thread_ts'] ?? '');

                if ($replyCount > 0 && $threadTs === $ts && $this->updated($ts, (string) ($m['latest_reply'] ?? ''), $stored)) {
                    if ($this->threads >= $maxThreads) {
                        if (! $this->threadsCapped) {
                            $this->notes[] = 'Thread limit reached; some replies were not read.';
                            $this->threadsCapped = true;
                        }

                        continue;
                    }

                    $this->threads++;
                    $this->readThread($cid, $cname, $ts, $rows);
                }

                if (count($rows) >= $max) {
                    $this->truncated = true;

                    return $newest;
                }
            }

            $cursor = $page['next'];
        } while ($cursor !== '' && ++$pages < 200);

        return $newest;
    }

    private function updated(string $ts, string $latestReply, ?string $stored): bool
    {
        if ($stored === null) {
            return true;
        }

        $s = self::norm($stored);

        return strcmp(self::norm($ts), $s) > 0 || ($latestReply !== '' && SlackText::validTs($latestReply) && strcmp(self::norm($latestReply), $s) > 0);
    }

    /** @param array<string, array<string, string>> $rows */
    private function readThread(string $cid, string $cname, string $threadTs, array &$rows): void
    {
        $cursor = '';

        for ($page = 0; $page < 5; $page++) {
            $res = $this->slack->replies($cid, $threadTs, $cursor);

            foreach ($res['messages'] as $m) {
                if ((string) ($m['ts'] ?? '') !== $threadTs) {
                    $this->addMessage($cid, $cname, $m, true, $rows);
                }
            }

            $cursor = $res['next'];

            if ($cursor === '') {
                return;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $m
     * @param  array<string, array<string, string>>  $rows
     */
    private function addMessage(string $cid, string $cname, array $m, bool $reply, array &$rows): void
    {
        $ts = (string) ($m['ts'] ?? '');
        $subtype = (string) ($m['subtype'] ?? '');

        if (! SlackText::validTs($ts)) {
            return;
        }

        if (in_array($subtype, self::DELETED, true) || ! empty($m['hidden'])) {
            $this->deleted++;

            return;
        }

        if (in_array($subtype, self::NOISE, true)) {
            $this->system++;

            return;
        }

        if ($subtype === 'bot_message' || (! isset($m['user']) && isset($m['bot_id']))) {
            $this->bots++;

            return;
        }

        $uid = (string) ($m['user'] ?? '');
        $uname = $this->nameOf($uid);   // before the text, so a mention of the author resolves too
        $text = TextExcerpt::clip(SlackText::plain((string) ($m['text'] ?? ''), $this->names), (int) config('brain.slack.text_excerpt_chars', 4000));

        if ($text === '') {
            $this->empty++;

            return;
        }

        $key = 'msg:'.$cid.':'.$ts;
        $rows[$key] = [
            'message_id' => $ts, 'channel_id' => $cid, 'channel_name' => $cname,
            'user_id' => $uid, 'user_name' => $uname,
            'thread_ts' => (string) ($m['thread_ts'] ?? ''), 'kind' => $reply ? 'reply' : 'message',
            'occurred_at' => SlackText::iso($ts), 'permalink' => $this->permalink($cid, $ts),
            'text' => $text,
            '_src_connection' => $this->connectionId, '_src_key' => $key, '_src_account' => $this->account,
        ];
    }

    /** Display name via users.info, cached for the run and bounded; without the optional users:read scope names stay as ids. */
    private function nameOf(string $uid): string
    {
        if ($uid === '') {
            return '';
        }

        if (isset($this->names[$uid])) {
            return $this->names[$uid];
        }

        if ($this->namesOff || $this->lookups >= (int) config('brain.slack.max_user_lookups', 200)) {
            return $uid;
        }

        $this->lookups++;

        try {
            $name = $this->slack->userName($uid);
        } catch (SlackException $e) {
            if ($e->errorCode === 'missing_scope') {
                $this->namesOff = true;
                $this->notes[] = 'Names show as Slack ids (add the users:read scope to the Slack app to resolve them).';
            } elseif (in_array($e->errorCode, ['reauthorize', 'rate_limited', 'slack_unavailable'], true)) {
                throw $e;
            }

            $name = '';
        }

        return $this->names[$uid] = $name !== '' ? $name : $uid;
    }

    /** Workspace-independent deep link (needs no workspace domain, which OAuth does not return). */
    private function permalink(string $cid, string $ts): string
    {
        return $this->teamId !== ''
            ? 'https://slack.com/app_redirect?'.http_build_query(['team' => $this->teamId, 'channel' => $cid, 'message_ts' => $ts])
            : '';
    }

    /** "int.frac" ts minus $seconds, never earlier than $floor (epoch seconds). */
    private static function minus(string $ts, int $seconds, int $floor): string
    {
        [$int, $frac] = array_pad(explode('.', $ts, 2), 2, '000000');

        return sprintf('%d.%s', max($floor, (int) $int - $seconds), (int) $int - $seconds < $floor ? '000000' : $frac);
    }

    /** Fixed-width form so plain string comparison orders timestamps (a float would lose microseconds). */
    private static function norm(string $ts): string
    {
        [$int, $frac] = array_pad(explode('.', $ts, 2), 2, '0');

        return str_pad($int, 11, '0', STR_PAD_LEFT).'.'.str_pad($frac, 6, '0', STR_PAD_RIGHT);
    }

    public static function datasetName(string $connectionId): string
    {
        return 'slack_'.substr(str_replace('-', '', $connectionId), 0, 8).'_messages';
    }

    public static function sourceKey(string $connectionId): string
    {
        return substr('slack:'.$connectionId, 0, 190);
    }
}
