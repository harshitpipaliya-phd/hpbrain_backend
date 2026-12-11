<?php

declare(strict_types=1);

namespace App\Domain\GoogleDrive;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Thin client for the three Google endpoints this connector needs. Hosts are
 * fixed constants (no user-supplied URL ever reaches Http::), so there is no
 * SSRF surface. Access tokens live only in local variables for one request;
 * only the refresh token is stored (sealed, by DriveService).
 *
 * Errors are mapped to DriveException with fixed messages: Google's response
 * bodies are never echoed, because they can contain account details.
 */
class GoogleDriveClient
{
    private ?string $clientId = null;

    private ?string $clientSecret = null;

    /** A copy bound to one organization's own Google OAuth client. */
    public function withCredentials(?string $clientId, ?string $clientSecret): static
    {
        $c = clone $this;
        $c->clientId = $clientId;
        $c->clientSecret = $clientSecret;

        return $c;
    }

    private function id(): string
    {
        return (string) ($this->clientId ?? config('brain.google_drive.client_id'));
    }

    private function secret(): string
    {
        return (string) ($this->clientSecret ?? config('brain.google_drive.client_secret'));
    }

    /** Must be byte-identical when starting sign-in and when exchanging the code. */
    public static function redirectUri(): string
    {
        return (string) (config('brain.google_drive.redirect_uri') ?: url('/api/v1/google-drive/callback'));
    }

    private const AUTH = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN = 'https://oauth2.googleapis.com/token';
    private const REVOKE = 'https://oauth2.googleapis.com/revoke';
    private const API = 'https://www.googleapis.com/drive/v3';

    public const FOLDER = 'application/vnd.google-apps.folder';

    public function configured(): bool
    {
        return $this->id() !== '' && $this->secret() !== '';
    }

    public function authUrl(string $state): string
    {
        $this->requireConfigured();

        return self::AUTH.'?'.http_build_query([
            'client_id' => $this->id(),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => config('brain.google_drive.scope').' email',
            'access_type' => 'offline',   // we need a refresh token
            'prompt' => 'consent',        // Google only issues one on consent
            'include_granted_scopes' => 'false',
            'state' => $state,
        ]);
    }

    /** @return array{refresh_token: string, access_token: string} */
    public function exchangeCode(string $code): array
    {
        $this->requireConfigured();
        $res = $this->post(self::TOKEN, [
            'code' => $code, 'client_id' => $this->id(), 'client_secret' => $this->secret(),
            'redirect_uri' => self::redirectUri(), 'grant_type' => 'authorization_code',
        ]);

        if (! $res->successful() || ! is_string($res->json('access_token')) || ! is_string($res->json('refresh_token'))) {
            throw new DriveException('authorization_failed', 'Google did not complete the sign-in. Please try connecting again.');
        }

        return ['refresh_token' => (string) $res->json('refresh_token'), 'access_token' => (string) $res->json('access_token')];
    }

    public function accessToken(string $refreshToken): string
    {
        $this->requireConfigured();
        $res = $this->post(self::TOKEN, [
            'refresh_token' => $refreshToken, 'client_id' => $this->id(),
            'client_secret' => $this->secret(), 'grant_type' => 'refresh_token',
        ]);

        if ($res->status() === 400 || $res->status() === 401) {
            throw new DriveException('reauthorize', 'Google access was revoked or expired. Reconnect Google Drive.', 401);
        }

        if (! $res->successful() || ! is_string($res->json('access_token'))) {
            throw new DriveException('google_unavailable', 'Google Drive could not be reached. Try again shortly.', 502);
        }

        return (string) $res->json('access_token');
    }

    public function revoke(string $token): void
    {
        try {
            $this->post(self::REVOKE, ['token' => $token]);
        } catch (\Throwable) {
            // Best effort: the stored secret is deleted either way.
        }
    }

    /** @return string the account's email address */
    public function accountEmail(string $accessToken): string
    {
        $res = $this->get($accessToken, '/about', ['fields' => 'user(emailAddress)']);

        return (string) ($res['user']['emailAddress'] ?? '');
    }

    /** @return array<int, array{id: string, name: string}> sub-folders of a folder ('root' = My Drive) */
    public function folders(string $accessToken, string $parent = 'root'): array
    {
        $out = [];
        $page = null;

        do {
            $res = $this->get($accessToken, '/files', array_filter([
                'q' => "'".$this->safeId($parent)."' in parents and mimeType = '".self::FOLDER."' and trashed = false",
                'fields' => 'nextPageToken,files(id,name)', 'orderBy' => 'name', 'pageSize' => 200,
                'pageToken' => $page,
            ]));

            foreach ((array) ($res['files'] ?? []) as $f) {
                $out[] = ['id' => (string) $f['id'], 'name' => (string) $f['name']];
            }

            $page = $res['nextPageToken'] ?? null;
        } while ($page !== null && count($out) < 1000);

        return $out;
    }

    /** @return array{id: string, name: string} */
    public function folder(string $accessToken, string $id): array
    {
        $res = $this->get($accessToken, '/files/'.rawurlencode($this->safeId($id)), ['fields' => 'id,name,mimeType,trashed']);

        if (($res['mimeType'] ?? '') !== self::FOLDER || ($res['trashed'] ?? false) === true) {
            throw new DriveException('not_a_folder', 'That item is not a folder you can use.');
        }

        return ['id' => (string) $res['id'], 'name' => (string) $res['name']];
    }

    /** @return array<int, array<string, mixed>> non-folder files directly in $folder */
    public function files(string $accessToken, string $folder): array
    {
        $out = [];
        $page = null;

        do {
            $res = $this->get($accessToken, '/files', array_filter([
                'q' => "'".$this->safeId($folder)."' in parents and mimeType != '".self::FOLDER."' and trashed = false",
                'fields' => 'nextPageToken,files(id,name,mimeType,modifiedTime,size,webViewLink)',
                'orderBy' => 'modifiedTime', 'pageSize' => 200, 'pageToken' => $page,
            ]));

            foreach ((array) ($res['files'] ?? []) as $f) {
                $out[] = $f;
            }

            $page = $res['nextPageToken'] ?? null;
        } while ($page !== null);

        return $out;
    }

    /** Plain text of a file, or null when it has no readable text form. */
    public function text(string $accessToken, array $file, int $maxChars): ?string
    {
        $mime = (string) ($file['mimeType'] ?? '');
        $id = rawurlencode($this->safeId((string) $file['id']));

        if ($mime === 'application/vnd.google-apps.document') {
            $res = $this->raw($accessToken, "/files/{$id}/export", ['mimeType' => 'text/plain']);
        } elseif ($mime === 'application/vnd.google-apps.spreadsheet') {
            $res = $this->raw($accessToken, "/files/{$id}/export", ['mimeType' => 'text/csv']);
        } elseif (str_starts_with($mime, 'text/') || in_array($mime, ['application/json'], true)) {
            if ((int) ($file['size'] ?? 0) > 2_000_000) {
                return null;
            }

            $res = $this->raw($accessToken, "/files/{$id}", ['alt' => 'media']);
        } else {
            return null;
        }

        if ($res === null) {
            return null;
        }

        return mb_substr(trim(mb_convert_encoding($res, 'UTF-8', 'UTF-8')), 0, $maxChars);
    }

    private function safeId(string $id): string
    {
        // Drive ids are [A-Za-z0-9_-]; refuse anything else so an id can never alter a query.
        if (! preg_match('/^[A-Za-z0-9_-]{1,128}$/', $id)) {
            throw new DriveException('bad_id', 'That folder id is not valid.');
        }

        return $id;
    }

    private function requireConfigured(): void
    {
        if (! $this->configured()) {
            throw new DriveException('not_configured', 'Google Drive is not set up on this server yet.', 409);
        }
    }

    private function http(): PendingRequest
    {
        return Http::timeout(20)->retry(2, 300, throw: false);
    }

    private function post(string $url, array $form): \Illuminate\Http\Client\Response
    {
        try {
            return $this->http()->asForm()->post($url, $form);
        } catch (ConnectionException) {
            throw new DriveException('google_unavailable', 'Google could not be reached. Try again shortly.', 502);
        }
    }

    /** @return array<string, mixed> */
    private function get(string $token, string $path, array $query): array
    {
        try {
            $res = $this->http()->withToken($token)->get(self::API.$path, $query);
        } catch (ConnectionException) {
            throw new DriveException('google_unavailable', 'Google Drive could not be reached. Try again shortly.', 502);
        }

        $this->check($res);

        return (array) $res->json();
    }

    private function raw(string $token, string $path, array $query): ?string
    {
        try {
            $res = $this->http()->withToken($token)->get(self::API.$path, $query);
        } catch (ConnectionException) {
            throw new DriveException('google_unavailable', 'Google Drive could not be reached. Try again shortly.', 502);
        }

        // A file that cannot be exported is skipped, not fatal.
        return $res->successful() ? $res->body() : null;
    }

    private function check(\Illuminate\Http\Client\Response $res): void
    {
        if ($res->successful()) {
            return;
        }

        throw match (true) {
            $res->status() === 401 => new DriveException('reauthorize', 'Google access was revoked or expired. Reconnect Google Drive.', 401),
            $res->status() === 403 => new DriveException('forbidden', 'Google denied access to that item.', 403),
            $res->status() === 404 => new DriveException('not_found', 'That Google Drive item was not found.', 404),
            $res->status() === 429 => new DriveException('rate_limited', 'Google is rate-limiting requests. Try again in a minute.', 429),
            default => new DriveException('google_unavailable', 'Google Drive returned an error. Try again shortly.', 502),
        };
    }
}
