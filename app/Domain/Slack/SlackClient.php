<?php

declare(strict_types=1);

namespace App\Domain\Slack;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin client for the Slack Web API and OAuth v2.
 *
 * SSRF: the hosts are FIXED constants (slack.com for the consent page, slack.com/api
 * for every call). No URL from a response is ever requested; Slack method names are
 * validated against a strict pattern before they are placed in the URL.
 *
 * Tokens: the bot token (xoxb-) is the long-lived credential and is stored sealed by
 * SlackService. With token rotation switched on in the Slack app, a refresh token and
 * an expiry accompany it; the client refreshes once when needed and hands the new
 * pair to the onRotate callback so the service can re-seal it.
 *
 * Errors: Slack answers HTTP 200 with {"ok": false, "error": "<code>"}. Codes are mapped
 * to SlackException with fixed messages; Slack's bodies and the token are never echoed.
 *
 * THROTTLING: 429 (and 503) are retried at most MAX_RETRIES times honouring Retry-After,
 * bounded per wait and in total. The sleeper is injectable so tests never really sleep.
 */
class SlackClient
{
    public const AUTHORIZE_URL = 'https://slack.com/oauth/v2/authorize';
    public const API = 'https://slack.com/api/';
    public const MAX_RETRIES = 3;
    public const MAX_WAIT_EACH = 60;
    public const MAX_WAIT_TOTAL = 120;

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

    /** @param (\Closure(string, ?string, ?int): void)|null $onRotate receives access, refresh, expires-at epoch */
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

    /** Must be byte-identical when starting sign-in and when exchanging the code. */
    public static function redirectUri(): string
    {
        return (string) (config('brain.slack.redirect_uri') ?: url('/api/v1/slack/callback'));
    }

    public static function scopes(): string
    {
        return (string) config('brain.slack.scopes', 'channels:read,channels:history');
    }

    public function authUrl(string $state): string
    {
        $this->requireConfigured();

        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_id' => $this->clientId, 'scope' => self::scopes(), 'redirect_uri' => self::redirectUri(), 'state' => $state,
        ]);
    }

    /**
     * @return array{access_token: string, refresh_token: ?string, expires_in: ?int, team_id: string, team_name: string, scope: string}
     */
    public function exchangeCode(string $code): array
    {
        $this->requireConfigured();
        $body = $this->oauth(['code' => $code, 'redirect_uri' => self::redirectUri()], true);

        return [
            'access_token' => (string) $body['access_token'],
            'refresh_token' => is_string($body['refresh_token'] ?? null) && $body['refresh_token'] !== '' ? $body['refresh_token'] : null,
            'expires_in' => isset($body['expires_in']) ? (int) $body['expires_in'] : null,
            'team_id' => (string) ($body['team']['id'] ?? ''),
            'team_name' => (string) ($body['team']['name'] ?? ''),
            'scope' => (string) ($body['scope'] ?? ''),
        ];
    }

    /**
     * One call to oauth.v2.access (code exchange or refresh). @param array<string, string> $form
     *
     * @return array<string, mixed> decoded body with a string access_token
     */
    private function oauth(array $form, bool $initial): array
    {
        try {
            $res = Http::timeout(20)->asForm()->post(self::API.'oauth.v2.access', $form + ['client_id' => (string) $this->clientId, 'client_secret' => (string) $this->clientSecret]);
        } catch (ConnectionException) {
            throw new SlackException('slack_unavailable', 'Slack could not be reached. Try again shortly.', 502);
        }

        if ($res->status() === 429) {
            throw new SlackException('rate_limited', 'Slack is rate-limiting requests. Try again in a minute.', 429);
        }

        if ($res->status() >= 500) {
            throw new SlackException('slack_unavailable', 'Slack could not be reached. Try again shortly.', 502);
        }

        if ($res->json('ok') === true && is_string($res->json('access_token')) && $res->json('access_token') !== '') {
            return (array) $res->json();
        }

        $error = (string) $res->json('error');

        throw match (true) {
            in_array($error, ['invalid_client_id', 'bad_client_secret', 'invalid_client'], true) => new SlackException('credentials_rejected', 'Slack rejected the app credentials (client id or secret). Check them in Enterprise Connect.', 422),
            $initial => new SlackException('authorization_failed', 'Slack did not complete the sign-in. Please try adding the app again.'),
            default => new SlackException('reauthorize', 'Slack access was revoked or expired. Reconnect Slack.', 401),
        };
    }

    private function rotate(): void
    {
        if ($this->refresh === null) {
            throw new SlackException('reauthorize', 'Slack access was revoked or expired. Reconnect Slack.', 401);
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

    // ---- Web API: reads ------------------------------------------------------

    /** @return array<int, array{id: string, name: string, num_members: int, is_member: bool}> public, non-archived channels */
    public function channels(): array
    {
        $out = [];
        $cursor = '';

        for ($page = 0; $page < 5; $page++) {
            $r = $this->call('conversations.list', array_filter([
                'types' => 'public_channel', 'exclude_archived' => 'true', 'limit' => 200, 'cursor' => $cursor,
            ], fn ($v) => $v !== ''));

            foreach ((array) ($r['channels'] ?? []) as $c) {
                if (is_array($c) && isset($c['id']) && empty($c['is_private'])) {
                    $out[] = [
                        'id' => (string) $c['id'], 'name' => (string) ($c['name'] ?? $c['id']),
                        'num_members' => (int) ($c['num_members'] ?? 0), 'is_member' => (bool) ($c['is_member'] ?? false),
                    ];
                }
            }

            $cursor = (string) ($r['response_metadata']['next_cursor'] ?? '');

            if ($cursor === '') {
                break;
            }
        }

        usort($out, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return array_slice($out, 0, 1000);
    }

    /** @return array{id: string, name: string, is_private: bool} */
    public function channel(string $channelId): array
    {
        $r = $this->call('conversations.info', ['channel' => self::safeId($channelId)]);
        $c = (array) ($r['channel'] ?? []);

        return ['id' => (string) ($c['id'] ?? $channelId), 'name' => (string) ($c['name'] ?? $channelId), 'is_private' => ! empty($c['is_private']) || ! empty($c['is_im']) || ! empty($c['is_mpim'])];
    }

    /**
     * One page of conversations.history (newest first).
     *
     * @return array{messages: array<int, array<string, mixed>>, next: string}
     */
    public function history(string $channelId, string $oldest, string $cursor = '', int $limit = 200): array
    {
        $r = $this->call('conversations.history', array_filter([
            'channel' => self::safeId($channelId), 'oldest' => $oldest, 'limit' => $limit, 'cursor' => $cursor,
        ], fn ($v) => $v !== ''));

        return ['messages' => array_values(array_filter((array) ($r['messages'] ?? []), 'is_array')), 'next' => (string) ($r['response_metadata']['next_cursor'] ?? '')];
    }

    /** @return array{messages: array<int, array<string, mixed>>, next: string} one page of a thread (parent first) */
    public function replies(string $channelId, string $threadTs, string $cursor = '', int $limit = 200): array
    {
        $r = $this->call('conversations.replies', array_filter([
            'channel' => self::safeId($channelId), 'ts' => $threadTs, 'limit' => $limit, 'cursor' => $cursor,
        ], fn ($v) => $v !== ''));

        return ['messages' => array_values(array_filter((array) ($r['messages'] ?? []), 'is_array')), 'next' => (string) ($r['response_metadata']['next_cursor'] ?? '')];
    }

    /** Display name of a user ('' if unknown). Needs the optional users:read scope. */
    public function userName(string $userId): string
    {
        $r = $this->call('users.info', ['user' => self::safeId($userId)]);
        $u = (array) ($r['user'] ?? []);
        $profile = (array) ($u['profile'] ?? []);

        return trim((string) (($profile['display_name'] ?? '') ?: ($profile['real_name'] ?? '') ?: ($u['real_name'] ?? '') ?: ($u['name'] ?? '')));
    }

    /** Best effort: the caller ignores failures. */
    public function revoke(): void
    {
        $this->call('auth.revoke', [], true, false);
    }

    /** Slack ids are upper-case alphanumerics (C…, G…, U…, W…, B…). */
    public static function safeId(string $id): string
    {
        if (preg_match('/^[A-Z][A-Z0-9]{1,31}$/', $id) !== 1) {
            throw new SlackException('bad_id', 'That Slack id is not valid.');
        }

        return $id;
    }

    // ---- transport -----------------------------------------------------------

    private function requireConfigured(): void
    {
        if (! $this->configured()) {
            throw new SlackException('not_configured', 'Slack is not set up for this organization yet.', 409);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function call(string $method, array $params = [], bool $post = false, bool $mayRefresh = true): array
    {
        if (preg_match('/^[a-z]+(\.[a-zA-Z]+)+$/', $method) !== 1) {
            throw new SlackException('bad_method', 'Unknown Slack method.', 500);
        }

        if ($this->access === null) {
            throw new SlackException('reauthorize', 'Slack access was revoked or expired. Reconnect Slack.', 401);
        }

        if ($mayRefresh && $this->refresh !== null && $this->expiresAt !== null && $this->expiresAt - 60 < time()) {
            $this->rotate();
        }

        $retries = 0;
        $waited = 0;
        $refreshed = false;

        while (true) {
            $req = Http::timeout(20)->withToken((string) $this->access)->acceptJson();

            try {
                $res = $post ? $req->asForm()->post(self::API.$method, $params) : $req->get(self::API.$method, $params);
            } catch (ConnectionException) {
                throw new SlackException('slack_unavailable', 'Slack could not be reached. Try again shortly.', 502);
            }

            if (in_array($res->status(), [429, 503], true)) {
                if ($retries >= self::MAX_RETRIES) {
                    throw $this->throttled($res);
                }

                $wait = $this->retryAfter($res, $retries + 1);

                if ($waited + $wait > self::MAX_WAIT_TOTAL) {
                    throw $this->throttled($res);
                }

                ($this->sleeper ?? static function (int $s): void { sleep($s); })($wait);
                $waited += $wait;
                $retries++;

                continue;
            }

            if ($res->status() >= 500) {
                throw new SlackException('slack_unavailable', 'Slack returned an error. Try again shortly.', 502);
            }

            $body = $res->json();

            if (is_array($body) && ($body['ok'] ?? false) === true) {
                return $body;
            }

            $error = is_array($body) ? (string) ($body['error'] ?? '') : '';

            if ($error === 'token_expired' && $mayRefresh && ! $refreshed && $this->refresh !== null) {
                $refreshed = true;
                $this->rotate();

                continue;
            }

            if ($error === 'ratelimited') {
                if ($retries < self::MAX_RETRIES && $waited + ($wait = $this->retryAfter($res, $retries + 1)) <= self::MAX_WAIT_TOTAL) {
                    ($this->sleeper ?? static function (int $s): void { sleep($s); })($wait);
                    $waited += $wait;
                    $retries++;

                    continue;
                }
            }

            throw self::mapError($error);
        }
    }

    private function throttled(Response $res): SlackException
    {
        return $res->status() === 503
            ? new SlackException('slack_unavailable', 'Slack is busy or unavailable. Try again shortly.', 502)
            : new SlackException('rate_limited', 'Slack is rate-limiting requests. Try again in a minute.', 429);
    }

    private function retryAfter(Response $res, int $attempt): int
    {
        $h = trim((string) $res->header('Retry-After'));

        if ($h !== '' && ctype_digit($h)) {
            return min((int) $h, self::MAX_WAIT_EACH);
        }

        return min(2 * $attempt, self::MAX_WAIT_EACH);
    }

    public static function mapError(string $code): SlackException
    {
        return match (true) {
            in_array($code, ['invalid_auth', 'token_revoked', 'account_inactive', 'not_authed', 'token_expired', 'invalid_refresh_token'], true)
                => new SlackException('reauthorize', 'Slack access was revoked or expired. Reconnect Slack.', 401),
            $code === 'ratelimited' => new SlackException('rate_limited', 'Slack is rate-limiting requests. Try again in a minute.', 429),
            $code === 'missing_scope' => new SlackException('missing_scope', 'The Slack app is missing a permission it needs (channels:read, channels:history). Add the scopes in the Slack app and add it to the workspace again.', 403),
            $code === 'channel_not_found' => new SlackException('not_found', 'That Slack channel was not found.', 404),
            $code === 'not_in_channel' => new SlackException('not_in_channel', 'The Slack app has not been added to that channel. Invite it with /invite in Slack.', 403),
            $code === 'user_not_found' => new SlackException('not_found', 'That Slack user was not found.', 404),
            default => new SlackException('slack_unavailable', 'Slack returned an error. Try again shortly.', 502),
        };
    }
}
