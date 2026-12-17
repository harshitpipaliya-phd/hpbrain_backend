<?php

declare(strict_types=1);

namespace App\Domain\ExternalIntelligence;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\Microsoft\TextExcerpt;

/**
 * Pure validation, fixed-host SSRF guards, XXE-hardened RSS parsing,
 * and canonical item normalization for External Intelligence Connectors.
 */
final class ExternalIntelRules
{
    public const SERVICES = ['gsearch', 'gnews', 'worldbank', 'datagovin', 'mca', 'rbi', 'sebi'];

    public const MAX_TOPICS = 20;

    public const MAX_ITEMS_PER_SYNC = 200;

    public const MAX_SUMMARY_CHARS = 1500;

    public const SOURCE_TYPES = [
        'gsearch' => 'external_search',
        'gnews' => 'external_news',
        'worldbank' => 'worldbank',
        'datagovin' => 'datagovin',
        'mca' => 'mca',
        'rbi' => 'rbi',
        'sebi' => 'sebi',
    ];

    public const LABELS = [
        'gsearch' => 'Google Search',
        'gnews' => 'Google News',
        'worldbank' => 'World Bank Open Data',
        'datagovin' => 'data.gov.in',
        'mca' => 'MCA Company Master Data (via data.gov.in)',
        'rbi' => 'Reserve Bank of India (RBI)',
        'sebi' => 'Securities and Exchange Board of India (SEBI)',
    ];

    public const ALLOWED_HOSTS = [
        'gsearch' => 'www.googleapis.com',
        'gnews' => 'news.google.com',
        'worldbank' => 'api.worldbank.org',
        'datagovin' => 'api.data.gov.in',
        'mca' => 'api.data.gov.in',
        'rbi' => 'rbi.org.in',
        'sebi' => 'sebi.gov.in',
    ];

    public const REQUIRES_API_KEY = ['gsearch', 'datagovin', 'mca'];

    public static function assertService(string $service): string
    {
        $clean = strtolower(trim($service));

        if (! in_array($clean, self::SERVICES, true)) {
            throw new ConnectorException('unknown_service', 'Unknown external intelligence service.', 404);
        }

        return $clean;
    }

    public static function requiresApiKey(string $service): bool
    {
        return in_array($service, self::REQUIRES_API_KEY, true);
    }

    public static function sourceType(string $service): string
    {
        return self::SOURCE_TYPES[$service] ?? $service;
    }

    public static function label(string $service): string
    {
        return self::LABELS[$service] ?? $service;
    }

    /**
     * Validates that an outbound request URL uses HTTPS, has no userinfo,
     * and targets the fixed host (or exact subdomain for rbi.org.in / sebi.gov.in).
     *
     * @throws ConnectorException
     */
    public static function validateFixedHostUrl(string $url, string $allowedHost, bool $allowSubdomains = false): string
    {
        $parts = parse_url(trim($url));

        if (! is_array($parts)) {
            throw new ConnectorException('ssrf_blocked', 'Outbound URL is malformed.', 422);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new ConnectorException('ssrf_blocked', 'Only HTTPS URLs without credentials are allowed.', 422);
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            throw new ConnectorException('ssrf_blocked', 'Non-standard ports are not allowed.', 422);
        }

        $allowed = strtolower($allowedHost);
        $matches = $host === $allowed || ($allowSubdomains && str_ends_with($host, '.'.$allowed));

        if (! $matches) {
            throw new ConnectorException('ssrf_blocked', 'Host "'.$host.'" is not on the fixed allowlist for this connector.', 422);
        }

        return $url;
    }

    /**
     * Validates a canonical https:// URL extracted from an upstream item.
     * Rejects javascript:, data:, http://, credentials in URL, and private IP literals.
     */
    public static function validateCanonicalHttpsUrl(string $url): ?string
    {
        $url = trim($url);

        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url) === 1 || strlen($url) > 2000) {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            return null;
        }

        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $public = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);

            if ($public === false) {
                return null;
            }
        }

        return $url;
    }

    public static function validateResourceId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9-]{6,80}$/', trim($id)) === 1;
    }

    public static function validateCxId(string $cx): bool
    {
        return preg_match('/^[A-Za-z0-9:_-]{4,80}$/', trim($cx)) === 1;
    }

    public static function validateIndicatorCode(string $code): bool
    {
        return preg_match('/^[A-Za-z0-9._-]{2,40}$/', trim($code)) === 1;
    }

    public static function validateCountryCode(string $code): bool
    {
        return preg_match('/^[A-Za-z0-9]{2,10}$/', trim($code)) === 1;
    }

    /**
     * Normalizes watch topics (trimmed, unique, no control chars, max 20).
     *
     * @param  mixed  $raw
     * @return array<int, string>
     *
     * @throws ConnectorException
     */
    public static function normalizeTopics(mixed $raw, ?int $max = null): array
    {
        $limit = $max ?? (int) config('brain.external_intel.max_topics', self::MAX_TOPICS);

        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        $seen = [];

        foreach ($raw as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $topic = trim(preg_replace('/\s+/u', ' ', (string) $item) ?? '');

            if ($topic === '') {
                continue;
            }

            if (preg_match('/[\x00-\x1F\x7F]/', $topic) === 1 || mb_strlen($topic) > 120) {
                throw new ConnectorException('invalid_topic', 'Each watch topic must be a single line of at most 120 characters.', 422);
            }

            $key = mb_strtolower($topic);

            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $topic;
            }
        }

        if (count($out) > $limit) {
            throw new ConnectorException('too_many_topics', 'At most '.$limit.' watch topics may be configured per service.', 422);
        }

        return $out;
    }

    /**
     * Returns configured + validated RBI feed definitions (host strictly rbi.org.in).
     *
     * @return array<string, array{key: string, label: string, url: string}>
     */
    public static function rbiFeeds(): array
    {
        $configured = config('brain.external_intel.rbi_feeds');
        $raw = is_array($configured) && $configured !== [] ? $configured : self::defaultRbiFeeds();

        return self::validatedFeeds($raw, 'rbi.org.in');
    }

    /**
     * Returns configured + validated SEBI feed definitions (host strictly sebi.gov.in).
     *
     * @return array<string, array{key: string, label: string, url: string}>
     */
    public static function sebiFeeds(): array
    {
        $configured = config('brain.external_intel.sebi_feeds');
        $raw = is_array($configured) && $configured !== [] ? $configured : self::defaultSebiFeeds();

        return self::validatedFeeds($raw, 'sebi.gov.in');
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, array{key: string, label: string, url: string}>
     */
    private static function validatedFeeds(array $raw, string $allowedDomain): array
    {
        $out = [];

        foreach ($raw as $key => $entry) {
            if (! is_string($key) || ! preg_match('/^[a-z0-9_-]{2,50}$/', $key)) {
                continue;
            }

            $url = is_array($entry) ? (string) ($entry['url'] ?? '') : (string) $entry;
            $label = is_array($entry) ? (string) ($entry['label'] ?? $key) : $key;

            try {
                $safeUrl = self::validateFixedHostUrl($url, $allowedDomain, true);
                $out[$key] = ['key' => $key, 'label' => $label, 'url' => $safeUrl];
            } catch (ConnectorException) {
                // Skip any misconfigured feed whose host drifts from the official domain.
            }
        }

        return $out;
    }

    /** @return array<string, array{label: string, url: string}> */
    public static function defaultRbiFeeds(): array
    {
        return [
            'press_releases' => ['label' => 'RBI Press Releases', 'url' => 'https://www.rbi.org.in/pressreleases_rss.xml'],
            'notifications' => ['label' => 'RBI Notifications & Circulars', 'url' => 'https://www.rbi.org.in/notifications_rss.xml'],
            'speeches' => ['label' => 'RBI Speeches', 'url' => 'https://www.rbi.org.in/speeches_rss.xml'],
            'publications' => ['label' => 'RBI Publications', 'url' => 'https://www.rbi.org.in/publications_rss.xml'],
        ];
    }

    /** @return array<string, array{label: string, url: string}> */
    public static function defaultSebiFeeds(): array
    {
        return [
            'all' => ['label' => 'SEBI All Updates', 'url' => 'https://www.sebi.gov.in/sebirss.xml'],
            'press_releases' => ['label' => 'SEBI Press Releases', 'url' => 'https://www.sebi.gov.in/sebirss.xml?dept=press'],
            'circulars' => ['label' => 'SEBI Circulars', 'url' => 'https://www.sebi.gov.in/sebirss.xml?dept=circulars'],
        ];
    }

    /**
     * Parses RSS 2.0 or Atom XML safely using LIBXML_NONET (no network fetches,
     * no external entity expansion, rejects DOCTYPE/ENTITY declarations).
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws ConnectorException
     */
    public static function parseRssSafely(
        string $xml,
        string $defaultSourceName,
        string $topic,
        int $maxItems = self::MAX_ITEMS_PER_SYNC,
    ): array {
        $trimmed = ltrim($xml);

        if ($trimmed === '') {
            return [];
        }

        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $trimmed) === 1) {
            throw new ConnectorException('unsafe_xml', 'Feed XML rejected because it contains a DOCTYPE or ENTITY declaration.', 502);
        }

        $prev = libxml_use_internal_errors(true);

        try {
            $doc = simplexml_load_string($trimmed, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }

        if (! $doc instanceof \SimpleXMLElement) {
            throw new ConnectorException('invalid_feed_xml', 'The upstream feed did not return valid RSS/Atom XML.', 502);
        }

        $items = [];

        if (isset($doc->channel->item)) {
            foreach ($doc->channel->item as $node) {
                if (count($items) >= $maxItems) {
                    break;
                }

                $link = self::validateCanonicalHttpsUrl((string) ($node->link ?? ''));
                $title = self::cleanText((string) ($node->title ?? ''), 300);

                if ($link === null || $title === '') {
                    continue;
                }

                $rawDesc = (string) ($node->description ?? '');
                $sourceEl = isset($node->source) ? self::cleanText((string) $node->source, 120) : '';
                $sourceName = $sourceEl !== '' ? $sourceEl : $defaultSourceName;
                $publishedAt = self::normalizeDate((string) ($node->pubDate ?? ''));

                $items[] = self::normalizeItem(
                    title: $title,
                    summaryHtml: $rawDesc,
                    sourceName: $sourceName,
                    canonicalUrl: $link,
                    publishedAt: $publishedAt,
                    topic: $topic,
                );
            }
        } elseif (isset($doc->entry)) {
            foreach ($doc->entry as $entry) {
                if (count($items) >= $maxItems) {
                    break;
                }

                $rawLink = '';
                foreach ($entry->link as $l) {
                    $attrs = $l->attributes();
                    $href = $attrs ? (string) ($attrs['href'] ?? '') : '';
                    $rel = $attrs ? (string) ($attrs['rel'] ?? 'alternate') : 'alternate';
                    if ($href !== '' && ($rel === 'alternate' || $rawLink === '')) {
                        $rawLink = $href;
                    }
                }
                if ($rawLink === '' && isset($entry->link)) {
                    $rawLink = (string) $entry->link;
                }

                $link = self::validateCanonicalHttpsUrl($rawLink);
                $title = self::cleanText((string) ($entry->title ?? ''), 300);

                if ($link === null || $title === '') {
                    continue;
                }

                $rawDesc = (string) ($entry->summary ?? $entry->content ?? '');
                $publishedAt = self::normalizeDate((string) ($entry->published ?? $entry->updated ?? ''));

                $items[] = self::normalizeItem(
                    title: $title,
                    summaryHtml: $rawDesc,
                    sourceName: $defaultSourceName,
                    canonicalUrl: $link,
                    publishedAt: $publishedAt,
                    topic: $topic,
                );
            }
        }

        return $items;
    }

    public static function cleanText(string $htmlOrText, int $max): string
    {
        return TextExcerpt::clip(TextExcerpt::fromHtml($htmlOrText), $max);
    }

    public static function normalizeDate(string $raw): string
    {
        $raw = trim($raw);

        if ($raw === '') {
            return '';
        }

        $ts = strtotime($raw);

        return $ts === false ? '' : gmdate('Y-m-d H:i:s', $ts);
    }

    /**
     * Produces a canonical normalized row ready for IngestionService.
     *
     * @return array<string, mixed>
     */
    public static function normalizeItem(
        string $title,
        string $summaryHtml,
        string $sourceName,
        string $canonicalUrl,
        string $publishedAt,
        string $topic,
        ?float $metricValue = null,
        ?string $metricUnit = null,
    ): array {
        $cleanTitle = self::cleanText($title, 300);
        $excerpt = self::cleanText($summaryHtml, (int) config('brain.external_intel.summary_max_chars', self::MAX_SUMMARY_CHARS));
        $cleanSource = self::cleanText($sourceName, 120) ?: 'External';
        $cleanTopic = self::cleanText($topic, 120) ?: 'general';
        $hashKey = 'ext:'.hash('sha256', $canonicalUrl);

        return [
            'title' => $cleanTitle,
            'summary_excerpt' => $excerpt,
            'source_name' => $cleanSource,
            'canonical_url' => $canonicalUrl,
            'published_at' => $publishedAt,
            'topic' => $cleanTopic,
            'external' => true,
            '_src_key' => $hashKey,
            '_state' => 'external',
            '_metric_value' => $metricValue !== null ? (string) $metricValue : '',
            '_metric_unit' => $metricUnit ?? '',
        ];
    }
}
