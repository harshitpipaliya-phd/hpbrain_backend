<?php

declare(strict_types=1);

namespace App\Domain\AnalyticsConnectors;

use App\Domain\DatabaseConnector\ConnectorException;

/**
 * Read-only, METADATA-ONLY Tableau Server / Tableau Cloud REST API client.
 *
 * Security & privacy invariants:
 * - Server URL must be HTTPS (validated by AnalyticsRules::parseTableauServerUrl).
 * - Every HTTP call runs through AnalyticsHttpClient with `pinWithNetworkGuard: true`,
 *   enforcing NetworkGuard::assertAllowed() + CURLOPT_RESOLVE IP pinning.
 * - Authenticates via Personal Access Token (`token_name` + sealed `token_secret`) at
 *   `/api/{version}/auth/signin`, and signs out in `finally`.
 * - Ingests METADATA ONLY (sites, projects, workbooks, views, data sources with owners and
 *   `updatedAt`). Never downloads workbooks, CSVs, or underlying view data.
 */
final class TableauClient
{
    public function __construct(private readonly AnalyticsHttpClient $http)
    {
    }

    public function http(): AnalyticsHttpClient
    {
        return $this->http;
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array{ok: bool, status: int|null, site_id: string, site_content_url: string, project_count: int, sample: array<int, array<string, mixed>>}
     */
    public function test(array $conn, string $tokenSecret): array
    {
        $session = $this->signIn($conn, $tokenSecret);

        try {
            $res = $this->apiGet($session, '/sites/'.rawurlencode($session['site_id']).'/projects?pageSize=20&pageNumber=1');
            $projects = (array) ($res['json']['projects']['project'] ?? []);

            $sample = [];
            foreach (array_slice($projects, 0, 5) as $p) {
                $sample[] = [
                    'id' => (string) ($p['id'] ?? ''),
                    'name' => (string) ($p['name'] ?? ''),
                    'updated_at' => (string) ($p['updatedAt'] ?? ''),
                ];
            }

            return [
                'ok' => true,
                'status' => $res['status'],
                'site_id' => $session['site_id'],
                'site_content_url' => $session['site_content_url'],
                'project_count' => count($projects),
                'sample' => $sample,
            ];
        } finally {
            $this->signOut($session);
        }
    }

    /**
     * Discover Tableau site metadata summary (projects, workbooks, views, data sources).
     *
     * @param  array<string, mixed>  $conn
     * @return array{site_id: string, site_content_url: string, projects: array<int, array<string, mixed>>, workbooks: array<int, array<string, mixed>>, views: array<int, array<string, mixed>>, datasources: array<int, array<string, mixed>>}
     */
    public function discover(array $conn, string $tokenSecret): array
    {
        $session = $this->signIn($conn, $tokenSecret);

        try {
            $siteId = $session['site_id'];
            $projectsRes = $this->apiGet($session, '/sites/'.rawurlencode($siteId).'/projects?pageSize=100&pageNumber=1');
            $workbooksRes = $this->apiGet($session, '/sites/'.rawurlencode($siteId).'/workbooks?pageSize=50&pageNumber=1');
            $viewsRes = $this->apiGet($session, '/sites/'.rawurlencode($siteId).'/views?pageSize=50&pageNumber=1');
            $dsRes = $this->apiGet($session, '/sites/'.rawurlencode($siteId).'/datasources?pageSize=50&pageNumber=1');

            return [
                'site_id' => $siteId,
                'site_content_url' => $session['site_content_url'],
                'projects' => array_map(static fn ($p) => [
                    'id' => (string) ($p['id'] ?? ''),
                    'name' => (string) ($p['name'] ?? ''),
                    'updated_at' => (string) ($p['updatedAt'] ?? ''),
                ], (array) ($projectsRes['json']['projects']['project'] ?? [])),
                'workbooks' => array_map(static fn ($w) => [
                    'id' => (string) ($w['id'] ?? ''),
                    'name' => (string) ($w['name'] ?? ''),
                    'project' => (string) ($w['project']['name'] ?? ''),
                    'owner' => (string) ($w['owner']['name'] ?? $w['owner']['id'] ?? ''),
                    'updated_at' => (string) ($w['updatedAt'] ?? ''),
                ], (array) ($workbooksRes['json']['workbooks']['workbook'] ?? [])),
                'views' => array_map(static fn ($v) => [
                    'id' => (string) ($v['id'] ?? ''),
                    'name' => (string) ($v['name'] ?? ''),
                    'workbook' => (string) ($v['workbook']['name'] ?? ''),
                    'owner' => (string) ($v['owner']['name'] ?? $v['owner']['id'] ?? ''),
                    'updated_at' => (string) ($v['updatedAt'] ?? ''),
                ], (array) ($viewsRes['json']['views']['view'] ?? [])),
                'datasources' => array_map(static fn ($d) => [
                    'id' => (string) ($d['id'] ?? ''),
                    'name' => (string) ($d['name'] ?? ''),
                    'type' => (string) ($d['type'] ?? ''),
                    'owner' => (string) ($d['owner']['name'] ?? $d['owner']['id'] ?? ''),
                    'updated_at' => (string) ($d['updatedAt'] ?? ''),
                ], (array) ($dsRes['json']['datasources']['datasource'] ?? [])),
            ];
        } finally {
            $this->signOut($session);
        }
    }

    /**
     * Collect METADATA ONLY (site, projects, workbooks, views, datasources) with pagination caps.
     *
     * @param  array<string, mixed>  $conn
     * @return array{items: array<int, array<string, mixed>>, truncated: bool}
     */
    public function collectMetadata(array $conn, string $tokenSecret): array
    {
        $session = $this->signIn($conn, $tokenSecret);
        $maxPages = (int) config('brain.analytics.tableau_max_pages', 20);
        $pageSize = 100;
        $truncated = false;

        try {
            $siteId = $session['site_id'];
            $items = [];

            // Site record
            $siteRes = $this->apiGet($session, '/sites/'.rawurlencode($siteId));
            $site = (array) ($siteRes['json']['site'] ?? []);
            $siteName = (string) ($site['name'] ?? ($session['site_content_url'] ?: 'Default'));

            $items[] = [
                'kind' => 'site',
                'id' => $siteId,
                'name' => $siteName,
                'parent' => '',
                'owner' => '',
                'state' => (string) ($site['state'] ?? 'Active'),
                'updated_at' => '',
                'web_url' => $session['base_url'],
                'metadata' => ['content_url' => (string) ($site['contentUrl'] ?? $session['site_content_url'])],
            ];

            $collections = [
                ['kind' => 'project', 'path' => 'projects', 'root' => 'projects', 'item' => 'project'],
                ['kind' => 'workbook', 'path' => 'workbooks', 'root' => 'workbooks', 'item' => 'workbook'],
                ['kind' => 'view', 'path' => 'views', 'root' => 'views', 'item' => 'view'],
                ['kind' => 'datasource', 'path' => 'datasources', 'root' => 'datasources', 'item' => 'datasource'],
            ];

            foreach ($collections as $col) {
                $page = 1;
                while ($page <= $maxPages) {
                    $res = $this->apiGet(
                        $session,
                        '/sites/'.rawurlencode($siteId).'/'.$col['path'].'?pageSize='.$pageSize.'&pageNumber='.$page,
                    );
                    $json = is_array($res['json']) ? $res['json'] : [];
                    $list = (array) ($json[$col['root']][$col['item']] ?? []);

                    foreach ($list as $entry) {
                        if (! is_array($entry)) {
                            continue;
                        }
                        $id = (string) ($entry['id'] ?? '');
                        if ($id === '') {
                            continue;
                        }
                        $parent = (string) ($entry['project']['name'] ?? $entry['workbook']['name'] ?? $siteName);
                        $owner = (string) ($entry['owner']['name'] ?? $entry['owner']['fullName'] ?? $entry['owner']['id'] ?? '');

                        $items[] = [
                            'kind' => $col['kind'],
                            'id' => $id,
                            'name' => (string) ($entry['name'] ?? $id),
                            'parent' => $parent,
                            'owner' => $owner,
                            'state' => isset($entry['isCertified']) ? ((bool) $entry['isCertified'] ? 'Certified' : 'Uncertified') : 'Active',
                            'updated_at' => (string) ($entry['updatedAt'] ?? $entry['createdAt'] ?? ''),
                            'web_url' => (string) ($entry['webpageUrl'] ?? ''),
                            'metadata' => array_filter([
                                'site_id' => $siteId,
                                'content_url' => $entry['contentUrl'] ?? $entry['viewUrlName'] ?? null,
                                'type' => $entry['type'] ?? null,
                                'project_id' => $entry['project']['id'] ?? null,
                            ], static fn ($v) => $v !== null && $v !== ''),
                        ];
                    }

                    $total = (int) ($json['pagination']['totalAvailable'] ?? count($list));
                    if (count($list) < $pageSize || ($page * $pageSize) >= $total) {
                        break;
                    }
                    if ($page === $maxPages) {
                        $truncated = true;
                    }
                    $page++;
                }
            }

            return ['items' => $items, 'truncated' => $truncated];
        } finally {
            $this->signOut($session);
        }
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array{base_url: string, version: string, token: string, site_id: string, site_content_url: string}
     */
    private function signIn(array $conn, string $tokenSecret): array
    {
        $baseUrl = AnalyticsRules::normaliseTableauUrl((string) ($conn['account_or_url'] ?? ''));
        $parsed = AnalyticsRules::parseTableauServerUrl($baseUrl);

        if (is_string($parsed)) {
            throw new ConnectorException('invalid_url', $parsed);
        }

        $cfg = (array) ($conn['config_json'] ?? []);
        $tokenName = trim((string) ($cfg['token_name'] ?? ''));
        $siteContentUrl = trim((string) ($cfg['site_content_url'] ?? ''));
        $version = trim((string) ($cfg['api_version'] ?? config('brain.analytics.tableau_api_version', '3.22')));

        if ($tokenName === '') {
            throw new ConnectorException('invalid_credentials', 'Tableau Personal Access Token name is required.');
        }

        if (! AnalyticsRules::validTableauApiVersion($version)) {
            throw new ConnectorException('invalid_config', 'Tableau API version must look like 3.22.');
        }

        $signInUrl = $baseUrl.'/api/'.$version.'/auth/signin';
        $payload = [
            'credentials' => [
                'personalAccessTokenName' => $tokenName,
                'personalAccessTokenSecret' => $tokenSecret,
                'site' => ['contentUrl' => $siteContentUrl],
            ],
        ];

        $res = $this->http->request(
            'POST',
            $signInUrl,
            ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            $payload,
            true, // NetworkGuard + CURLOPT_RESOLVE IP pinning
        );

        $creds = (array) ($res['json']['credentials'] ?? []);
        $authToken = trim((string) ($creds['token'] ?? ''));
        $siteId = trim((string) ($creds['site']['id'] ?? ''));

        if ($authToken === '' || $siteId === '') {
            throw new ConnectorException('auth_failed', 'Tableau sign-in did not return a session token and site id.', 502);
        }

        return [
            'base_url' => $baseUrl,
            'version' => $version,
            'token' => $authToken,
            'site_id' => $siteId,
            'site_content_url' => (string) ($creds['site']['contentUrl'] ?? $siteContentUrl),
        ];
    }

    /**
     * @param  array{base_url: string, version: string, token: string, site_id: string, site_content_url: string}  $session
     * @return array{status: int, body: string, json: mixed}
     */
    private function apiGet(array $session, string $path): array
    {
        $url = $session['base_url'].'/api/'.$session['version'].'/'.ltrim($path, '/');

        return $this->http->request(
            'GET',
            $url,
            ['Accept' => 'application/json', 'X-Tableau-Auth' => $session['token']],
            null,
            true, // NetworkGuard + CURLOPT_RESOLVE IP pinning
        );
    }

    /**
     * @param  array{base_url: string, version: string, token: string, site_id: string, site_content_url: string}  $session
     */
    private function signOut(array $session): void
    {
        try {
            $url = $session['base_url'].'/api/'.$session['version'].'/auth/signout';
            $this->http->request(
                'POST',
                $url,
                ['Accept' => 'application/json', 'X-Tableau-Auth' => $session['token']],
                null,
                true,
                10,
                false,
            );
        } catch (\Throwable) {
            // Best-effort signout only.
        }
    }
}
