<?php

declare(strict_types=1);

namespace App\Domain\CatalogLineageGithub;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\Microsoft\TextExcerpt;

/**
 * Read-only GitHub REST API adapter (fixed https://api.github.com or validated GHES HTTPS URL).
 *
 * Indexes ONLY repository README excerpts (bounded), open/closed issues and pull requests
 * (title, state, author login, labels, dates, bounded body excerpt), and recent releases.
 * NEVER clones repositories or reads source code files.
 * Validates pagination `Link` header `next` URLs strictly against the configured API host.
 */
final class GitHubAdapter
{
    public function __construct(private readonly ClgHttpClient $http)
    {
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array<string, mixed>
     */
    public function test(array $conn, string $token): array
    {
        $api = $this->apiBase($conn);
        $res = $this->http->request(
            'GET',
            $api['base'].'/user/repos',
            $this->headers($token),
            null,
            ['per_page' => 5, 'sort' => 'updated'],
        );

        $repos = is_array($res['data'] ?? null) ? $res['data'] : [];

        return [
            'ok' => true,
            'status' => $res['status'],
            'repos_sampled' => count($repos),
            'sample' => array_slice(array_map(fn ($r) => [
                'full_name' => (string) ($r['full_name'] ?? ''),
                'private' => ! empty($r['private']) ? 'private' : 'public',
                'updated_at' => (string) ($r['updated_at'] ?? ''),
            ], $repos), 0, 3),
        ];
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array<int, array<string, mixed>>
     */
    public function discoverRepos(array $conn, string $token): array
    {
        $api = $this->apiBase($conn);
        $nextUrl = $api['base'].'/user/repos?per_page=50&sort=updated';
        $out = [];
        $pages = 0;

        while ($nextUrl !== null && $pages < 5) {
            $res = $this->http->request('GET', $nextUrl, $this->headers($token));
            $pages++;
            $items = is_array($res['data'] ?? null) ? $res['data'] : [];

            foreach ($items as $r) {
                if (! is_array($r) || empty($r['full_name'])) {
                    continue;
                }

                $out[] = [
                    'full_name' => (string) $r['full_name'],
                    'name' => (string) ($r['name'] ?? $r['full_name']),
                    'private' => ! empty($r['private']),
                    'default_branch' => (string) ($r['default_branch'] ?? 'main'),
                    'updated_at' => (string) ($r['updated_at'] ?? ''),
                    'description' => TextExcerpt::clip((string) ($r['description'] ?? ''), 240),
                ];
            }

            $linkHeader = $this->headerLine($res['headers'], 'link');
            $nextUrl = ClgHttpClient::parseNextLink($linkHeader, $api['host'], $api['port']);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $conn
     * @param  array<string, mixed>|null  $checkpoint
     * @return array{rows: array<int, array<string, string>>, checkpoint: ?array<string, mixed>, truncated: bool, notes: array<int, string>}
     */
    public function fetch(array $conn, string $token, ?array $checkpoint): array
    {
        $api = $this->apiBase($conn);
        $cfg = (array) ($conn['config_json'] ?? []);
        $maxRepos = (int) config('brain.clg_connectors.max_repos', 20);
        $repos = array_values(array_unique(array_filter(array_map('strval', (array) ($cfg['repos'] ?? [])))));

        if ($repos === []) {
            throw new ConnectorException('no_scope', 'Select at least one GitHub repository before syncing.', 422);
        }

        if (count($repos) > $maxRepos) {
            throw new ConnectorException('too_many_repos', 'At most '.$maxRepos.' repositories may be selected.', 422);
        }

        foreach ($repos as $repo) {
            if (! ClgRules::validateRepoFullName($repo)) {
                throw new ConnectorException('invalid_repo', 'Invalid repository name: '.$repo, 422);
            }
        }

        $maxPages = (int) config('brain.clg_connectors.max_pages', 50);
        $maxRecords = (int) config('brain.clg_connectors.max_records_per_sync', 10000);
        $excerptMax = (int) config('brain.clg_connectors.excerpt_chars', 4000);
        $repoWatermarks = is_array($checkpoint['repos'] ?? null) ? $checkpoint['repos'] : [];
        $newWatermarks = $repoWatermarks;

        $rows = [];
        $truncated = false;
        $notes = [];
        $connId = (string) $conn['id'];
        $account = $api['host'];

        $addRow = function (array $row) use (&$rows, &$truncated, &$notes, $maxRecords): bool {
            if (count($rows) >= $maxRecords && ! isset($rows[$row['_src_key']])) {
                $truncated = true;
                $notes[] = 'Stopped at the limit of '.number_format($maxRecords).' GitHub records.';

                return false;
            }

            $rows[$row['_src_key']] = $row;

            return true;
        };

        foreach ($repos as $repo) {
            if ($truncated) {
                break;
            }

            // 1. Repository README excerpt (bounded, never arbitrary code files)
            $readme = $this->fetchReadme($api['base'], $repo, $token, $excerptMax);

            if ($readme !== null) {
                if (! $addRow([
                    'kind' => 'readme',
                    'repo' => $repo,
                    'number' => '',
                    'title' => $repo.' README',
                    'state' => 'active',
                    'category' => 'github:readme',
                    'owner' => '',
                    'labels' => '',
                    'url' => $readme['url'],
                    'text' => $readme['text'],
                    'occurred_at' => '',
                    'subject_ref' => mb_substr($repo, 0, 191),
                    '_src_connection' => $connId,
                    '_src_key' => 'gh:readme:'.$repo,
                    '_src_account' => $account,
                ])) {
                    break;
                }
            }

            // 2. Open/closed issues and pull requests (incremental via `since` / `updated_at`)
            $since = isset($repoWatermarks[$repo]) && is_string($repoWatermarks[$repo]) ? $repoWatermarks[$repo] : null;
            $highestUpdated = $since;
            $query = ['state' => 'all', 'sort' => 'updated', 'direction' => 'desc', 'per_page' => 100];

            if ($since !== null && $since !== '') {
                $query['since'] = $since;
            }

            $nextUrl = $api['base'].'/repos/'.$repo.'/issues?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            $pages = 0;

            while ($nextUrl !== null && $pages < $maxPages && ! $truncated) {
                $res = $this->http->request('GET', $nextUrl, $this->headers($token));
                $pages++;
                $items = is_array($res['data'] ?? null) ? $res['data'] : [];

                if ($items === []) {
                    break;
                }

                foreach ($items as $item) {
                    if (! is_array($item) || ! isset($item['number'])) {
                        continue;
                    }

                    $isPr = isset($item['pull_request']);
                    $kind = $isPr ? 'pull_request' : 'issue';
                    $num = (int) $item['number'];
                    $updatedIso = is_string($item['updated_at'] ?? null) ? $item['updated_at'] : '';

                    if ($updatedIso !== '' && ($highestUpdated === null || strcmp($updatedIso, $highestUpdated) > 0)) {
                        $highestUpdated = $updatedIso;
                    }

                    $labels = [];
                    foreach ((array) ($item['labels'] ?? []) as $lbl) {
                        if (is_array($lbl) && ! empty($lbl['name'])) {
                            $labels[] = (string) $lbl['name'];
                        } elseif (is_string($lbl)) {
                            $labels[] = $lbl;
                        }
                    }

                    $author = (string) ($item['user']['login'] ?? '');
                    $title = (string) ($item['title'] ?? '');
                    $body = TextExcerpt::clip((string) ($item['body'] ?? ''), $excerptMax);
                    $text = TextExcerpt::clip(trim($title."\n".$body), $excerptMax);

                    if (! $addRow([
                        'kind' => $kind,
                        'repo' => $repo,
                        'number' => (string) $num,
                        'title' => mb_substr($title, 0, 255),
                        'state' => (string) ($item['state'] ?? 'open'),
                        'category' => 'github:'.$kind,
                        'owner' => mb_substr($author, 0, 191),
                        'labels' => implode(', ', $labels),
                        'url' => (string) ($item['html_url'] ?? ''),
                        'text' => $text,
                        'occurred_at' => $this->toMysqlDate($updatedIso !== '' ? $updatedIso : ($item['created_at'] ?? null)),
                        'subject_ref' => mb_substr($repo.'#'.$num, 0, 191),
                        '_src_connection' => $connId,
                        '_src_key' => 'gh:'.$kind.':'.$repo.'#'.$num,
                        '_src_account' => $account,
                    ])) {
                        break 2;
                    }
                }

                $linkHeader = $this->headerLine($res['headers'], 'link');
                $nextUrl = ClgHttpClient::parseNextLink($linkHeader, $api['host'], $api['port']);
            }

            if ($highestUpdated !== null) {
                $newWatermarks[$repo] = $highestUpdated;
            }

            // 3. Recent releases (first page, bounded)
            if (! $truncated) {
                try {
                    $relRes = $this->http->request(
                        'GET',
                        $api['base'].'/repos/'.$repo.'/releases',
                        $this->headers($token),
                        null,
                        ['per_page' => 30],
                    );
                    $releases = is_array($relRes['data'] ?? null) ? $relRes['data'] : [];

                    foreach ($releases as $rel) {
                        if (! is_array($rel) || empty($rel['tag_name'])) {
                            continue;
                        }

                        $tag = (string) $rel['tag_name'];
                        $relId = (string) ($rel['id'] ?? $tag);
                        $relTitle = (string) ($rel['name'] ?? $tag);
                        $author = (string) ($rel['author']['login'] ?? '');
                        $body = TextExcerpt::clip((string) ($rel['body'] ?? ''), $excerptMax);

                        if (! $addRow([
                            'kind' => 'release',
                            'repo' => $repo,
                            'number' => $tag,
                            'title' => mb_substr($relTitle, 0, 255),
                            'state' => ! empty($rel['prerelease']) ? 'prerelease' : (! empty($rel['draft']) ? 'draft' : 'published'),
                            'category' => 'github:release',
                            'owner' => mb_substr($author, 0, 191),
                            'labels' => '',
                            'url' => (string) ($rel['html_url'] ?? ''),
                            'text' => TextExcerpt::clip(trim($relTitle.' ('.$tag.")\n".$body), $excerptMax),
                            'occurred_at' => $this->toMysqlDate($rel['published_at'] ?? $rel['created_at'] ?? null),
                            'subject_ref' => mb_substr($repo.'@'.$tag, 0, 191),
                            '_src_connection' => $connId,
                            '_src_key' => 'gh:release:'.$repo.':'.$relId,
                            '_src_account' => $account,
                        ])) {
                            break;
                        }
                    }
                } catch (ConnectorException $e) {
                    if ($e->errorCode !== 'clg_not_found') {
                        throw $e;
                    }
                }
            }
        }

        return [
            'rows' => array_values($rows),
            'checkpoint' => $truncated ? $checkpoint : ['repos' => $newWatermarks],
            'truncated' => $truncated,
            'notes' => $notes,
        ];
    }

    /** @return array{url: string, text: string}|null */
    private function fetchReadme(string $apiBase, string $repo, string $token, int $excerptMax): ?array
    {
        try {
            $res = $this->http->request('GET', $apiBase.'/repos/'.$repo.'/readme', $this->headers($token));
        } catch (ConnectorException $e) {
            if ($e->errorCode === 'clg_not_found') {
                return null;
            }

            throw $e;
        }

        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        $raw = (string) ($data['content'] ?? '');

        if (($data['encoding'] ?? '') === 'base64' && $raw !== '') {
            $decoded = base64_decode(str_replace(["\r", "\n"], '', $raw), true);
            if ($decoded !== false) {
                $raw = $decoded;
            }
        }

        $clipped = TextExcerpt::clip($raw, $excerptMax);

        if ($clipped === '') {
            return null;
        }

        return [
            'url' => (string) ($data['html_url'] ?? ''),
            'text' => $clipped,
        ];
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array{base: string, host: string, port: int}
     */
    private function apiBase(array $conn): array
    {
        $raw = trim((string) ($conn['base_url'] ?? ''));
        $url = $raw === '' ? ClgRules::GITHUB_DEFAULT_URL : $raw;

        if (($err = ClgRules::validateGitHubUrl($url)) !== null) {
            throw new ConnectorException('clg_bad_url', $err);
        }

        $p = ClgRules::parseHttpsUrl($url);

        if (is_string($p)) {
            throw new ConnectorException('clg_bad_url', $p);
        }

        $path = $p['path'];

        if ($p['host'] !== 'api.github.com' && $path === '') {
            $path = '/api/v3';
        }

        return [
            'base' => 'https://'.$p['host'].($p['port'] !== 443 ? ':'.$p['port'] : '').$path,
            'host' => $p['host'],
            'port' => $p['port'],
        ];
    }

    /** @return array<string, string> */
    private function headers(string $token): array
    {
        return [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
        ];
    }

    /** @param array<string, array<int, string>> $headers */
    private function headerLine(array $headers, string $name): ?string
    {
        $norm = array_change_key_case($headers, CASE_LOWER);
        $vals = $norm[strtolower($name)] ?? null;

        return is_array($vals) && $vals !== [] ? implode(', ', $vals) : null;
    }

    private function toMysqlDate(mixed $iso): string
    {
        if (! is_string($iso) || trim($iso) === '') {
            return '';
        }

        $ts = strtotime($iso);

        return $ts !== false ? gmdate('Y-m-d H:i:s', $ts) : '';
    }
}
