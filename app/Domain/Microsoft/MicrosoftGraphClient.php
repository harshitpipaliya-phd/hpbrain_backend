<?php

declare(strict_types=1);

namespace App\Domain\Microsoft;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin client for the Microsoft identity platform and Microsoft Graph.
 *
 * SSRF: the two hosts are FIXED constants. The only URLs that ever come from
 * outside are Graph's own @odata.nextLink / @odata.deltaLink (re-validated by
 * assertGraphUrl: https, host graph.microsoft.com, no credentials, port 443) and
 * the pre-authenticated download redirect of a file (https, host on a short
 * allow-list of Microsoft file hosts, fetched WITHOUT our bearer token).
 *
 * Tokens: an access token lives only in this object's memory for one run; only
 * the refresh token is ever stored (sealed, by MicrosoftService). Microsoft
 * ROTATES refresh tokens, so a new one is handed to the onRotate callback.
 *
 * Errors become MicrosoftException with fixed messages; Microsoft's response
 * bodies are never echoed (they can name accounts and tenants).
 *
 * THROTTLING: 429 and 503 are retried at most MAX_RETRIES times, honouring
 * Retry-After, bounded per wait and in total. The sleeper is injectable so tests
 * never really sleep.
 */
class MicrosoftGraphClient
{
    public const LOGIN_HOST = 'login.microsoftonline.com';
    public const GRAPH_HOST = 'graph.microsoft.com';
    private const GRAPH = 'https://graph.microsoft.com/v1.0';
    public const SERVICES = ['sharepoint', 'outlook', 'onedrive', 'teams'];
    public const MAX_RETRIES = 3;
    public const MAX_WAIT_EACH = 30;
    public const MAX_WAIT_TOTAL = 60;
    public const MAX_DOWNLOAD_BYTES = 2_000_000;
    /** Hosts a Graph file download may redirect to. Anything else is not fetched. */
    private const DOWNLOAD_HOST_SUFFIXES = ['sharepoint.com', 'svc.ms', '1drv.com', '1drv.ms', 'microsoftusercontent.com'];

    private ?string $clientId = null;
    private ?string $clientSecret = null;
    private ?string $directory = null;
    private ?\Closure $sleeper = null;

    // Session (per run): which service's scopes, the sealed-at-rest refresh token, and the in-memory access token.
    private ?string $service = null;
    private ?string $refresh = null;
    private ?string $access = null;
    private ?\Closure $onRotate = null;

    /** A copy bound to one organization's own Entra ID app. */
    public function withCredentials(?string $clientId, ?string $clientSecret, ?string $directory = null): static
    {
        $c = clone $this;
        $c->clientId = $clientId;
        $c->clientSecret = $clientSecret;
        $c->directory = $directory;

        return $c;
    }

    /** @param \Closure(int): void $sleeper receives whole seconds to wait */
    public function withSleeper(\Closure $sleeper): static
    {
        $c = clone $this;
        $c->sleeper = $sleeper;

        return $c;
    }

    /** A copy that mints (and refreshes) its own access tokens from a refresh token. @param (\Closure(string): void)|null $onRotate */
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

    /** A copy using one already-minted access token (used right after sign-in). Cannot refresh. */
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
            throw new MicrosoftException('bad_service', 'Unknown Microsoft service.', 404);
        }
    }

    public static function scopeFor(string $service): string
    {
        self::assertService($service);

        return (string) config('brain.microsoft.scopes.'.$service);
    }

    /** GUID, domain name, or common|organizations|consumers. */
    public static function validDirectory(string $directory): bool
    {
        if (in_array($directory, ['common', 'organizations', 'consumers'], true)) {
            return true;
        }

        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $directory) === 1) {
            return true;
        }

        return strlen($directory) <= 253
            && preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/', $directory) === 1;
    }

    /** Ids placed into URL paths: Graph site ids (host,guid,guid), drive ids (b!...), item ids, mail folder ids. */
    public static function safeId(string $id, string $what = 'id'): string
    {
        if (preg_match('/^[A-Za-z0-9,._!$=-]{1,256}$/', $id) !== 1) {
            throw new MicrosoftException('bad_id', 'That '.$what.' is not valid.');
        }

        return $id;
    }

    /** Teams ids (team guid, channel "19:...@thread.tacv2", message ids): safeId plus ':' and '@'. Always rawurlencoded into paths. */
    public static function teamsId(string $id, string $what = 'id'): string
    {
        if (preg_match('/^[A-Za-z0-9,._!$=:@-]{1,256}$/', $id) !== 1) {
            throw new MicrosoftException('bad_id', 'That '.$what.' is not valid.');
        }

        return rawurlencode($id);
    }

    /** Must be byte-identical when starting sign-in and when exchanging the code. */
    public static function redirectUri(): string
    {
        return (string) (config('brain.microsoft.redirect_uri') ?: url('/api/v1/microsoft/callback'));
    }

    private function id(): string
    {
        return (string) ($this->clientId ?? config('brain.microsoft.client_id'));
    }

    private function secret(): string
    {
        return (string) ($this->clientSecret ?? config('brain.microsoft.client_secret'));
    }

    public function directory(): string
    {
        $d = (string) ($this->directory ?? config('brain.microsoft.directory') ?: 'organizations');

        return self::validDirectory($d) ? $d : 'organizations';
    }

    public function configured(): bool
    {
        return $this->id() !== '' && $this->secret() !== '';
    }

    private function loginUrl(string $leaf): string
    {
        return 'https://'.self::LOGIN_HOST.'/'.$this->directory().'/oauth2/v2.0/'.$leaf;
    }

    public function authUrl(string $service, string $state): string
    {
        $this->requireConfigured();

        return $this->loginUrl('authorize').'?'.http_build_query([
            'client_id' => $this->id(),
            'response_type' => 'code',
            'redirect_uri' => self::redirectUri(),
            'response_mode' => 'query',
            'scope' => self::scopeFor($service),
            'prompt' => 'select_account',
            'state' => $state,
        ]);
    }

    /** @return array{access_token: string, refresh_token: string} */
    public function exchangeCode(string $service, string $code): array
    {
        $this->requireConfigured();

        try {
            $body = $this->tokenRequest([
                'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::redirectUri(),
                'scope' => self::scopeFor($service),
            ]);
        } catch (MicrosoftException $e) {
            if (in_array($e->errorCode, ['reauthorize', 'credentials_rejected'], true)) {
                throw new MicrosoftException('authorization_failed', 'Microsoft did not complete the sign-in. Please try connecting again.');
            }

            throw $e;
        }

        if (! is_string($body['refresh_token'] ?? null) || $body['refresh_token'] === '') {
            throw new MicrosoftException('authorization_failed', 'Microsoft did not complete the sign-in. Please try connecting again.');
        }

        return ['access_token' => (string) $body['access_token'], 'refresh_token' => (string) $body['refresh_token']];
    }

    /**
     * One call to the token endpoint. @param array<string, string> $form
     * @return array<string, mixed> decoded body with a string access_token
     */
    private function tokenRequest(array $form): array
    {
        try {
            $res = $this->http()->asForm()->post($this->loginUrl('token'), $form + ['client_id' => $this->id(), 'client_secret' => $this->secret()]);
        } catch (ConnectionException) {
            throw new MicrosoftException('microsoft_unavailable', 'Microsoft could not be reached. Try again shortly.', 502);
        }

        if ($res->successful() && is_string($res->json('access_token')) && $res->json('access_token') !== '') {
            return (array) $res->json();
        }

        $error = (string) $res->json('error');

        throw match (true) {
            in_array($error, ['invalid_client', 'unauthorized_client'], true) => new MicrosoftException('credentials_rejected', 'Microsoft rejected the app credentials (client id or secret). Check them in Enterprise Connect.', 422),
            $res->status() === 429 => new MicrosoftException('rate_limited', 'Microsoft is rate-limiting requests. Try again in a minute.', 429),
            $res->status() >= 500 => new MicrosoftException('microsoft_unavailable', 'Microsoft could not be reached. Try again shortly.', 502),
            // invalid_grant (revoked, expired, password changed, consent withdrawn) and every other 4xx.
            default => new MicrosoftException('reauthorize', 'Microsoft access was revoked or expired. Reconnect the service.', 401),
        };
    }

    /** Mints an access token from the session's refresh token and keeps a rotated refresh token. */
    private function mint(): string
    {
        if ($this->refresh === null || $this->service === null) {
            throw new MicrosoftException('reauthorize', 'Microsoft access was revoked or expired. Reconnect the service.', 401);
        }

        $this->requireConfigured();
        $body = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $this->refresh, 'scope' => self::scopeFor($this->service)]);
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

    // ---- Graph: identity ----------------------------------------------------

    /** @return array{email: string, name: string} */
    public function me(): array
    {
        $r = $this->getJson('/me', ['$select' => 'displayName,mail,userPrincipalName']);

        return ['email' => (string) (($r['mail'] ?? '') ?: ($r['userPrincipalName'] ?? '')), 'name' => (string) ($r['displayName'] ?? '')];
    }

    // ---- Graph: SharePoint --------------------------------------------------

    /** @return array<int, array{id: string, name: string, web_url: string}> */
    public function searchSites(string $search): array
    {
        $r = $this->getJson('/sites', ['search' => $search, '$select' => 'id,displayName,name,webUrl', '$top' => 25]);
        $out = [];

        foreach ((array) ($r['value'] ?? []) as $s) {
            if (isset($s['id'])) {
                $out[] = ['id' => (string) $s['id'], 'name' => (string) ($s['displayName'] ?? $s['name'] ?? $s['id']), 'web_url' => (string) ($s['webUrl'] ?? '')];
            }
        }

        return array_slice($out, 0, 50);
    }

    /** @return array<int, array{id: string, name: string, drive_type: string, web_url: string}> */
    public function siteDrives(string $siteId): array
    {
        $r = $this->getJson('/sites/'.self::safeId($siteId, 'site id').'/drives', ['$select' => 'id,name,driveType,webUrl']);
        $out = [];

        foreach ((array) ($r['value'] ?? []) as $d) {
            if (isset($d['id'])) {
                $out[] = ['id' => (string) $d['id'], 'name' => (string) ($d['name'] ?? $d['id']), 'drive_type' => (string) ($d['driveType'] ?? ''), 'web_url' => (string) ($d['webUrl'] ?? '')];
            }
        }

        return $out;
    }

    /** @return array{id: string, name: string} */
    public function drive(string $driveId): array
    {
        $r = $this->getJson('/drives/'.self::safeId($driveId, 'drive id'), ['$select' => 'id,name']);

        return ['id' => (string) ($r['id'] ?? $driveId), 'name' => (string) ($r['name'] ?? $driveId)];
    }

    /** @return array<int, array{id: string, name: string}> sub-folders of a folder ('root' = the drive root) */
    public function driveFolders(string $driveId, string $parent = 'root'): array
    {
        $base = '/drives/'.self::safeId($driveId, 'drive id');
        $path = $parent === 'root' ? $base.'/root/children' : $base.'/items/'.self::safeId($parent, 'folder id').'/children';
        $out = [];
        $url = $path;
        $query = ['$select' => 'id,name,folder', '$top' => 200];
        $pages = 0;

        do {
            $r = $this->getJson($url, $query);

            foreach ((array) ($r['value'] ?? []) as $i) {
                if (isset($i['id'], $i['folder'])) {
                    $out[] = ['id' => (string) $i['id'], 'name' => (string) ($i['name'] ?? $i['id'])];
                }
            }

            $url = isset($r['@odata.nextLink']) ? (string) $r['@odata.nextLink'] : null;
            $query = [];
        } while ($url !== null && ++$pages < 10 && count($out) < 1000);

        usort($out, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $out;
    }

    /** @return array{id: string, name: string, path: string} a folder; path is its readable path from the drive root ('' if unknown) */
    public function folder(string $driveId, string $itemId): array
    {
        $r = $this->getJson('/drives/'.self::safeId($driveId, 'drive id').'/items/'.self::safeId($itemId, 'folder id'), ['$select' => 'id,name,folder,parentReference,deleted']);

        if (! isset($r['folder']) || isset($r['deleted'])) {
            throw new MicrosoftException('not_a_folder', 'That item is not a folder you can use.');
        }

        $parent = self::pathOf($r['parentReference']['path'] ?? null);
        $name = (string) ($r['name'] ?? '');
        // The drive root itself has no parent path; its children's path is '' + '/name'.
        $path = $parent === null ? '' : rtrim($parent, '/').'/'.$name;

        return ['id' => (string) ($r['id'] ?? $itemId), 'name' => $name, 'path' => $path];
    }

    /** "/drives/{id}/root:/A/B" or "/drive/root:/A/B" -> "/A/B" ('' for the root); null when absent. */
    public static function pathOf(mixed $parentReferencePath): ?string
    {
        if (! is_string($parentReferencePath) || ! str_contains($parentReferencePath, 'root:')) {
            return null;
        }

        $p = rawurldecode((string) substr($parentReferencePath, (int) strpos($parentReferencePath, 'root:') + 5));

        return rtrim($p, '/');
    }

    // ---- Graph: Outlook -----------------------------------------------------

    /** @return array<int, array{id: string, name: string, total: int}> */
    public function mailFolders(): array
    {
        $out = [];
        $url = '/me/mailFolders';
        $query = ['$select' => 'id,displayName,totalItemCount', '$top' => 100];
        $pages = 0;

        do {
            $r = $this->getJson($url, $query);

            foreach ((array) ($r['value'] ?? []) as $f) {
                if (isset($f['id'])) {
                    $out[] = ['id' => (string) $f['id'], 'name' => (string) ($f['displayName'] ?? $f['id']), 'total' => (int) ($f['totalItemCount'] ?? 0)];
                }
            }

            $url = isset($r['@odata.nextLink']) ? (string) $r['@odata.nextLink'] : null;
            $query = [];
        } while ($url !== null && ++$pages < 5);

        return $out;
    }

    /** @return array{id: string, name: string} */
    public function mailFolder(string $folderId): array
    {
        $r = $this->getJson('/me/mailFolders/'.self::safeId($folderId, 'folder id'), ['$select' => 'id,displayName']);

        return ['id' => (string) ($r['id'] ?? $folderId), 'name' => (string) ($r['displayName'] ?? $folderId)];
    }

    // ---- Graph: OneDrive ----------------------------------------------------

    /** @return array{id: string, name: string} the signed-in user's own drive */
    public function myDrive(): array
    {
        $r = $this->getJson('/me/drive', ['$select' => 'id,name']);

        if (! is_string($r['id'] ?? null) || $r['id'] === '') {
            throw new MicrosoftException('not_found', 'That Microsoft item was not found.', 404);
        }

        return ['id' => $r['id'], 'name' => (string) ($r['name'] ?? 'OneDrive')];
    }

    // ---- Graph: Teams -------------------------------------------------------

    /** @return array<int, array{id: string, name: string}> */
    public function joinedTeams(): array
    {
        return $this->listAll('/me/joinedTeams', ['$select' => 'id,displayName'], 'displayName', 3);
    }

    /** @return array<int, array{id: string, name: string}> */
    public function teamChannels(string $teamId): array
    {
        return $this->listAll('/teams/'.self::teamsId($teamId, 'team id').'/channels', ['$select' => 'id,displayName'], 'displayName', 2);
    }

    /** @return array{id: string, name: string} */
    public function team(string $teamId): array
    {
        $r = $this->getJson('/teams/'.self::teamsId($teamId, 'team id'), ['$select' => 'id,displayName']);

        return ['id' => (string) ($r['id'] ?? $teamId), 'name' => (string) ($r['displayName'] ?? $teamId)];
    }

    /** @return array{id: string, name: string} */
    public function channel(string $teamId, string $channelId): array
    {
        $r = $this->getJson('/teams/'.self::teamsId($teamId, 'team id').'/channels/'.self::teamsId($channelId, 'channel id'), ['$select' => 'id,displayName']);

        return ['id' => (string) ($r['id'] ?? $channelId), 'name' => (string) ($r['displayName'] ?? $channelId)];
    }

    /** @return array<int, array{id: string, name: string}> */
    private function listAll(string $path, array $query, string $nameField, int $maxPages): array
    {
        $out = [];
        $url = $path;
        $pages = 0;

        do {
            $r = $this->getJson($url, $query);
            $query = [];

            foreach ((array) ($r['value'] ?? []) as $i) {
                if (is_array($i) && isset($i['id'])) {
                    $out[] = ['id' => (string) $i['id'], 'name' => (string) ($i[$nameField] ?? $i['id'])];
                }
            }

            $url = isset($r['@odata.nextLink']) ? (string) $r['@odata.nextLink'] : null;
        } while ($url !== null && ++$pages < $maxPages);

        return $out;
    }

    // ---- Graph: delta paging (shared by both sources) -----------------------

    /**
     * One page of a delta query. $urlOrPath is a Graph path on the first call, or an
     * @odata.nextLink / @odata.deltaLink afterwards (validated).
     *
     * @param  array<string, mixed>  $query  ignored for absolute links (they carry their own)
     * @param  array<string, string>  $headers
     * @return array{items: array<int, array<string, mixed>>, next: ?string, delta: ?string}
     */
    public function deltaPage(string $urlOrPath, array $query = [], array $headers = []): array
    {
        $r = $this->getJson($urlOrPath, $query, $headers);
        $next = isset($r['@odata.nextLink']) ? self::assertGraphUrl((string) $r['@odata.nextLink']) : null;
        $delta = isset($r['@odata.deltaLink']) ? self::assertGraphUrl((string) $r['@odata.deltaLink']) : null;

        return ['items' => array_values(array_filter((array) ($r['value'] ?? []), 'is_array')), 'next' => $next, 'delta' => $delta];
    }

    /** Only https://graph.microsoft.com[:443]/... without credentials is an acceptable server-supplied link. */
    public static function assertGraphUrl(string $url): string
    {
        $p = parse_url($url);

        if (! is_array($p) || ($p['scheme'] ?? '') !== 'https' || ($p['host'] ?? '') !== self::GRAPH_HOST
            || isset($p['user']) || isset($p['pass']) || (isset($p['port']) && (int) $p['port'] !== 443)) {
            throw new MicrosoftException('bad_link', 'Microsoft returned a link that was not accepted. The sync was stopped for safety.', 502);
        }

        return $url;
    }

    // ---- Graph: file content ------------------------------------------------

    /**
     * Raw bytes of a drive item, or null when it cannot be read (gone, forbidden,
     * too large, or redirected somewhere that is not a Microsoft file host).
     * Throttling and outages THROW, so a transient failure is retried by the next
     * sync instead of silently importing a file without its text.
     */
    public function download(string $driveId, string $itemId): ?string
    {
        $path = '/drives/'.self::safeId($driveId, 'drive id').'/items/'.self::safeId($itemId, 'item id').'/content';
        $res = $this->send($path, [], [], false);
        $status = $res->status();

        if (in_array($status, [301, 302, 303, 307, 308], true)) {
            $location = (string) $res->header('Location');

            if (! $this->downloadHostAllowed($location)) {
                return null;
            }

            try {
                $res = $this->http()->get($location);   // pre-authenticated URL: NO bearer token goes to this host
            } catch (ConnectionException) {
                throw new MicrosoftException('microsoft_unavailable', 'Microsoft could not be reached. Try again shortly.', 502);
            }

            $status = $res->status();
        }

        if ($status === 429 || $status >= 500) {
            throw new MicrosoftException($status === 429 ? 'rate_limited' : 'microsoft_unavailable', 'Microsoft is busy or unavailable. Try again shortly.', $status === 429 ? 429 : 502);
        }

        if ($status !== 200 || strlen($res->body()) > self::MAX_DOWNLOAD_BYTES) {
            return null;
        }

        return $res->body();
    }

    private function downloadHostAllowed(string $url): bool
    {
        $p = parse_url($url);

        if (! is_array($p) || ($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass'])) {
            return false;
        }

        $host = strtolower((string) ($p['host'] ?? ''));

        if ($host === '' || (isset($p['port']) && (int) $p['port'] !== 443)) {
            return false;
        }

        foreach (self::DOWNLOAD_HOST_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return true;
            }
        }

        return false;
    }

    // ---- transport -----------------------------------------------------------

    private function requireConfigured(): void
    {
        if (! $this->configured()) {
            throw new MicrosoftException('not_configured', 'Microsoft 365 is not set up for this organization yet.', 409);
        }
    }

    private function http(): PendingRequest
    {
        return Http::timeout(20);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    private function getJson(string $urlOrPath, array $query = [], array $headers = []): array
    {
        $res = $this->send($urlOrPath, $query, $headers, true);
        $this->check($res);

        return (array) $res->json();
    }

    /**
     * GET with the bearer token, one refresh on 401, and bounded Retry-After handling for 429/503.
     * Returns the last response; callers decide what a non-2xx means.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     */
    private function send(string $urlOrPath, array $query, array $headers, bool $follow): Response
    {
        $url = str_starts_with($urlOrPath, '/') ? self::GRAPH.$urlOrPath : self::assertGraphUrl($urlOrPath);
        $retries = 0;
        $waited = 0;
        $refreshed = false;

        while (true) {
            $token = $this->access ?? $this->mint();
            $req = $this->http()->withToken($token)->withHeaders($headers);

            if (! $follow) {
                $req = $req->withoutRedirecting();
            }

            try {
                // An empty query array would REPLACE the query string already inside a nextLink/deltaLink.
                $res = $query === [] ? $req->get($url) : $req->get($url, $query);
            } catch (ConnectionException) {
                throw new MicrosoftException('microsoft_unavailable', 'Microsoft could not be reached. Try again shortly.', 502);
            }

            if ($res->status() === 401) {
                if ($this->refresh !== null && ! $refreshed) {
                    $refreshed = true;
                    $this->access = null;   // mint() on the next loop; an invalid_grant there becomes 'reauthorize'

                    continue;
                }

                throw new MicrosoftException('reauthorize', 'Microsoft access was revoked or expired. Reconnect the service.', 401);
            }

            if (in_array($res->status(), [429, 503], true) && $retries < self::MAX_RETRIES) {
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
            $res->status() === 403 => new MicrosoftException('forbidden', 'Microsoft denied access to that item. An administrator may need to grant consent for the app.', 403),
            $res->status() === 404 => new MicrosoftException('not_found', 'That Microsoft item was not found.', 404),
            $res->status() === 410 => new MicrosoftException('delta_expired', 'The saved Microsoft change token expired.', 410),
            $res->status() === 429 => new MicrosoftException('rate_limited', 'Microsoft is rate-limiting requests. Try again in a minute.', 429),
            default => new MicrosoftException('microsoft_unavailable', 'Microsoft returned an error. Try again shortly.', 502),
        };
    }
}
