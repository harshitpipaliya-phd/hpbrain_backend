<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Microsoft\MicrosoftException;
use App\Domain\Microsoft\MicrosoftGraphClient;
use App\Domain\Microsoft\TextExcerpt;

/**
 * Teams' adapter: up to 10 chosen CHANNELS become one row per message or reply. Channel messages
 * only: no chats, no direct messages, no files, no meeting transcripts.
 *
 * Skipped and only COUNTED: system event messages and deleted messages. Stored per message: sender
 * display name and user id, created/modified time, team and channel name, web link and a bounded
 * plain-text excerpt (HTML stripped). No attachments, reactions or mentions lists.
 *
 * DELTA. Each channel has its own checkpoint, either {delta: <Graph deltaLink>} or, when Graph has no
 * delta for the channel, {since: <newest lastModified seen>} for the list-newer-than fallback.
 * The checkpoint is JSON {v, days_back, channels, state}. If days_back or the channel set differs
 * from the saved state the WHOLE state is discarded (full resync). A channel whose read was cut
 * short has no checkpoint, so it is read in full next time.
 *
 * REPLIES are fetched only for a thread whose parent message appeared in this round (new or
 * changed), at most `max_thread_fetches` threads per sync and 50 replies each; beyond that the
 * sync says so. REMOVALS ARE NOT PROPAGATED: counted only (removedKeys()).
 *
 * Provenance: `_src_connection`, `_src_key` ('tm:<channel>:<message>'), `_src_account`.
 */
final class TeamsSource implements DataSource
{
    public const HEADERS = ['item_id', 'kind', 'team', 'channel', 'subject', 'sender', 'sender_id', 'created_at', 'modified_at', 'web_link', 'text', '_src_connection', '_src_key', '_src_account'];
    private const SELECT = 'id,replyToId,messageType,createdDateTime,lastModifiedDateTime,deletedDateTime,subject,from,body,webUrl';
    private const MAX_REPLIES = 50;

    private ?string $checkpoint = null;
    private bool $stateReset = false;

    /** @var array<int, string> */
    private array $removed = [];

    /** @var array<int, string> */
    private array $notes = [];

    private int $system = 0;
    private int $deleted = 0;
    private int $missing = 0;
    private int $threadsFetched = 0;
    private bool $repliesCut = false;
    public bool $truncated = false;

    /** @param array<string, mixed> $scope {channels: [{team_id, team_name, channel_id, channel_name}], days_back} */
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
            sourceType: 'teams',
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 'teams:'.$this->connectionId,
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
            $this->system > 0 ? $this->system.' system event'.($this->system === 1 ? '' : 's') : null,
            $this->deleted > 0 ? $this->deleted.' deleted message'.($this->deleted === 1 ? '' : 's') : null,
        ]);

        if ($skipped !== []) {
            $parts[] = 'Skipped: '.implode(', ', $skipped).'.';
        }

        if ($this->missing > 0) {
            $parts[] = $this->missing.' selected channel'.($this->missing === 1 ? ' no longer exists' : 's no longer exist').'.';
        }

        if ($this->repliesCut) {
            $parts[] = 'Replies were read for the first '.(int) config('brain.microsoft.max_thread_fetches', 100).' changed threads only (limit reached).';
        }

        return $parts;
    }

    /** @return array<int, array<string, string>> */
    private function collect(?string $since): array
    {
        $channels = $this->channels();
        $days = (int) ($this->scope['days_back'] ?? 90);
        $state = $this->readState($since, $channels, $days);

        if ($since !== null && $state === []) {
            $this->stateReset = true;   // days_back or the channel set changed (or the state is unreadable): start over
        }

        $max = (int) config('brain.microsoft.max_messages', 2000);
        $rows = [];
        $newState = [];

        foreach ($channels as $ch) {
            $left = $max - count($rows);

            if ($left <= 0) {
                $this->truncated = true;
                break;
            }

            $id = self::channelId($ch);

            try {
                $res = $this->readChannel($ch, $state['state'][$id] ?? null, $days, $left);
            } catch (MicrosoftException $e) {
                if ($e->errorCode === 'not_found') {
                    $this->missing++;
                    continue;
                }

                throw $e;
            }

            foreach ($res['rows'] as $key => $row) {
                $rows[$key] = $row;
            }

            if ($res['state'] !== null) {
                $newState[$id] = $res['state'];
            } else {
                $this->truncated = true;
            }
        }

        if ($this->truncated) {
            $this->notes[] = 'The message limit was reached; the rest is not imported.';
        } else {
            $this->checkpoint = json_encode([
                'v' => 1, 'days_back' => $days, 'channels' => array_map(fn (array $c) => self::channelId($c), $channels), 'state' => $newState,
            ], JSON_UNESCAPED_SLASHES) ?: null;
        }

        return array_values($rows);
    }

    /** @return array<int, array{team_id: string, team_name: string, channel_id: string, channel_name: string}> sorted by id */
    private function channels(): array
    {
        $out = [];

        foreach ((array) ($this->scope['channels'] ?? []) as $c) {
            if (is_array($c) && isset($c['team_id'], $c['channel_id'])) {
                $out[self::channelId($c)] = [
                    'team_id' => (string) $c['team_id'], 'team_name' => (string) ($c['team_name'] ?? ''),
                    'channel_id' => (string) $c['channel_id'], 'channel_name' => (string) ($c['channel_name'] ?? ''),
                ];
            }
        }

        ksort($out);

        return array_values($out);
    }

    /** @param array<string, mixed> $c */
    private static function channelId(array $c): string
    {
        return $c['team_id'].'|'.$c['channel_id'];
    }

    /**
     * @param  array<int, array<string, string>>  $channels
     * @return array<string, mixed>
     */
    private function readState(?string $since, array $channels, int $days): array
    {
        if ($since === null) {
            return [];
        }

        $s = json_decode($since, true);

        if (! is_array($s) || ($s['v'] ?? null) !== 1 || ($s['days_back'] ?? null) !== $days
            || ($s['channels'] ?? null) !== array_map(fn (array $c) => self::channelId($c), $channels)) {
            return [];
        }

        return ['state' => array_filter((array) ($s['state'] ?? []), 'is_array')];
    }

    /**
     * @param  array<string, string>  $ch
     * @param  array<string, mixed>|null  $saved {delta?: string, since?: string}
     * @return array{rows: array<string, array<string, string>>, state: ?array<string, string>}
     */
    private function readChannel(array $ch, ?array $saved, int $days, int $limit): array
    {
        $base = '/teams/'.MicrosoftGraphClient::teamsId($ch['team_id'], 'team id').'/channels/'.MicrosoftGraphClient::teamsId($ch['channel_id'], 'channel id').'/messages';
        $cutoff = gmdate('Y-m-d\TH:i:s\Z', time() - $days * 86400);

        try {
            if (is_string($saved['since'] ?? null)) {
                return $this->readListed($ch, $base, (string) $saved['since'], $limit);
            }

            return $this->readDelta($ch, $base, is_string($saved['delta'] ?? null) ? $saved['delta'] : null, $cutoff, $limit);
        } catch (MicrosoftException $e) {
            if ($e->errorCode === 'delta_expired' && is_string($saved['delta'] ?? null)) {
                $this->stateReset = true;
                $this->notes[] = 'The saved change token expired; a full resync was done.';

                return $this->readDelta($ch, $base, null, $cutoff, $limit);
            }

            // Delta is not offered for this channel: list messages newer than the window and remember the newest time.
            if ($e->errorCode === 'microsoft_unavailable' && ($saved['delta'] ?? null) === null) {
                return $this->readListed($ch, $base, $cutoff, $limit);
            }

            throw $e;
        }
    }

    /** @return array{rows: array<string, array<string, string>>, state: ?array<string, string>} */
    private function readDelta(array $ch, string $base, ?string $link, string $cutoff, int $limit): array
    {
        $url = $link ?? $base.'/delta';
        $query = $link === null ? ['$filter' => 'lastModifiedDateTime gt '.$cutoff] : [];
        $rows = [];
        $delta = null;
        $threads = [];

        do {
            $page = $this->graph->deltaPage($url, $query);
            $query = [];

            foreach ($page['items'] as $m) {
                $this->take($m, $ch, $rows, $threads, $link === null ? $cutoff : null);
            }

            $url = $page['next'];
            $delta = $page['delta'];

            if ($url !== null && count($rows) >= $limit) {
                return ['rows' => array_slice($rows, 0, $limit, true), 'state' => null];   // cut short: read in full next time
            }
        } while ($url !== null);

        $this->readReplies($ch, $base, $threads, $rows);

        return ['rows' => array_slice($rows, 0, $limit, true), 'state' => count($rows) > $limit || $delta === null ? null : ['delta' => $delta]];
    }

    /** Fallback without delta: newest-first listing until messages are older than $since. */
    private function readListed(array $ch, string $base, string $since, int $limit): array
    {
        $url = $base;
        $query = ['$top' => 50];
        $rows = [];
        $threads = [];
        $newest = $since;
        $pages = 0;
        $complete = false;

        do {
            $page = $this->graph->deltaPage($url, $query);
            $query = [];
            $older = false;

            foreach ($page['items'] as $m) {
                $mod = (string) ($m['lastModifiedDateTime'] ?? $m['createdDateTime'] ?? '');

                if ($mod !== '' && strcmp($mod, $since) <= 0) {
                    $older = true;
                    continue;
                }

                if ($mod !== '' && strcmp($mod, $newest) > 0) {
                    $newest = $mod;
                }

                $this->take($m, $ch, $rows, $threads, null);
            }

            $url = $page['next'];
            $complete = $url === null || $older;

            if (! $complete && (count($rows) >= $limit || ++$pages >= 100)) {
                return ['rows' => array_slice($rows, 0, $limit, true), 'state' => null];
            }
        } while (! $complete);

        $this->readReplies($ch, $base, $threads, $rows);

        return ['rows' => array_slice($rows, 0, $limit, true), 'state' => count($rows) > $limit ? null : ['since' => $newest]];
    }

    /**
     * @param  array<string, mixed>  $m
     * @param  array<string, string>  $ch
     * @param  array<string, array<string, string>>  $rows
     * @param  array<string, string>  $threads parent message id => key, parents that changed this round
     */
    private function take(array $m, array $ch, array &$rows, array &$threads, ?string $cutoff): void
    {
        $id = (string) ($m['id'] ?? '');

        if ($id === '') {
            return;
        }

        $key = self::key($ch['channel_id'], $id);

        if (array_key_exists('@removed', $m) || ($m['deletedDateTime'] ?? null) !== null) {
            $this->deleted++;
            $this->removed[] = $key;
            unset($rows[$key]);

            return;
        }

        if (strtolower((string) ($m['messageType'] ?? 'message')) === 'systemeventmessage') {
            $this->system++;

            return;
        }

        $created = (string) ($m['createdDateTime'] ?? '');

        if ($cutoff !== null && $created !== '' && strcmp($created, $cutoff) < 0 && strcmp((string) ($m['lastModifiedDateTime'] ?? ''), $cutoff) < 0) {
            return;
        }

        $reply = is_string($m['replyToId'] ?? null) && $m['replyToId'] !== '';
        $rows[$key] = $this->row($m, $ch, $key, $reply);

        if (! $reply) {
            $threads[$id] = $key;
        }
    }

    /**
     * Replies of the threads whose parent changed this round. Bounded in threads and replies.
     *
     * @param  array<string, string>  $ch
     * @param  array<string, string>  $threads
     * @param  array<string, array<string, string>>  $rows
     */
    private function readReplies(array $ch, string $base, array $threads, array &$rows): void
    {
        $cap = (int) config('brain.microsoft.max_thread_fetches', 100);

        foreach (array_keys($threads) as $parentId) {
            if ($this->threadsFetched >= $cap) {
                $this->repliesCut = true;

                return;
            }

            $this->threadsFetched++;

            try {
                $page = $this->graph->deltaPage($base.'/'.MicrosoftGraphClient::teamsId((string) $parentId, 'message id').'/replies', ['$top' => self::MAX_REPLIES]);
            } catch (MicrosoftException $e) {
                if (in_array($e->errorCode, ['not_found', 'bad_id'], true)) {
                    continue;   // the thread disappeared meanwhile
                }

                throw $e;
            }

            foreach (array_slice($page['items'], 0, self::MAX_REPLIES) as $r) {
                $rid = (string) ($r['id'] ?? '');

                if ($rid === '' || isset($rows[self::key($ch['channel_id'], $rid)])) {
                    continue;
                }

                $r['replyToId'] = $r['replyToId'] ?? $parentId;
                $dummy = [];
                $this->take($r, $ch, $rows, $dummy, null);
            }
        }
    }

    /** @param array<string, mixed> $m @param array<string, string> $ch @return array<string, string> */
    private function row(array $m, array $ch, string $key, bool $reply): array
    {
        $body = (array) ($m['body'] ?? []);
        $content = (string) ($body['content'] ?? '');
        $text = strtolower((string) ($body['contentType'] ?? 'text')) === 'html' ? TextExcerpt::fromHtml($content) : $content;
        $user = $m['from']['user'] ?? $m['from']['application'] ?? [];
        $url = (string) ($m['webUrl'] ?? '');
        $subject = trim((string) ($m['subject'] ?? ''));

        return [
            'item_id' => (string) $m['id'],
            'kind' => $reply ? 'reply' : 'message',
            'team' => $ch['team_name'],
            'channel' => $ch['channel_name'],
            'subject' => mb_substr($subject, 0, 255),
            'sender' => mb_substr(trim((string) ($user['displayName'] ?? '')), 0, 255),
            'sender_id' => is_array($user) ? (string) ($user['id'] ?? '') : '',
            'created_at' => (string) ($m['createdDateTime'] ?? ''),
            'modified_at' => (string) ($m['lastModifiedDateTime'] ?? $m['createdDateTime'] ?? ''),
            'web_link' => str_starts_with($url, 'https://') ? $url : '',
            'text' => TextExcerpt::clip($text, (int) config('brain.microsoft.text_excerpt_chars', 4000)),
            '_src_connection' => $this->connectionId,
            '_src_key' => $key,
            '_src_account' => $this->account,
        ];
    }

    /** Natural keys are VARCHAR(191): an unusually long id is hashed rather than rejected. */
    private static function key(string $channelId, string $messageId): string
    {
        $k = 'tm:'.$channelId.':'.$messageId;

        return strlen($k) <= 180 ? $k : 'tm:h:'.sha1($channelId.':'.$messageId);
    }

    public static function datasetName(string $connectionId): string
    {
        return 'teams_'.substr(str_replace('-', '', $connectionId), 0, 8).'_messages';
    }

    public static function sourceKey(string $connectionId): string
    {
        return substr('teams:'.$connectionId, 0, 190);
    }
}
