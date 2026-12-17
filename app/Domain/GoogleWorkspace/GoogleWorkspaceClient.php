<?php

declare(strict_types=1);

namespace App\Domain\GoogleWorkspace;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin client for Google sign-in, Gmail and Google Calendar (read-only scopes).
 *
 * SSRF: every host is a FIXED constant (accounts.google.com, oauth2.googleapis.com,
 * gmail.googleapis.com, www.googleapis.com). Google paginates with opaque TOKENS, not
 * URLs; a server-supplied page/sync token is only ever placed in a query string after
 * assertToken() (charset + length), so nothing Google returns can redirect a request.
 *
 * Tokens: an access token lives only in this object's memory for one run; only the
 * refresh token is stored (sealed, by GoogleWorkspaceService). The OAuth client id and
 * secret are the organization's existing Google app keys (the Drive connector's).
 *
 * Errors become GoogleWorkspaceException with fixed messages; Google's bodies are never echoed.
 * 429/503 (and 403 rate-limit) are retried at most MAX_RETRIES times honouring Retry-After,
 * bounded per wait and in total. The sleeper is injectable so tests never really sleep.
 */
class GoogleWorkspaceClient
{
    public const MAX_RETRIES = 3;
    public const MAX_WAIT_EACH = 30;
    public const MAX_WAIT_TOTAL = 60;
    private const AUTH = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN = 'https://oauth2.googleapis.com/token';
    private const USERINFO = 'https://www.googleapis.com/oauth2/v3/userinfo';
    private const GMAIL = 'https://gmail.googleapis.com/gmail/v1/users/me';
    private const CALENDAR = 'https://www.googleapis.com/calendar/v3';
    public const SERVICES = ['gmail', 'calendar'];

    private ?string $clientId = null;
    private ?string $clientSecret = null;
    private ?\Closure $sleeper = null;
    private ?string $service = null;
    private ?string $refresh = null;
    private ?string $access = null;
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

    /** @param (\Closure(string): void)|null $onRotate */
    public function withSession(string $service, string $refreshToken, ?\Closure $onRotate = null): static
    {
        self::assertService($service);
        $c = clone $this;
        $c->service = $service;
        $c->refresh = $refreshToken;
        $c->access = null;
        $c->onRotate = $onRotate;

        return $c;
    }

    public function withAccessToken(string $service, string $accessToken): static
    {
        self::assertService($service);
        $c = clone $this;
        $c->service = $service;
        $c->refresh = null;
        $c->access = $accessToken;
        $c->onRotate = null;

        return $c;
    }

    public static function assertService(string $service): void
    {
        if (! in_array($service, self::SERVICES, true)) {
            throw new GoogleWorkspaceException('bad_service', 'Unknown Google service.', 404);
        }
    }

    public static function scopeFor(string $service): string
    {
        self::assertService($service);

        return (string) config('brain.google_workspace.scopes.'.$service);
    }

    public static function redirectUri(): string
    {
        return (string) (config('brain.google_workspace.redirect_uri') ?: url('/api/v1/google-workspace/callback'));
    }

    /** Opaque page / sync tokens and Gmail history ids placed into query strings. */
    public static function assertToken(string $t): string
    {
        if (preg_match('/^[A-Za-z0-9._~+\/=:-]{1,2048}$/', $t) !== 1) {
            throw new GoogleWorkspaceException('bad_link', 'Google returned a value that was not accepted. The sync was stopped for safety.', 502);
        }

        return $t;
    }

    /** Label and calendar ids placed into URLs / scope. */
    public static function safeId(string $id, string $what = 'id'): string
    {
        if (preg_match('/^[A-Za-z0-9@._#%+=~-]{1,256}$/', $id) !== 1) {
            throw new GoogleWorkspaceException('bad_id', 'That '.$what.' is not valid.');
        }

        return $id;
    }

    private function id(): string
    {
        return (string) ($this->clientId ?? config('brain.google_drive.client_id'));
    }

    private function secret(): string
    {
        return (string) ($this->clientSecret ?? config('brain.google_drive.client_secret'));
    }

    public function configured(): bool
    {
        return $this->id() !== '' && $this->secret() !== '';
    }

    private function requireConfigured(): void
    {
        if (! $this->configured()) {
            throw new GoogleWorkspaceException('not_configured', 'Google app keys are not set up for this organization yet.', 409);
        }
    }

    public function authUrl(string $service, string $state): string
    {
        $this->requireConfigured();

        return self::AUTH.'?'.http_build_query([
            'client_id' => $this->id(),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => self::scopeFor($service).' openid email',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ]);
    }

    /** @return array{access_token: string, refresh_token: string} */
    public function exchangeCode(string $code): array
    {
        $this->requireConfigured();

        try {
            $body = $this->tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::redirectUri()]);
        } catch (GoogleWorkspaceException $e) {
            if (in_array($e->errorCode, ['reauthorize'], true)) {
                throw new GoogleWorkspaceException('authorization_failed', 'Google did not complete the sign-in. Please try connecting again.');
            }

            throw $e;
        }

        if (! is_string($body['refresh_token'] ?? null) || $body['refresh_token'] === '') {
            throw new GoogleWorkspaceException('authorization_failed', 'Google did not complete the sign-in. Please try connecting again.');
        }

        return ['access_token' => (string) $body['access_token'], 'refresh_token' => (string) $body['refresh_token']];
    }

    /** @param array<string, string> $form @return array<string, mixed> */
    private function tokenRequest(array $form): array
    {
        try {
            $res = $this->http()->asForm()->post(self::TOKEN, $form + ['client_id' => $this->id(), 'client_secret' => $this->secret()]);
        } catch (ConnectionException) {
            throw new GoogleWorkspaceException('google_unavailable', 'Google could not be reached. Try again shortly.', 502);
        }

        if ($res->successful() && is_string($res->json('access_token')) && $res->json('access_token') !== '') {
            return (array) $res->json();
        }

        $error = (string) $res->json('error');

        throw match (true) {
            in_array($error, ['invalid_client', 'unauthorized_client'], true) => new GoogleWorkspaceException('credentials_rejected', 'Google rejected the app keys (client id or secret). Check them in the Google app keys form.', 422),
            $res->status() === 429 => new GoogleWorkspaceException('rate_limited', 'Google is rate-limiting requests. Try again in a minute.', 429),
            $res->status() >= 500 => new GoogleWorkspaceException('google_unavailable', 'Google could not be reached. Try again shortly.', 502),
            default => new GoogleWorkspaceException('reauthorize', 'Google access was revoked or expired. Reconnect the service.', 401),
        };
    }

    private function mint(): string
    {
        if ($this->refresh === null) {
            throw new GoogleWorkspaceException('reauthorize', 'Google access was revoked or expired. Reconnect the service.', 401);
        }

        $this->requireConfigured();
        $body = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $this->refresh]);
        $this->access = (string) $body['access_token'];
        $rotated = $body['refresh_token'] ?? null;

        if (is_string($rotated) && $rotated !== '' && $rotated !== $this->refresh) {
            $this->refresh = $rotated;

            if ($this->onRotate !== null) {
                ($this->onRotate)($rotated);
            }
        }

        return $this->access;
    }

    // ---- identity -----------------------------------------------------------

    /** @return array{email: string, name: string} */
    public function me(): array
    {
        $r = $this->getJson(self::USERINFO);

        return ['email' => (string) ($r['email'] ?? ''), 'name' => (string) ($r['name'] ?? '')];
    }

    // ---- Gmail --------------------------------------------------------------

    /** @return array<int, array{id: string, name: string, type: string}> */
    public function labels(): array
    {
        $r = $this->getJson(self::GMAIL.'/labels');
        $out = [];

        foreach ((array) ($r['labels'] ?? []) as $l) {
            if (isset($l['id'])) {
                $out[] = ['id' => (string) $l['id'], 'name' => (string) ($l['name'] ?? $l['id']), 'type' => (string) ($l['type'] ?? 'user')];
            }
        }

        return $out;
    }

    /** The mailbox's current history id (taken BEFORE listing, so changes made during a sync are caught next time). */
    public function historyId(): string
    {
        $r = $this->getJson(self::GMAIL.'/profile');

        return self::assertToken((string) ($r['historyId'] ?? ''));
    }

    /** @return array{ids: array<int, string>, next: ?string} */
    public function listMessages(string $labelId, int $days, ?string $pageToken): array
    {
        $q = ['labelIds' => self::safeId($labelId, 'label id'), 'q' => 'newer_than:'.max(1, $days).'d', 'maxResults' => 100];

        if ($pageToken !== null) {
            $q['pageToken'] = self::assertToken($pageToken);
        }

        $r = $this->getJson(self::GMAIL.'/messages', $q);
        $ids = [];

        foreach ((array) ($r['messages'] ?? []) as $m) {
            if (isset($m['id']) && is_string($m['id'])) {
                $ids[] = $m['id'];
            }
        }

        return ['ids' => $ids, 'next' => isset($r['nextPageToken']) ? self::assertToken((string) $r['nextPageToken']) : null];
    }

    /**
     * @return array{added: array<int, string>, deleted: array<int, string>, history_id: ?string, next: ?string}
     * @throws GoogleWorkspaceException 'history_expired' when Google no longer has that history id
     */
    public function history(string $startHistoryId, ?string $pageToken): array
    {
        $q = ['startHistoryId' => self::assertToken($startHistoryId), 'maxResults' => 500];

        if ($pageToken !== null) {
            $q['pageToken'] = self::assertToken($pageToken);
        }

        try {
            $r = $this->getJson(self::GMAIL.'/history', $q);
        } catch (GoogleWorkspaceException $e) {
            throw $e->errorCode === 'not_found' ? new GoogleWorkspaceException('history_expired', 'The saved Gmail change marker expired.', 410) : $e;
        }

        $added = [];
        $deleted = [];

        foreach ((array) ($r['history'] ?? []) as $h) {
            foreach (['messagesAdded', 'labelsAdded', 'labelsRemoved'] as $k) {
                foreach ((array) ($h[$k] ?? []) as $e) {
                    if (is_string($e['message']['id'] ?? null)) {
                        $added[] = $e['message']['id'];
                    }
                }
            }

            foreach ((array) ($h['messagesDeleted'] ?? []) as $e) {
                if (is_string($e['message']['id'] ?? null)) {
                    $deleted[] = $e['message']['id'];
                }
            }
        }

        return [
            'added' => $added, 'deleted' => $deleted,
            'history_id' => isset($r['historyId']) ? self::assertToken((string) $r['historyId']) : null,
            'next' => isset($r['nextPageToken']) ? self::assertToken((string) $r['nextPageToken']) : null,
        ];
    }

    /** One message in full format, or null if it no longer exists. @return array<string, mixed>|null */
    public function message(string $id): ?array
    {
        try {
            return $this->getJson(self::GMAIL.'/messages/'.rawurlencode(self::safeId($id, 'message id')), ['format' => 'full']);
        } catch (GoogleWorkspaceException $e) {
            if ($e->errorCode === 'not_found') {
                return null;
            }

            throw $e;
        }
    }

    // ---- Calendar -----------------------------------------------------------

    /** @return array<int, array{id: string, name: string, primary: bool}> calendars whose events can be read */
    public function calendars(): array
    {
        $out = [];
        $page = null;
        $n = 0;

        do {
            $r = $this->getJson(self::CALENDAR.'/users/me/calendarList', array_filter(['maxResults' => 250, 'minAccessRole' => 'reader', 'pageToken' => $page !== null ? self::assertToken($page) : null]));

            foreach ((array) ($r['items'] ?? []) as $c) {
                if (isset($c['id']) && ($c['accessRole'] ?? 'reader') !== 'freeBusyReader') {
                    $out[] = ['id' => (string) $c['id'], 'name' => (string) (($c['summaryOverride'] ?? '') ?: ($c['summary'] ?? $c['id'])), 'primary' => (bool) ($c['primary'] ?? false)];
                }
            }

            $page = isset($r['nextPageToken']) ? (string) $r['nextPageToken'] : null;
        } while ($page !== null && ++$n < 4);

        return $out;
    }

    /**
     * One page of a calendar's events. With a sync token the window parameters must NOT be sent (Google rejects them).
     *
     * @return array{items: array<int, array<string, mixed>>, next: ?string, sync: ?string}
     * @throws GoogleWorkspaceException 'sync_expired' (410) when the sync token is no longer valid
     */
    public function events(string $calendarId, ?string $syncToken, ?int $timeMin, ?int $timeMax, ?string $pageToken): array
    {
        $q = ['singleEvents' => 'true', 'showDeleted' => 'true', 'maxResults' => 250];

        if ($syncToken !== null) {
            $q['syncToken'] = self::assertToken($syncToken);
        } else {
            $q['timeMin'] = gmdate('Y-m-d\TH:i:s\Z', (int) $timeMin);
            $q['timeMax'] = gmdate('Y-m-d\TH:i:s\Z', (int) $timeMax);
        }

        if ($pageToken !== null) {
            $q['pageToken'] = self::assertToken($pageToken);
        }

        $r = $this->getJson(self::CALENDAR.'/calendars/'.rawurlencode(self::safeId($calendarId, 'calendar id')).'/events', $q);

        return [
            'items' => array_values(array_filter((array) ($r['items'] ?? []), 'is_array')),
            'next' => isset($r['nextPageToken']) ? self::assertToken((string) $r['nextPageToken']) : null,
            'sync' => isset($r['nextSyncToken']) ? self::assertToken((string) $r['nextSyncToken']) : null,
        ];
    }

    // ---- transport ----------------------------------------------------------

    private function http(): PendingRequest
    {
        return Http::timeout(20);
    }

    /** @param array<string, mixed> $query @return array<string, mixed> */
    private function getJson(string $url, array $query = []): array
    {
        $res = $this->send($url, $query);
        $this->check($res);

        return (array) $res->json();
    }

    /** @param array<string, mixed> $query */
    private function send(string $url, array $query): Response
    {
        $retries = 0;
        $waited = 0;
        $refreshed = false;

        while (true) {
            $token = $this->access ?? $this->mint();

            try {
                $res = $this->http()->withToken($token)->get($url, $query);
            } catch (ConnectionException) {
                throw new GoogleWorkspaceException('google_unavailable', 'Google could not be reached. Try again shortly.', 502);
            }

            if ($res->status() === 401) {
                if ($this->refresh !== null && ! $refreshed) {
                    $refreshed = true;
                    $this->access = null;

                    continue;
                }

                throw new GoogleWorkspaceException('reauthorize', 'Google access was revoked or expired. Reconnect the service.', 401);
            }

            if ($this->throttled($res) && $retries < self::MAX_RETRIES) {
                $wait = $this->retryAfter($res, $retries + 1);

                if ($waited + $wait > self::MAX_WAIT_TOTAL) {
                    return $res;
                }

                ($this->sleeper ?? static function (int $s): void { sleep($s); })($wait);
                $waited += $wait;
                $retries++;

                continue;
            }

            return $res;
        }
    }

    private function throttled(Response $res): bool
    {
        if (in_array($res->status(), [429, 503], true)) {
            return true;
        }

        return $res->status() === 403 && str_contains(strtolower((string) $res->json('error.errors.0.reason')), 'ratelimit');
    }

    private function retryAfter(Response $res, int $attempt): int
    {
        $h = trim((string) $res->header('Retry-After'));

        if ($h !== '' && ctype_digit($h)) {
            return min((int) $h, self::MAX_WAIT_EACH);
        }

        if ($h !== '' && ($t = strtotime($h)) !== false) {
            return max(0, min($t - time(), self::MAX_WAIT_EACH));
        }

        return min(2 * $attempt, self::MAX_WAIT_EACH);
    }

    private function check(Response $res): void
    {
        if ($res->successful()) {
            return;
        }

        throw match (true) {
            $this->throttled($res) => new GoogleWorkspaceException('rate_limited', 'Google is rate-limiting requests. Try again in a minute.', 429),
            $res->status() === 403 => new GoogleWorkspaceException('forbidden', 'Google denied access. The Gmail or Calendar API may need to be enabled in the Google app, or consent was not granted.', 403),
            $res->status() === 404 => new GoogleWorkspaceException('not_found', 'That Google item was not found.', 404),
            $res->status() === 410 => new GoogleWorkspaceException('sync_expired', 'The saved Google change token expired.', 410),
            default => new GoogleWorkspaceException('google_unavailable', 'Google returned an error. Try again shortly.', 502),
        };
    }
}
