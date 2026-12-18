<?php

declare(strict_types=1);

namespace App\Domain\AtlassianNotion;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin read-only client for the Notion API (fixed host https://api.notion.com).
 *
 * SSRF: host is a fixed constant; no URL from a response is ever followed or requested.
 * Throttling: 429 and 503 are retried up to MAX_RETRIES times honouring Retry-After via an injectable sleeper.
 */
class NotionClient
{
    public const API = 'https://api.notion.com/v1/';
    public const NOTION_VERSION = '2022-06-28';
    public const MAX_RETRIES = 3;
    public const MAX_WAIT_EACH = 60;
    public const MAX_WAIT_TOTAL = 120;

    private const UUID_RE = '/^[0-9a-fA-F]{8}-?[0-9a-fA-F]{4}-?[0-9a-fA-F]{4}-?[0-9a-fA-F]{4}-?[0-9a-fA-F]{12}$/';

    private ?string $token = null;
    private ?\Closure $sleeper = null;

    public function withToken(string $token): static
    {
        $c = clone $this;
        $c->token = $token;

        return $c;
    }

    /** @param \Closure(int): void $sleeper receives whole seconds to wait */
    public function withSleeper(\Closure $sleeper): static
    {
        $c = clone $this;
        $c->sleeper = $sleeper;

        return $c;
    }

    public static function validId(string $id): bool
    {
        return preg_match(self::UUID_RE, $id) === 1;
    }

    public static function safeId(string $id): string
    {
        if (! self::validId($id)) {
            throw new AtlassianNotionException('bad_id', 'That Notion page or database id is not valid.');
        }

        return strtolower($id);
    }

    /**
     * Verifies the integration token and returns bot/workspace metadata.
     *
     * @return array{bot_id: string, workspace_name: string, account_name: string}
     */
    public function me(bool $testing = false): array
    {
        $r = $this->request('GET', 'users/me', [], $testing);
        $bot = (array) ($r['bot'] ?? []);
        $workspace = (string) ($bot['workspace_name'] ?? '');
        $name = trim((string) ($r['name'] ?? ''));

        return [
            'bot_id' => (string) ($r['id'] ?? ''),
            'workspace_name' => AtlassianText::label($workspace !== '' ? $workspace : ($name !== '' ? $name : 'Notion Workspace')),
            'account_name' => AtlassianText::label($name !== '' ? $name : ($workspace !== '' ? $workspace : 'Notion Integration')),
        ];
    }

    /**
     * Searches pages and databases shared with this integration.
     *
     * @return array<int, array{id: string, object: string, title: string, url: string, last_edited_time: string, parent_type: string}>
     */
    public function listSharedItems(string $query = ''): array
    {
        $out = [];
        $cursor = null;

        for ($page = 0; $page < 5; $page++) {
            $payload = ['page_size' => 100];

            if ($query !== '') {
                $payload['query'] = $query;
            }

            if ($cursor !== null) {
                $payload['start_cursor'] = $cursor;
            }

            $r = $this->request('POST', 'search', $payload);

            foreach ((array) ($r['results'] ?? []) as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $obj = (string) ($item['object'] ?? '');
                $id = (string) ($item['id'] ?? '');

                if (! in_array($obj, ['page', 'database'], true) || ! self::validId($id)) {
                    continue;
                }

                $out[] = [
                    'id' => strtolower($id),
                    'object' => $obj,
                    'title' => AtlassianText::notionTitle($item),
                    'url' => (string) ($item['url'] ?? ''),
                    'last_edited_time' => (string) ($item['last_edited_time'] ?? ''),
                    'parent_type' => (string) ($item['parent']['type'] ?? ''),
                ];
            }

            if (empty($r['has_more']) || empty($r['next_cursor'])) {
                break;
            }

            $cursor = (string) $r['next_cursor'];
        }

        return array_slice($out, 0, 500);
    }

    /** @return array<string, mixed> */
    public function page(string $pageId): array
    {
        return $this->request('GET', 'pages/'.self::safeId($pageId));
    }

    /** @return array<string, mixed> */
    public function database(string $databaseId): array
    {
        return $this->request('GET', 'databases/'.self::safeId($databaseId));
    }

    /**
     * Queries one database for its pages (read-only).
     *
     * @return array{results: array<int, array<string, mixed>>, next_cursor: ?string, has_more: bool}
     */
    public function databasePages(string $databaseId, ?string $startCursor = null, ?string $sinceIso = null, int $pageSize = 100): array
    {
        $payload = [
            'page_size' => min(100, max(1, $pageSize)),
            'sorts' => [['timestamp' => 'last_edited_time', 'direction' => 'ascending']],
        ];

        if ($sinceIso !== null && $sinceIso !== '') {
            $payload['filter'] = [
                'timestamp' => 'last_edited_time',
                'last_edited_time' => ['on_or_after' => $sinceIso],
            ];
        }

        if ($startCursor !== null && $startCursor !== '') {
            $payload['start_cursor'] = $startCursor;
        }

        $r = $this->request('POST', 'databases/'.self::safeId($databaseId).'/query', $payload);

        return [
            'results' => array_values(array_filter((array) ($r['results'] ?? []), 'is_array')),
            'next_cursor' => is_string($r['next_cursor'] ?? null) && $r['next_cursor'] !== '' ? $r['next_cursor'] : null,
            'has_more' => ! empty($r['has_more']),
        ];
    }

    /**
     * Lists direct child blocks of a page/block.
     *
     * @return array{results: array<int, array<string, mixed>>, next_cursor: ?string, has_more: bool}
     */
    public function blockChildren(string $blockId, ?string $startCursor = null, int $pageSize = 100): array
    {
        $query = ['page_size' => min(100, max(1, $pageSize))];

        if ($startCursor !== null && $startCursor !== '') {
            $query['start_cursor'] = $startCursor;
        }

        $r = $this->request('GET', 'blocks/'.self::safeId($blockId).'/children', $query);

        return [
            'results' => array_values(array_filter((array) ($r['results'] ?? []), 'is_array')),
            'next_cursor' => is_string($r['next_cursor'] ?? null) && $r['next_cursor'] !== '' ? $r['next_cursor'] : null,
            'has_more' => ! empty($r['has_more']),
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $params = [], bool $testingCredentials = false): array
    {
        if ($this->token === null || $this->token === '') {
            throw new AtlassianNotionException('reauthorize', 'Notion token is missing. Reconnect Notion.', 401);
        }

        if (preg_match('#^[a-z0-9/_-]+$#i', $path) !== 1) {
            throw new AtlassianNotionException('bad_path', 'Invalid Notion API path.', 500);
        }

        $retries = 0;
        $waited = 0;

        while (true) {
            $req = Http::timeout(20)
                ->withoutRedirecting()
                ->withToken($this->token)
                ->withHeaders(['Notion-Version' => self::NOTION_VERSION])
                ->acceptJson();

            try {
                $res = $method === 'POST'
                    ? $req->post(self::API.$path, $params)
                    : $req->get(self::API.$path, $params);
            } catch (ConnectionException) {
                throw new AtlassianNotionException('notion_unavailable', 'Notion could not be reached. Try again shortly.', 502);
            }

            $status = $res->status();

            if (in_array($status, [429, 503], true)) {
                if ($retries >= self::MAX_RETRIES) {
                    throw $status === 503
                        ? new AtlassianNotionException('notion_unavailable', 'Notion is temporarily unavailable. Try again shortly.', 502)
                        : new AtlassianNotionException('rate_limited', 'Notion is rate-limiting requests. Try again in a minute.', 429);
                }

                $wait = $this->retryAfter($res, $retries + 1);

                if ($waited + $wait > self::MAX_WAIT_TOTAL) {
                    throw new AtlassianNotionException('rate_limited', 'Notion is rate-limiting requests. Try again in a minute.', 429);
                }

                ($this->sleeper ?? static function (int $s): void { sleep($s); })($wait);
                $waited += $wait;
                $retries++;

                continue;
            }

            if ($status === 401) {
                if ($testingCredentials) {
                    throw new AtlassianNotionException('credentials_rejected', 'Notion rejected that integration token. Check the token and try again.', 422);
                }

                throw new AtlassianNotionException('reauthorize', 'Notion access was revoked or the token is no longer valid. Enter a new token.', 401);
            }

            if ($status === 403) {
                if ($testingCredentials) {
                    throw new AtlassianNotionException('credentials_rejected', 'Notion rejected that integration token. Check its permissions and try again.', 422);
                }

                throw new AtlassianNotionException('forbidden', 'This Notion integration does not have permission to read that page or database. Share it with the integration in Notion.', 403);
            }

            if ($status === 404) {
                throw new AtlassianNotionException('not_found', 'That Notion page or database was not found or is not shared with the integration.', 404);
            }

            if ($status >= 500) {
                throw new AtlassianNotionException('notion_unavailable', 'Notion returned an error. Try again shortly.', 502);
            }

            if ($status >= 400) {
                throw new AtlassianNotionException('notion_error', 'Notion refused the request (HTTP '.$status.').', 422);
            }

            $body = $res->json();

            if (! is_array($body)) {
                throw new AtlassianNotionException('notion_unavailable', 'Notion returned an unexpected response.', 502);
            }

            return $body;
        }
    }

    private function retryAfter(Response $res, int $attempt): int
    {
        $h = trim((string) $res->header('Retry-After'));

        if ($h !== '' && ctype_digit($h)) {
            return min((int) $h, self::MAX_WAIT_EACH);
        }

        return min(2 * $attempt, self::MAX_WAIT_EACH);
    }
}
