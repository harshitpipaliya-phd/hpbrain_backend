<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\ExternalIntelligence\ExternalIntelHttpClient;
use App\Domain\ExternalIntelligence\ExternalIntelRules;
use App\Domain\ExternalIntelligence\WorldBankIndicators;
use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;

/**
 * Ingestion adapter for Group 8 External Intelligence Connectors:
 * 'gsearch' ('external_search'), 'gnews' ('external_news'), 'worldbank',
 * 'datagovin', 'mca' (MCA Company Master Data via data.gov.in), 'rbi', 'sebi'.
 *
 * All outbound requests go through ExternalIntelHttpClient against fixed hosts,
 * respect ETag/If-Modified-Since caching, send User-Agent 'EnterpriseBrain/1.0',
 * cap items per run at 200, and deduplicate by URL hash ('ext:<sha256(url)>').
 */
final class ExternalIntelligenceSource implements DataSource
{
    /** @var array<string, array{etag?: string, last_modified?: string}> */
    public array $etagCache = [];

    public string $quotaDate;

    public int $quotaUsed = 0;

    public bool $truncated = false;

    public bool $quotaReached = false;

    public int $notModifiedCount = 0;

    /** @var array<int, string> */
    public array $notes = [];

    /** @param array<string, mixed> $conn */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $service,
        private readonly array $conn,
        private readonly ExternalIntelHttpClient $http,
        private readonly ?string $apiKey = null,
    ) {
        $today = gmdate('Y-m-d');
        $storedDate = (string) ($conn['daily_quota_date'] ?? '');
        $this->quotaDate = $today;
        $this->quotaUsed = $storedDate === $today ? max(0, (int) ($conn['daily_quota_used'] ?? 0)) : 0;
        $this->etagCache = is_array($conn['etag_cache_json'] ?? null) ? $conn['etag_cache_json'] : [];
    }

    public static function sourceKey(string $service, string $connectionId): string
    {
        return 'ext:'.$service.':'.$connectionId;
    }

    public static function datasetName(string $service, string $connectionId): string
    {
        return 'ext_'.$service.'_'.$connectionId;
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        $rows = $this->collect();

        return new IngestionBatch(
            tenantId: $this->tenantId,
            sourceKey: self::sourceKey($this->service, (string) $this->conn['id']),
            sourceType: ExternalIntelRules::sourceType($this->service),
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: array_values($rows),
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: 'ext:'.$this->service.':'.(string) $this->conn['id'],
        );
    }

    /** @return array<int, array<string, mixed>> */
    private function collect(): array
    {
        $maxItems = max(1, (int) config('brain.external_intel.max_items_per_sync', ExternalIntelRules::MAX_ITEMS_PER_SYNC));
        $cfg = (array) ($this->conn['config_json'] ?? []);
        $rows = [];
        $seen = [];

        match ($this->service) {
            'gsearch' => $this->collectGoogleSearch($cfg, $maxItems, $rows, $seen),
            'gnews' => $this->collectGoogleNews($cfg, $maxItems, $rows, $seen),
            'worldbank' => $this->collectWorldBank($cfg, $maxItems, $rows, $seen),
            'datagovin' => $this->collectDataGovIn($cfg, $maxItems, $rows, $seen, false),
            'mca' => $this->collectDataGovIn($cfg, $maxItems, $rows, $seen, true),
            'rbi' => $this->collectRssFeeds('rbi', ExternalIntelRules::rbiFeeds(), 'rbi.org.in', 'RBI', $cfg, $maxItems, $rows, $seen),
            'sebi' => $this->collectRssFeeds('sebi', ExternalIntelRules::sebiFeeds(), 'sebi.gov.in', 'SEBI', $cfg, $maxItems, $rows, $seen),
            default => throw new ConnectorException('unknown_service', 'Unsupported service.', 404),
        };

        if ($this->notModifiedCount > 0) {
            $this->notes[] = $this->notModifiedCount.' source request(s) returned 304 Not Modified (ETag/Last-Modified cache hit).';
        }

        if ($this->truncated) {
            $this->notes[] = 'Stopped at the per-run cap of '.$maxItems.' items.';
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, bool>  $seen
     */
    private function collectGoogleSearch(array $cfg, int $maxItems, array &$rows, array &$seen): void
    {
        $cx = trim((string) ($cfg['cx'] ?? ''));
        $topics = ExternalIntelRules::normalizeTopics($cfg['topics'] ?? []);
        $key = (string) ($this->apiKey ?? '');

        if ($key === '' || ! ExternalIntelRules::validateCxId($cx)) {
            throw new ConnectorException('not_configured', 'Google Search requires an API key and Search Engine ID (cx).', 422);
        }

        if ($topics === []) {
            throw new ConnectorException('no_topics', 'Add at least one watch topic before syncing.', 422);
        }

        $cap = max(1, (int) config('brain.external_intel.gsearch_daily_cap', 100));

        foreach ($topics as $topic) {
            if (count($rows) >= $maxItems) {
                $this->truncated = true;
                break;
            }

            if ($this->quotaUsed >= $cap) {
                $this->quotaReached = true;
                $this->notes[] = 'Daily Google Search query cap ('.$cap.') reached; remaining topics skipped.';
                break;
            }

            $cacheKey = 'gsearch:'.hash('sha256', $cx.'|'.$topic);
            $this->quotaUsed++;

            $res = $this->http->get(
                'https://www.googleapis.com/customsearch/v1',
                'www.googleapis.com',
                false,
                ['key' => $key, 'cx' => $cx, 'q' => $topic, 'num' => 10],
                $this->etagCache[$cacheKey] ?? null,
            );

            $this->rememberCache($cacheKey, $res);

            if ($res['not_modified']) {
                $this->notModifiedCount++;
                continue;
            }

            $items = is_array($res['json']['items'] ?? null) ? $res['json']['items'] : [];

            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $url = ExternalIntelRules::validateCanonicalHttpsUrl((string) ($item['link'] ?? ''));
                $title = (string) ($item['title'] ?? '');

                if ($url === null || trim($title) === '') {
                    continue;
                }

                $meta = is_array($item['pagemap']['metatags'][0] ?? null) ? $item['pagemap']['metatags'][0] : [];
                $rawDate = (string) ($meta['article:published_time'] ?? $meta['og:updated_time'] ?? '');
                $sourceName = trim((string) ($item['displayLink'] ?? 'Google Search')) ?: 'Google Search';

                $normalized = ExternalIntelRules::normalizeItem(
                    title: $title,
                    summaryHtml: (string) ($item['snippet'] ?? ''),
                    sourceName: $sourceName,
                    canonicalUrl: $url,
                    publishedAt: ExternalIntelRules::normalizeDate($rawDate),
                    topic: $topic,
                );

                if (! $this->pushItem($normalized, $maxItems, $rows, $seen)) {
                    break 2;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, bool>  $seen
     */
    private function collectGoogleNews(array $cfg, int $maxItems, array &$rows, array &$seen): void
    {
        $topics = ExternalIntelRules::normalizeTopics($cfg['topics'] ?? []);

        if ($topics === []) {
            throw new ConnectorException('no_topics', 'Add at least one watch topic before syncing.', 422);
        }

        $hl = preg_match('/^[A-Za-z-]{2,12}$/', (string) ($cfg['hl'] ?? '')) === 1 ? (string) $cfg['hl'] : 'en-IN';
        $gl = preg_match('/^[A-Z]{2}$/', (string) ($cfg['gl'] ?? '')) === 1 ? (string) $cfg['gl'] : 'IN';
        $ceid = $gl.':'.explode('-', $hl)[0];

        foreach ($topics as $topic) {
            if (count($rows) >= $maxItems) {
                $this->truncated = true;
                break;
            }

            $cacheKey = 'gnews:'.hash('sha256', $hl.'|'.$gl.'|'.$topic);
            $res = $this->http->get(
                'https://news.google.com/rss/search',
                'news.google.com',
                false,
                ['q' => $topic, 'hl' => $hl, 'gl' => $gl, 'ceid' => $ceid],
                $this->etagCache[$cacheKey] ?? null,
                'application/rss+xml, application/xml, text/xml',
                false,
            );

            $this->rememberCache($cacheKey, $res);

            if ($res['not_modified']) {
                $this->notModifiedCount++;
                continue;
            }

            $parsed = ExternalIntelRules::parseRssSafely($res['body'], 'Google News', $topic, $maxItems);

            foreach ($parsed as $item) {
                if (! $this->pushItem($item, $maxItems, $rows, $seen)) {
                    break 2;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, bool>  $seen
     */
    private function collectWorldBank(array $cfg, int $maxItems, array &$rows, array &$seen): void
    {
        $indicators = array_values(array_filter(array_map('strval', (array) ($cfg['indicators'] ?? [])), fn ($c) => ExternalIntelRules::validateIndicatorCode($c)));
        $countries = array_values(array_filter(array_map('strval', (array) ($cfg['countries'] ?? [])), fn ($c) => ExternalIntelRules::validateCountryCode($c)));

        if ($indicators === []) {
            throw new ConnectorException('no_scope', 'Select at least one World Bank indicator before syncing.', 422);
        }

        if ($countries === []) {
            $countries = ['IND'];
        }

        $countryParam = implode(';', array_slice($countries, 0, 20));
        $perPage = max(1, min(100, (int) ($cfg['per_page'] ?? 50)));
        $latestYears = max(1, min(20, (int) ($cfg['latest_years'] ?? 5)));
        $maxPages = max(1, min(5, (int) ($cfg['max_pages'] ?? 2)));

        foreach (array_slice($indicators, 0, 20) as $indicator) {
            $meta = WorldBankIndicators::find($indicator);

            for ($page = 1; $page <= $maxPages; $page++) {
                if (count($rows) >= $maxItems) {
                    $this->truncated = true;
                    break 2;
                }

                $url = 'https://api.worldbank.org/v2/country/'.$countryParam.'/indicator/'.$indicator;
                $cacheKey = 'wb:'.hash('sha256', $url.'|'.$perPage.'|'.$page.'|'.$latestYears);

                $res = $this->http->get(
                    $url,
                    'api.worldbank.org',
                    false,
                    ['format' => 'json', 'per_page' => $perPage, 'page' => $page, 'mrv' => $latestYears],
                    $this->etagCache[$cacheKey] ?? null,
                );

                $this->rememberCache($cacheKey, $res);

                if ($res['not_modified']) {
                    $this->notModifiedCount++;
                    break;
                }

                $payload = $res['json'];

                if (! is_array($payload) || ! isset($payload[1]) || ! is_array($payload[1])) {
                    break;
                }

                $totalPages = (int) ($payload[0]['pages'] ?? 1);

                foreach ($payload[1] as $point) {
                    if (! is_array($point)) {
                        continue;
                    }

                    $countryName = (string) ($point['country']['value'] ?? '');
                    $countryIso = (string) ($point['countryiso3code'] ?? ($point['country']['id'] ?? ''));
                    $year = trim((string) ($point['date'] ?? ''));
                    $val = $point['value'] ?? null;

                    if ($countryName === '' || $year === '' || $val === null || ! is_numeric($val)) {
                        continue;
                    }

                    $indName = (string) ($point['indicator']['value'] ?? ($meta['name'] ?? $indicator));
                    $unit = (string) ($meta['unit'] ?? '');
                    $numVal = (float) $val;
                    $canonical = 'https://data.worldbank.org/indicator/'.rawurlencode($indicator)
                        .'?locations='.rawurlencode($countryIso !== '' ? $countryIso : $countryName)
                        .'&year='.rawurlencode($year);
                    $validUrl = ExternalIntelRules::validateCanonicalHttpsUrl($canonical);

                    if ($validUrl === null) {
                        continue;
                    }

                    $published = preg_match('/^\d{4}$/', $year) === 1 ? $year.'-01-01 00:00:00' : '';
                    $title = $countryName.' — '.$indName.' ('.$year.'): '.number_format($numVal, 2, '.', '');
                    $summary = 'Indicator '.$indicator.' for '.$countryName.' in '.$year.': '.$numVal.($unit !== '' ? ' '.$unit : '').'.';

                    $item = ExternalIntelRules::normalizeItem(
                        title: $title,
                        summaryHtml: $summary,
                        sourceName: 'World Bank',
                        canonicalUrl: $validUrl,
                        publishedAt: $published,
                        topic: $indicator,
                        metricValue: $numVal,
                        metricUnit: $unit !== '' ? $unit : null,
                    );

                    if (! $this->pushItem($item, $maxItems, $rows, $seen)) {
                        break 3;
                    }
                }

                if ($page >= $totalPages) {
                    break;
                }
            }
        }
    }

    /**
     * Shared collector for data.gov.in Open Government Data API AND MCA Company Master Data (via data.gov.in).
     *
     * @param  array<string, mixed>  $cfg
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, bool>  $seen
     */
    private function collectDataGovIn(array $cfg, int $maxItems, array &$rows, array &$seen, bool $isMca): void
    {
        $resourceId = trim((string) ($cfg['resource_id'] ?? ''));
        $key = (string) ($this->apiKey ?? '');

        if ($key === '' || ! ExternalIntelRules::validateResourceId($resourceId)) {
            throw new ConnectorException('not_configured', 'A data.gov.in API key and valid resource ID are required.', 422);
        }

        $filters = is_array($cfg['filters'] ?? null) ? $cfg['filters'] : [];
        $topics = ExternalIntelRules::normalizeTopics($cfg['topics'] ?? []);
        $limit = max(1, min(100, (int) ($cfg['limit'] ?? 50)));
        $maxPages = max(1, min(5, (int) ($cfg['max_pages'] ?? 4)));
        $sourceLabel = $isMca ? 'MCA Company Master Data (via data.gov.in)' : 'data.gov.in';
        $url = 'https://api.data.gov.in/resource/'.$resourceId;

        for ($page = 0; $page < $maxPages; $page++) {
            if (count($rows) >= $maxItems) {
                $this->truncated = true;
                break;
            }

            $offset = $page * $limit;
            $query = ['api-key' => $key, 'format' => 'json', 'limit' => $limit, 'offset' => $offset];

            foreach ($filters as $fk => $fv) {
                if (is_string($fk) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $fk) === 1 && is_scalar($fv) && trim((string) $fv) !== '') {
                    $query['filters['.$fk.']'] = trim((string) $fv);
                }
            }

            $cacheKey = ($isMca ? 'mca:' : 'dgi:').hash('sha256', $resourceId.'|'.$offset.'|'.$limit.'|'.json_encode($filters));
            $res = $this->http->get(
                $url,
                'api.data.gov.in',
                false,
                $query,
                $this->etagCache[$cacheKey] ?? null,
            );

            $this->rememberCache($cacheKey, $res);

            if ($res['not_modified']) {
                $this->notModifiedCount++;
                break;
            }

            $records = is_array($res['json']['records'] ?? null) ? $res['json']['records'] : [];

            if ($records === []) {
                break;
            }

            $topicTag = $topics[0] ?? ($isMca ? 'MCA Company Master Data' : $resourceId);

            foreach ($records as $rec) {
                if (! is_array($rec)) {
                    continue;
                }

                if ($topics !== [] && ! $this->recordMatchesTopics($rec, $topics)) {
                    continue;
                }

                $item = $isMca
                    ? $this->mapMcaRecord($rec, $resourceId, $sourceLabel, $topicTag)
                    : $this->mapDataGovRecord($rec, $resourceId, $sourceLabel, $topicTag);

                if ($item === null) {
                    continue;
                }

                if (! $this->pushItem($item, $maxItems, $rows, $seen)) {
                    break 2;
                }
            }

            if (count($records) < $limit) {
                break;
            }
        }
    }

    /**
     * @param  array<string, array{key: string, label: string, url: string}>  $allowedFeeds
     * @param  array<string, mixed>  $cfg
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, bool>  $seen
     */
    private function collectRssFeeds(
        string $service,
        array $allowedFeeds,
        string $allowedDomain,
        string $sourceName,
        array $cfg,
        int $maxItems,
        array &$rows,
        array &$seen,
    ): void {
        $selectedKeys = array_values(array_filter(array_map('strval', (array) ($cfg['feeds'] ?? [])), fn ($k) => isset($allowedFeeds[$k])));

        if ($selectedKeys === []) {
            $first = array_key_first($allowedFeeds);
            if ($first !== null) {
                $selectedKeys = [$first];
            }
        }

        if ($selectedKeys === []) {
            throw new ConnectorException('no_feeds', 'No official RSS feeds are configured for '.$sourceName.'.', 422);
        }

        $topics = ExternalIntelRules::normalizeTopics($cfg['topics'] ?? []);

        foreach ($selectedKeys as $feedKey) {
            if (count($rows) >= $maxItems) {
                $this->truncated = true;
                break;
            }

            $feed = $allowedFeeds[$feedKey];
            $cacheKey = $service.':'.$feedKey;

            $res = $this->http->get(
                $feed['url'],
                $allowedDomain,
                true,
                [],
                $this->etagCache[$cacheKey] ?? null,
                'application/rss+xml, application/xml, text/xml',
                false,
            );

            $this->rememberCache($cacheKey, $res);

            if ($res['not_modified']) {
                $this->notModifiedCount++;
                continue;
            }

            $parsed = ExternalIntelRules::parseRssSafely($res['body'], $sourceName, $feed['label'], $maxItems);

            foreach ($parsed as $item) {
                $matchedTopic = $this->matchingTopic($item['title'].' '.$item['summary_excerpt'], $topics);

                if ($topics !== [] && $matchedTopic === null) {
                    continue;
                }

                if ($matchedTopic !== null) {
                    $item['topic'] = $matchedTopic;
                }

                if (! $this->pushItem($item, $maxItems, $rows, $seen)) {
                    break 2;
                }
            }
        }
    }

    /** @param array<string, mixed> $rec @return array<string, mixed>|null */
    private function mapDataGovRecord(array $rec, string $resourceId, string $sourceLabel, string $topic): ?array
    {
        $title = '';

        foreach (['title', 'name', 'subject', 'scheme_name', 'company_name', 'state_ut', 'state', 'indicator'] as $k) {
            if (isset($rec[$k]) && is_scalar($rec[$k]) && trim((string) $rec[$k]) !== '') {
                $title = trim((string) $rec[$k]);
                break;
            }
        }

        if ($title === '') {
            $firstScalar = '';
            foreach ($rec as $v) {
                if (is_scalar($v) && trim((string) $v) !== '') {
                    $firstScalar = trim((string) $v);
                    break;
                }
            }
            $title = $firstScalar !== '' ? $firstScalar : 'Record '.$resourceId;
        }

        $rawUrl = (string) ($rec['url'] ?? $rec['link'] ?? $rec['canonical_url'] ?? '');
        $url = ExternalIntelRules::validateCanonicalHttpsUrl($rawUrl);

        if ($url === null) {
            $fingerprint = hash('sha256', json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $title);
            $url = 'https://api.data.gov.in/resource/'.rawurlencode($resourceId).'#record-'.substr($fingerprint, 0, 24);
        }

        $parts = [];
        foreach (array_slice($rec, 0, 12, true) as $k => $v) {
            if (is_scalar($v) && trim((string) $v) !== '') {
                $parts[] = $k.': '.trim((string) $v);
            }
        }

        $rawDate = (string) ($rec['published_at'] ?? $rec['date'] ?? $rec['updated_date'] ?? $rec['created_date'] ?? '');

        return ExternalIntelRules::normalizeItem(
            title: $title,
            summaryHtml: implode(' | ', $parts),
            sourceName: $sourceLabel,
            canonicalUrl: $url,
            publishedAt: ExternalIntelRules::normalizeDate($rawDate),
            topic: $topic,
        );
    }

    /** @param array<string, mixed> $rec @return array<string, mixed>|null */
    private function mapMcaRecord(array $rec, string $resourceId, string $sourceLabel, string $topic): ?array
    {
        $company = trim((string) ($rec['CompanyName'] ?? $rec['company_name'] ?? $rec['COMPANY_NAME'] ?? ''));
        $cin = trim((string) ($rec['CIN'] ?? $rec['cin'] ?? $rec['CorporateIdentificationNumber'] ?? ''));

        if ($company === '' && $cin === '') {
            return $this->mapDataGovRecord($rec, $resourceId, $sourceLabel, $topic);
        }

        $title = trim($company.($cin !== '' ? ' ('.$cin.')' : ''));
        $details = [];

        foreach ([
            'CompanyStatus' => 'Status',
            'company_status' => 'Status',
            'CompanyCategory' => 'Category',
            'company_category' => 'Category',
            'CompanyClass' => 'Class',
            'company_class' => 'Class',
            'CompanyROCcode' => 'ROC',
            'roc_code' => 'ROC',
            'CompanyStateCode' => 'State',
            'state' => 'State',
            'AuthorizedCapital' => 'Authorized Capital',
            'PaidupCapital' => 'Paid-up Capital',
            'CompanyRegistrationdate_date' => 'Incorporated',
            'date_of_registration' => 'Incorporated',
        ] as $field => $label) {
            if (isset($rec[$field]) && is_scalar($rec[$field]) && trim((string) $rec[$field]) !== '') {
                $details[] = $label.': '.trim((string) $rec[$field]);
            }
        }

        $anchor = $cin !== '' ? 'cin-'.rawurlencode($cin) : 'row-'.substr(hash('sha256', $title), 0, 20);
        $url = 'https://api.data.gov.in/resource/'.rawurlencode($resourceId).'#'.$anchor;
        $rawDate = (string) ($rec['CompanyRegistrationdate_date'] ?? $rec['date_of_registration'] ?? '');

        return ExternalIntelRules::normalizeItem(
            title: $title,
            summaryHtml: implode(' | ', $details),
            sourceName: $sourceLabel,
            canonicalUrl: $url,
            publishedAt: ExternalIntelRules::normalizeDate($rawDate),
            topic: $topic,
        );
    }

    /**
     * @param  array<string, mixed>  $rec
     * @param  array<int, string>  $topics
     */
    private function recordMatchesTopics(array $rec, array $topics): bool
    {
        $haystack = strtolower(implode(' ', array_map(
            static fn ($v) => is_scalar($v) ? (string) $v : '',
            $rec,
        )));

        foreach ($topics as $t) {
            if (str_contains($haystack, strtolower($t))) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, string> $topics */
    private function matchingTopic(string $text, array $topics): ?string
    {
        if ($topics === []) {
            return null;
        }

        $lower = strtolower($text);

        foreach ($topics as $t) {
            if (str_contains($lower, strtolower($t))) {
                return $t;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, bool>  $seen
     */
    private function pushItem(array $item, int $maxItems, array &$rows, array &$seen): bool
    {
        $key = (string) $item['_src_key'];

        if (isset($seen[$key])) {
            return true;
        }

        if (count($rows) >= $maxItems) {
            $this->truncated = true;

            return false;
        }

        $seen[$key] = true;
        $rows[] = $item;

        return true;
    }

    /** @param array{not_modified: bool, etag: ?string, last_modified: ?string} $res */
    private function rememberCache(string $cacheKey, array $res): void
    {
        if ($res['not_modified']) {
            return;
        }

        $entry = [];

        if ($res['etag'] !== null) {
            $entry['etag'] = $res['etag'];
        }

        if ($res['last_modified'] !== null) {
            $entry['last_modified'] = $res['last_modified'];
        }

        if ($entry !== []) {
            $this->etagCache[$cacheKey] = $entry;
            if (count($this->etagCache) > 100) {
                $this->etagCache = array_slice($this->etagCache, -100, null, true);
            }
        }
    }
}
