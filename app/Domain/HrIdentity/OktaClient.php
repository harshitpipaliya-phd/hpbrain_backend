<?php

declare(strict_types=1);

namespace App\Domain\HrIdentity;

use App\Domain\Microsoft\TextExcerpt;

/**
 * Read-only Okta API client (/api/v1/users and /api/v1/groups).
 *
 * PRIVACY-FIRST:
 * - Only extracts id, status, lastLogin, and profile.displayName / department / title for users.
 * - Never stores or returns email, mobilePhone, login, recovery_question, or credentials.
 * - Only extracts id, profile.name, and member count for groups.
 * - Link header rel="next" pagination is strictly validated so next host === org host.
 */
final class OktaClient
{
    public function __construct(private readonly HrHttpClient $http)
    {
    }

    public function http(): HrHttpClient
    {
        return $this->http;
    }

    /**
     * Tests Okta connectivity and returns a strictly non-PII preview sample.
     *
     * @return array{ok: bool, status: int, sample: array<int, array<string, string>>, user_count_in_sample: int, group_count_in_sample: int}
     */
    public function test(string $baseUrl, string $token): array
    {
        $parsed = HrIdentityRules::parseOktaUrl($baseUrl);
        $headers = $this->authHeaders($token);

        $usersRes = $this->http->get($parsed['normalized'].'/api/v1/users?limit=5', $headers);
        $users = $this->projectUsers($usersRes['data']);

        $groupsRes = $this->http->get($parsed['normalized'].'/api/v1/groups?limit=5&expand=stats', $headers);
        $groups = $this->projectGroups($groupsRes['data']);

        return [
            'ok' => true,
            'status' => $usersRes['status'],
            'sample' => array_slice($users, 0, 5),
            'user_count_in_sample' => count($users),
            'group_count_in_sample' => count($groups),
        ];
    }

    /**
     * Fetches Okta users with Link header pagination (host === org host).
     *
     * @return array{records: array<int, array<string, string>>, latest_updated: ?string, truncated: bool}
     */
    public function fetchUsers(string $baseUrl, string $token, ?string $sinceIso = null, int $maxPages = 50, int $maxRecords = 10000): array
    {
        $parsed = HrIdentityRules::parseOktaUrl($baseUrl);
        $headers = $this->authHeaders($token);
        $url = $parsed['normalized'].'/api/v1/users?limit=200';

        if ($sinceIso !== null && $sinceIso !== '') {
            $url .= '&filter='.rawurlencode('lastUpdated gt "'.$sinceIso.'"');
        }

        $out = [];
        $latestUpdated = $sinceIso;
        $pages = 0;
        $truncated = false;

        while ($url !== null) {
            if ($pages >= $maxPages || count($out) >= $maxRecords) {
                $truncated = true;
                break;
            }

            $pages++;
            $res = $this->http->get($url, $headers);
            $batch = is_array($res['data']) ? $res['data'] : [];

            foreach ($batch as $raw) {
                if (! is_array($raw)) {
                    continue;
                }

                $projected = $this->projectUser($raw);

                if ($projected !== null) {
                    $out[] = $projected;
                }

                $lu = isset($raw['lastUpdated']) && is_string($raw['lastUpdated']) ? trim($raw['lastUpdated']) : '';

                if ($lu !== '' && ($latestUpdated === null || strcmp($lu, $latestUpdated) > 0)) {
                    $latestUpdated = $lu;
                }

                if (count($out) >= $maxRecords) {
                    $truncated = true;
                    break 2;
                }
            }

            $url = HrHttpClient::parseNextLink($res['headers'], $parsed['host']);
        }

        return [
            'records' => $out,
            'latest_updated' => $latestUpdated,
            'truncated' => $truncated,
        ];
    }

    /**
     * Fetches Okta groups (id, name, member count) with Link header pagination (host === org host).
     *
     * @return array{records: array<int, array<string, string>>, truncated: bool}
     */
    public function fetchGroups(string $baseUrl, string $token, int $maxPages = 50, int $maxRecords = 10000): array
    {
        $parsed = HrIdentityRules::parseOktaUrl($baseUrl);
        $headers = $this->authHeaders($token);
        $url = $parsed['normalized'].'/api/v1/groups?limit=200&expand=stats';

        $out = [];
        $pages = 0;
        $truncated = false;

        while ($url !== null) {
            if ($pages >= $maxPages || count($out) >= $maxRecords) {
                $truncated = true;
                break;
            }

            $pages++;
            $res = $this->http->get($url, $headers);
            $batch = is_array($res['data']) ? $res['data'] : [];

            foreach ($batch as $raw) {
                if (! is_array($raw)) {
                    continue;
                }

                $projected = $this->projectGroup($raw);

                if ($projected !== null) {
                    $out[] = $projected;
                }

                if (count($out) >= $maxRecords) {
                    $truncated = true;
                    break 2;
                }
            }

            $url = HrHttpClient::parseNextLink($res['headers'], $parsed['host']);
        }

        return [
            'records' => $out,
            'truncated' => $truncated,
        ];
    }

    /** @return array<string, string> */
    private function authHeaders(string $token): array
    {
        if ($token === '') {
            throw new HrIdentityException('bad_credentials', 'Okta requires a read-only SSWS API token.');
        }

        return ['Authorization' => 'SSWS '.$token];
    }

    /**
     * @param  array<mixed>  $data
     * @return array<int, array<string, string>>
     */
    private function projectUsers(array $data): array
    {
        $out = [];

        foreach ($data as $raw) {
            if (is_array($raw) && ($u = $this->projectUser($raw)) !== null) {
                $out[] = $u;
            }
        }

        return $out;
    }

    /**
     * Strictly extracts ONLY id, status, displayName, department, title, lastLogin.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, string>|null
     */
    private function projectUser(array $raw): ?array
    {
        $id = trim((string) ($raw['id'] ?? ''));

        if ($id === '') {
            return null;
        }

        $profile = is_array($raw['profile'] ?? null) ? $raw['profile'] : [];

        return [
            'id' => TextExcerpt::clip($id, 128),
            'status' => TextExcerpt::clip((string) ($raw['status'] ?? ''), 64),
            'displayName' => TextExcerpt::clip((string) ($profile['displayName'] ?? ''), 200),
            'department' => TextExcerpt::clip((string) ($profile['department'] ?? ''), 191),
            'title' => TextExcerpt::clip((string) ($profile['title'] ?? ''), 191),
            'lastLogin' => TextExcerpt::clip((string) ($raw['lastLogin'] ?? ''), 64),
        ];
    }

    /**
     * @param  array<mixed>  $data
     * @return array<int, array<string, string>>
     */
    private function projectGroups(array $data): array
    {
        $out = [];

        foreach ($data as $raw) {
            if (is_array($raw) && ($g = $this->projectGroup($raw)) !== null) {
                $out[] = $g;
            }
        }

        return $out;
    }

    /**
     * Strictly extracts ONLY id, profile.name, and member count.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, string>|null
     */
    private function projectGroup(array $raw): ?array
    {
        $id = trim((string) ($raw['id'] ?? ''));

        if ($id === '') {
            return null;
        }

        $profile = is_array($raw['profile'] ?? null) ? $raw['profile'] : [];
        $count = $raw['_embedded']['stats']['usersCount'] ?? $raw['stats']['usersCount'] ?? $raw['member_count'] ?? '';

        return [
            'id' => TextExcerpt::clip($id, 128),
            'name' => TextExcerpt::clip((string) ($profile['name'] ?? $raw['name'] ?? ''), 200),
            'member_count' => is_scalar($count) && $count !== '' ? (string) ((int) $count) : '',
        ];
    }
}
