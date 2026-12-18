<?php

declare(strict_types=1);

namespace App\Domain\AtlassianNotion;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin read-only client for Atlassian Cloud OAuth 2.0 (3LO), Confluence REST v2, and Jira REST v3.
 *
 * SSRF: hosts are FIXED constants (auth.atlassian.com for OAuth, api.atlassian.com for all API calls).
 * Never follows redirects; never calls arbitrary URLs from API responses (pagination cursors are
 * extracted and attached to fixed endpoint paths).
 * Throttling: 429 and 503 are retried up to MAX_RETRIES times honouring Retry-After via an injectable sleeper.
 */
class AtlassianClient
{
    public const AUTHORIZE_URL = 'https://auth.atlassian.com/authorize';
    public const TOKEN_URL = 'https://auth.atlassian.com/oauth/token';
    public const API = 'https://api.atlassian.com/';
    public const SERVICES = ['confluence', 'jira'];
    public const MAX_RETRIES = 3;
    public const MAX_WAIT_EACH = 60;
    public const MAX_WAIT_TOTAL = 120;

    private const CLOUD_ID_RE = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';
    private const SPACE_ID_RE = '/^[A-Za-z0-9_-]{1,64}$/';
    private const PROJECT_KEY_RE = '/^[A-Za-z][A-Za-z0-9_]{0,30}$/';

    private ?string $clientId = null;
    private ?string $clientSecret = null;
    private ?\Closure $sleeper = null;

    // Session (per run)
    private ?string $access = null;
    private ?string $refresh = null;
    private ?int $expiresAt = null;
    private ?\Closure $onRotate = null;

    public function withCredentials(?string $clientId, ?string $clientSecret): static
    {
        $c = clone $this;
        $c->clientId = $clientId;
        $c->clientSecret = $clientSecret;

        return $c;
    }

    /** @param \Closure(int): void $sleeper receives whole seconds to wait */
    public function withSleeper(\Closure $sleeper): static
    {
        $c = clone $this;
        $c->sleeper = $sleeper;

        return $c;
    }

    /** @param (\Closure(string, ?string, ?int): void)|null $onRotate */
    public function withSession(string $access, ?string $refresh = null, ?int $expiresAt = null, ?\Closure $onRotate = null): static
    {
        $c = clone $this;
        $c->access = $access;
        $c->refresh = $refresh !== '' ? $refresh : null;
        $c->expiresAt = $expiresAt;
        $c->onRotate = $onRotate;

        return $c;
    }

    public function configured(): bool
    {
        return (string) $this->clientId !== '' && (string) $this->clientSecret !== '';
    }

    public static function assertService(string $service): void
    {
        if (! in_array($service, self::SERVICES, true)) {
            throw new AtlassianNotionException('unknown_service', 'Unknown Atlassian service.', 404);
        }
    }

    public static function validCloudId(string $id): bool
    {
        return preg_match(self::CLOUD_ID_RE, $id) === 1;
    }

    public static function safeCloudId(string $id): string
    {
        if (! self::validCloudId($id)) {
            throw new AtlassianNotionException('bad_id', 'That Atlassian site id is not valid.');
        }

        return strtolower($id);
    }

    public static function safeSpaceId(string $id): string
    {
        if (preg_match(self::SPACE_ID_RE, $id) !== 1) {
            throw new AtlassianNotionException('bad_id', 'That Confluence space id is not valid.');
        }

        return $id;
    }

    public static function safeProjectKey(string $key): string
    {
        if (preg_match(self::PROJECT_KEY_RE, $key) !== 1) {
            throw new AtlassianNotionException('bad_id', 'That Jira project key is not valid.');
        }

        return strtoupper($key);
    }

    public static function redirectUri(): string
    {
        return (string) (config('brain.atlassian_notion.atlassian.redirect_uri') ?: url('/api/v1/atlassian/callback'));
    }

    public static function scopes(string $service): string
    {
        self::assertService($service);

        return match ($service) {
            'confluence' => (string) config('brain.atlassian_notion.atlassian.scopes.confluence', 'read:confluence-content.all read:confluence-space.summary offline_access'),
            'jira' => (string) config('brain.atlassian_notion.atlassian.scopes.jira', 'read:jira-work read:jira-user offline_access'),
        };
    }

    public function authUrl(string $service, string $state): string
    {
        self::assertService($service);
        $this->requireConfigured();

        return self::AUTHORIZE_URL.'?'.http_build_query([
            'audience' => 'api.atlassian.com',
            'client_id' => $this->clientId,
            'scope' => self::scopes($service),
            'redirect_uri' => self::redirectUri(),
            'state' => $state,
            'response_type' => 'code',
            'prompt' => 'consent',
        ]);
    }

    /** @return array{access_token: string, refresh_token: ?string, expires_in: ?int, scope: string} */
    public function exchangeCode(string $code): array
    {
        $this->requireConfigured();
        $body = $this->oauth([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::redirectUri(),
        ], true);

        return [
            'access_token' => (string) $body['access_token'],
            'refresh_token' => is_string($body['refresh_token'] ?? null) && $body['refresh_token'] !== '' ? $body['refresh_token'] : null,
            'expires_in' => isset($body['expires_in']) ? (int) $body['expires_in'] : null,
            'scope' => (string) ($body['scope'] ?? ''),
        ];
    }

    /** @return array<int, array{id: string, name: string, url: string, scopes: array<int, string>}> */
    public function accessibleResources(): array
    {
        $r = $this->call('GET', 'oauth/token/accessible-resources');
        $out = [];

        foreach ($r as $site) {
            if (! is_array($site)) {
                continue;
            }

            $id = (string) ($site['id'] ?? '');

            if (! self::validCloudId($id)) {
                continue;
            }

            $out[] = [
                'id' => strtolower($id),
                'name' => AtlassianText::label((string) ($site['name'] ?? $id)),
                'url' => rtrim((string) ($site['url'] ?? ''), '/'),
                'scopes' => array_values(array_filter(array_map('strval', (array) ($site['scopes'] ?? [])))),
            ];
        }

        return $out;
    }

    /** Best-effort identity lookup; returns null if /me is outside the granted scopes. @return array{email: ?string, name: ?string}|null */
    public function me(): ?array
    {
        try {
            $r = $this->call('GET', 'me');

            return [
                'email' => is_string($r['email'] ?? null) && $r['email'] !== '' ? $r['email'] : null,
                'name' => is_string($r['name'] ?? null) && $r['name'] !== '' ? AtlassianText::label($r['name']) : null,
            ];
        } catch (AtlassianNotionException) {
            return null;
        }
    }

    // ---- Confluence Cloud REST v2 --------------------------------------------

    /** @return array<int, array{id: string, key: string, name: string, type: string, status: string}> */
    public function confluenceSpaces(string $cloudId): array
    {
        $cid = self::safeCloudId($cloudId);
        $out = [];
        $cursor = null;

        for ($page = 0; $page < 5; $page++) {
            $query = ['limit' => 100, 'status' => 'current'];

            if ($cursor !== null) {
                $query['cursor'] = $cursor;
            }

            $r = $this->call('GET', "ex/confluence/{$cid}/wiki/api/v2/spaces", $query);

            foreach ((array) ($r['results'] ?? []) as $s) {
                if (! is_array($s) || ! isset($s['id'])) {
                    continue;
                }

                $sid = (string) $s['id'];

                if (preg_match(self::SPACE_ID_RE, $sid) !== 1) {
                    continue;
                }

                $out[] = [
                    'id' => $sid,
                    'key' => (string) ($s['key'] ?? $sid),
                    'name' => AtlassianText::label((string) ($s['name'] ?? $sid)),
                    'type' => (string) ($s['type'] ?? 'global'),
                    'status' => (string) ($s['status'] ?? 'current'),
                ];
            }

            $cursor = self::nextCursorFromLinks((array) ($r['_links'] ?? []));

            if ($cursor === null) {
                break;
            }
        }

        usort($out, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return array_slice($out, 0, 500);
    }

    /** @return array{id: string, key: string, name: string} */
    public function confluenceSpace(string $cloudId, string $spaceId): array
    {
        $cid = self::safeCloudId($cloudId);
        $sid = self::safeSpaceId($spaceId);
        $r = $this->call('GET', "ex/confluence/{$cid}/wiki/api/v2/spaces/{$sid}");

        return [
            'id' => (string) ($r['id'] ?? $sid),
            'key' => (string) ($r['key'] ?? $sid),
            'name' => AtlassianText::label((string) ($r['name'] ?? $sid)),
        ];
    }

    /**
     * @return array{results: array<int, array<string, mixed>>, next_cursor: ?string}
     */
    public function confluenceSpacePages(string $cloudId, string $spaceId, ?string $cursor = null, int $limit = 50): array
    {
        $cid = self::safeCloudId($cloudId);
        $sid = self::safeSpaceId($spaceId);
        $query = [
            'body-format' => 'storage',
            'status' => 'current',
            'sort' => '-modified-date',
            'limit' => min(100, max(1, $limit)),
        ];

        if ($cursor !== null && $cursor !== '') {
            $query['cursor'] = $cursor;
        }

        $r = $this->call('GET', "ex/confluence/{$cid}/wiki/api/v2/spaces/{$sid}/pages", $query);

        return [
            'results' => array_values(array_filter((array) ($r['results'] ?? []), 'is_array')),
            'next_cursor' => self::nextCursorFromLinks((array) ($r['_links'] ?? [])),
        ];
    }

    // ---- Jira Cloud REST v3 --------------------------------------------------

    /** @return array<int, array{id: string, key: string, name: string, project_type: string}> */
    public function jiraProjects(string $cloudId): array
    {
        $cid = self::safeCloudId($cloudId);
        $out = [];
        $startAt = 0;

        for ($page = 0; $page < 5; $page++) {
            $r = $this->call('GET', "ex/jira/{$cid}/rest/api/3/project/search", ['startAt' => $startAt, 'maxResults' => 50]);
            $values = (array) ($r['values'] ?? []);

            foreach ($values as $p) {
                if (! is_array($p) || empty($p['key'])) {
                    continue;
                }

                $key = (string) $p['key'];

                if (preg_match(self::PROJECT_KEY_RE, $key) !== 1) {
                    continue;
                }

                $out[] = [
                    'id' => (string) ($p['id'] ?? $key),
                    'key' => strtoupper($key),
                    'name' => AtlassianText::label((string) ($p['name'] ?? $key)),
                    'project_type' => (string) ($p['projectTypeKey'] ?? 'software'),
                ];
            }

            if (! empty($r['isLast']) || $values === []) {
                break;
            }

            $startAt += count($values);
        }

        usort($out, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return array_slice($out, 0, 500);
    }

    /** @return array{id: string, key: string, name: string} */
    public function jiraProject(string $cloudId, string $projectKey): array
    {
        $cid = self::safeCloudId($cloudId);
        $key = self::safeProjectKey($projectKey);
        $r = $this->call('GET', "ex/jira/{$cid}/rest/api/3/project/{$key}");

        return [
            'id' => (string) ($r['id'] ?? $key),
            'key' => strtoupper((string) ($r['key'] ?? $key)),
            'name' => AtlassianText::label((string) ($r['name'] ?? $key)),
        ];
    }

    /**
     * @return array{issues: array<int, array<string, mixed>>, next_page_token: ?string, is_last: bool, total: ?int}
     */
    public function jiraSearchIssues(string $cloudId, string $jql, ?string $nextPageToken = null, int $startAt = 0, int $maxResults = 50): array
    {
        $cid = self::safeCloudId($cloudId);
        $query = [
            'jql' => $jql,
            'maxResults' => min(100, max(1, $maxResults)),
            'fields' => 'summary,status,issuetype,priority,assignee,labels,description,comment,updated,created,project',
        ];

        if ($nextPageToken !== null && $nextPageToken !== '') {
            $query['nextPageToken'] = $nextPageToken;
        } elseif ($startAt > 0) {
            $query['startAt'] = $startAt;
        }

        $r = $this->call('GET', "ex/jira/{$cid}/rest/api/3/search/jql", $query);
        $issues = array_values(array_filter((array) ($r['issues'] ?? []), 'is_array'));
        $token = is_string($r['nextPageToken'] ?? null) && $r['nextPageToken'] !== '' ? $r['nextPageToken'] : null;
        $total = isset($r['total']) ? (int) $r['total'] : null;
        $isLast = array_key_exists('isLast', $r)
            ? (bool) $r['isLast']
            : ($token === null && ($total === null || $startAt + count($issues) >= $total));

        return [
            'issues' => $issues,
            'next_page_token' => $token,
            'is_last' => $isLast,
            'total' => $total,
        ];
    }

    // ---- OAuth & transport ---------------------------------------------------

    /** Extracts only the `cursor` query param from `_links.next`, never calling the external link directly. */
    private static function nextCursorFromLinks(array $links): ?string
    {
        $next = $links['next'] ?? null;

        if (! is_string($next) || $next === '') {
            return null;
        }

        $q = parse_url($next, PHP_URL_QUERY);

        if (! is_string($q) || $q === '') {
            return null;
        }

        parse_str($q, $params);
        $cursor = $params['cursor'] ?? null;

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }

    /**
     * @param  array<string, string>  $payload
     * @return array<string, mixed>
     */
    private function oauth(array $payload, bool $initial): array
    {
        try {
            $res = Http::timeout(20)
                ->withoutRedirecting()
                ->acceptJson()
                ->post(self::TOKEN_URL, $payload + [
                    'client_id' => (string) $this->clientId,
                    'client_secret' => (string) $this->clientSecret,
                ]);
        } catch (ConnectionException) {
            throw new AtlassianNotionException('atlassian_unavailable', 'Atlassian could not be reached. Try again shortly.', 502);
        }

        if ($res->status() === 429) {
            throw new AtlassianNotionException('rate_limited', 'Atlassian is rate-limiting requests. Try again in a minute.', 429);
        }

        if ($res->status() >= 500) {
            throw new AtlassianNotionException('atlassian_unavailable', 'Atlassian could not be reached. Try again shortly.', 502);
        }

        $body = $res->json();

        if ($res->successful() && is_array($body) && is_string($body['access_token'] ?? null) && $body['access_token'] !== '') {
            return $body;
        }

        $error = is_array($body) ? (string) ($body['error'] ?? '') : '';

        throw match (true) {
            in_array($error, ['invalid_client', 'unauthorized_client'], true) => new AtlassianNotionException('credentials_rejected', 'Atlassian rejected the app credentials (Client ID or secret). Check them in Enterprise Connect.', 422),
            $initial => new AtlassianNotionException('authorization_failed', 'Atlassian did not complete the sign-in. Please try again.'),
            default => new AtlassianNotionException('reauthorize', 'Atlassian access was revoked or expired. Reconnect.', 401),
        };
    }

    private function rotate(): void
    {
        if ($this->refresh === null) {
            throw new AtlassianNotionException('reauthorize', 'Atlassian access was revoked or expired. Reconnect.', 401);
        }

        $this->requireConfigured();
        $body = $this->oauth(['grant_type' => 'refresh_token', 'refresh_token' => $this->refresh], false);
        $this->access = (string) $body['access_token'];
        $this->refresh = is_string($body['refresh_token'] ?? null) && $body['refresh_token'] !== '' ? $body['refresh_token'] : $this->refresh;
        $this->expiresAt = isset($body['expires_in']) ? time() + (int) $body['expires_in'] : null;

        if ($this->onRotate !== null) {
            ($this->onRotate)($this->access, $this->refresh, $this->expiresAt);
        }
    }

    private function requireConfigured(): void
    {
        if (! $this->configured()) {
            throw new AtlassianNotionException('not_configured', 'Atlassian is not set up for this organization yet.', 409);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<int|string, mixed>
     */
    private function call(string $method, string $path, array $params = []): array
    {
        if (preg_match('#^[A-Za-z0-9/._-]+$#', $path) !== 1 || str_contains($path, '..')) {
            throw new AtlassianNotionException('bad_path', 'Invalid Atlassian API path.', 500);
        }

        if ($this->access === null) {
            throw new AtlassianNotionException('reauthorize', 'Atlassian access was revoked or expired. Reconnect.', 401);
        }

        if ($this->refresh !== null && $this->expiresAt !== null && $this->expiresAt - 60 < time()) {
            $this->rotate();
        }

        $retries = 0;
        $waited = 0;
        $refreshed = false;

        while (true) {
            $req = Http::timeout(20)
                ->withoutRedirecting()
                ->withToken((string) $this->access)
                ->acceptJson();

            try {
                $res = $method === 'POST'
                    ? $req->post(self::API.$path, $params)
                    : $req->get(self::API.$path, $params);
            } catch (ConnectionException) {
                throw new AtlassianNotionException('atlassian_unavailable', 'Atlassian could not be reached. Try again shortly.', 502);
            }

            $status = $res->status();

            if (in_array($status, [429, 503], true)) {
                if ($retries >= self::MAX_RETRIES) {
                    throw $status === 503
                        ? new AtlassianNotionException('atlassian_unavailable', 'Atlassian is temporarily unavailable. Try again shortly.', 502)
                        : new AtlassianNotionException('rate_limited', 'Atlassian is rate-limiting requests. Try again in a minute.', 429);
                }

                $wait = $this->retryAfter($res, $retries + 1);

                if ($waited + $wait > self::MAX_WAIT_TOTAL) {
                    throw new AtlassianNotionException('rate_limited', 'Atlassian is rate-limiting requests. Try again in a minute.', 429);
                }

                ($this->sleeper ?? static function (int $s): void { sleep($s); })($wait);
                $waited += $wait;
                $retries++;

                continue;
            }

            if ($status === 401) {
                if (! $refreshed && $this->refresh !== null) {
                    $refreshed = true;
                    $this->rotate();

                    continue;
                }

                throw new AtlassianNotionException('reauthorize', 'Atlassian access was revoked or expired. Reconnect.', 401);
            }

            if ($status === 403) {
                throw new AtlassianNotionException('forbidden', 'Atlassian refused access to that resource. Check the app scopes and site permissions.', 403);
            }

            if ($status === 404) {
                throw new AtlassianNotionException('not_found', 'That Atlassian site, space, or project was not found.', 404);
            }

            if ($status >= 500) {
                throw new AtlassianNotionException('atlassian_unavailable', 'Atlassian returned an error. Try again shortly.', 502);
            }

            if ($status >= 400) {
                throw new AtlassianNotionException('atlassian_error', 'Atlassian refused the request (HTTP '.$status.').', 422);
            }

            $body = $res->json();

            if (! is_array($body)) {
                throw new AtlassianNotionException('atlassian_unavailable', 'Atlassian returned an unexpected response.', 502);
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
