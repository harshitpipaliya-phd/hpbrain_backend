<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\Crm\CrmClient;
use App\Domain\Crm\CrmNormalizer;
use App\Domain\Crm\CrmRules;
use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;

/**
 * Privacy-first CRM adapter on the existing ingestion seam for Salesforce, HubSpot, and Zoho CRM.
 *
 * Fetches only the user-chosen objects from the fixed safe allowlist, requests only non-PII fields,
 * normalizes to minimal fields (id, object_type, name_or_title, stage_or_status, owner, amount,
 * occurred_at, description_excerpt), and maintains per-object incremental checkpoints.
 */
final class CrmSource implements DataSource
{
    public const HEADERS = [
        'id',
        'object_type',
        'name_or_title',
        'stage_or_status',
        'owner',
        'amount',
        'occurred_at',
        'description_excerpt',
        '_src_connection',
        '_src_key',
        '_src_account',
    ];

    private ?string $checkpoint = null;

    private bool $stateReset = false;

    public bool $truncated = false;

    /** @var array<int, string> */
    private array $notes = [];

    /** @param array<string, mixed> $scope {objects: string[], days_back: int} */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $connectionId,
        private readonly string $service,
        private readonly CrmClient $client,
        private readonly array $scope,
        private readonly string $accountLabel,
    ) {
        CrmRules::assertService($this->service);
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        $rows = $this->collect($sinceCheckpoint);

        return new IngestionBatch(
            tenantId: $this->tenantId,
            sourceKey: self::sourceKey($this->service, $this->connectionId),
            sourceType: $this->service,
            syncType: $sinceCheckpoint === null ? 'one_time_historical_import' : 'incremental_sync',
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: $this->service.':'.$this->connectionId,
            rowStream: function () use ($rows): \Generator {
                foreach ($rows as $i => $row) {
                    yield $i => $row;
                }
            },
            streamCount: count($rows),
            streamHeaders: self::HEADERS,
            streamSample: array_slice($rows, 0, 5),
        );
    }

    public function resultCheckpoint(): ?string
    {
        return $this->checkpoint;
    }

    public function stateWasReset(): bool
    {
        return $this->stateReset;
    }

    /** @return array<int, string> */
    public function notes(): array
    {
        return $this->notes;
    }

    public static function datasetName(string $service, string $connectionId): string
    {
        return 'crm_'.$service.'_'.substr(str_replace('-', '', $connectionId), 0, 8);
    }

    public static function sourceKey(string $service, string $connectionId): string
    {
        return substr($service.':'.$connectionId, 0, 190);
    }

    /** @return array<int, array<string, string>> */
    private function collect(?string $since): array
    {
        $allowed = CrmRules::allowedObjects($this->service);
        $objects = array_values(array_unique(array_filter(
            array_map('strval', (array) ($this->scope['objects'] ?? [])),
            fn (string $o) => in_array($o, $allowed, true),
        )));
        sort($objects);

        $days = (int) ($this->scope['days_back'] ?? 90);
        if (! in_array($days, CrmRules::DAYS_BACK, true)) {
            $days = 90;
        }

        $state = $this->readState($since, $objects, $days);

        if ($since !== null && $state === []) {
            $this->stateReset = true;
            $this->notes[] = 'Scope changed; ran a fresh sync.';
        }

        $latest = $state['latest'] ?? [];
        $floorEpoch = time() - $days * 86400;
        $maxRecords = (int) config('brain.crm.max_records_per_sync', 10000);
        $maxPages = (int) config('brain.crm.max_pages_per_object', 50);
        $excerptLimit = (int) config('brain.crm.text_excerpt_chars', 2000);

        $rows = [];
        $newLatest = [];

        foreach ($objects as $obj) {
            if (count($rows) >= $maxRecords) {
                $this->truncated = true;
                break;
            }

            $storedIso = isset($latest[$obj]) && is_string($latest[$obj]) ? $latest[$obj] : null;
            $sinceIso = $storedIso !== null ? $storedIso : gmdate('Y-m-d\TH:i:s\Z', $floorEpoch);
            $sinceEpoch = strtotime($sinceIso) !== false ? (int) strtotime($sinceIso) : $floorEpoch;

            $seenMaxIso = $this->readObject($obj, $sinceIso, $sinceEpoch, $maxRecords, $maxPages, $excerptLimit, $rows);

            if ($seenMaxIso !== null && ($storedIso === null || strcmp($seenMaxIso, $storedIso) > 0)) {
                $newLatest[$obj] = $seenMaxIso;
            } elseif ($storedIso !== null) {
                $newLatest[$obj] = $storedIso;
            }
        }

        if ($this->truncated) {
            $this->notes[] = 'Stopped at the sync record or page limit; run sync again to continue.';
        } else {
            $this->checkpoint = json_encode([
                'v' => 1,
                'days_back' => $days,
                'objects' => $objects,
                'latest' => $newLatest,
            ], JSON_UNESCAPED_SLASHES) ?: null;
        }

        return array_values($rows);
    }

    /**
     * @param  array<string, array<string, string>>  $rows
     */
    private function readObject(
        string $object,
        string $sinceIso,
        int $sinceEpoch,
        int $maxRecords,
        int $maxPages,
        int $excerptLimit,
        array &$rows,
    ): ?string {
        return match ($this->service) {
            'salesforce' => $this->readSalesforceObject($object, $sinceIso, $maxRecords, $maxPages, $excerptLimit, $rows),
            'hubspot' => $this->readHubSpotObject($object, $sinceEpoch, $maxRecords, $maxPages, $excerptLimit, $rows),
            'zohocrm' => $this->readZohoObject($object, $sinceIso, $maxRecords, $maxPages, $excerptLimit, $rows),
            default => null,
        };
    }

    /** @param array<string, array<string, string>> $rows */
    private function readSalesforceObject(string $object, string $sinceIso, int $maxRecords, int $maxPages, int $excerptLimit, array &$rows): ?string
    {
        $soql = CrmRules::buildSoql($object, $sinceIso);
        $nextUrl = null;
        $seenCursors = [];
        $newest = null;

        for ($page = 0; $page < $maxPages; $page++) {
            $res = $this->client->salesforceQuery($soql, $nextUrl);

            foreach ($res['records'] as $raw) {
                $norm = CrmNormalizer::normalize('salesforce', $object, $raw, $this->connectionId, $this->accountLabel, $excerptLimit);

                if ($norm === null) {
                    continue;
                }

                if ($norm['occurred_at'] !== '' && ($newest === null || strcmp($norm['occurred_at'], $newest) > 0)) {
                    $newest = $norm['occurred_at'];
                }

                if (count($rows) >= $maxRecords && ! isset($rows[$norm['_src_key']])) {
                    $this->truncated = true;

                    return $newest;
                }

                $rows[$norm['_src_key']] = $norm;
            }

            $nextUrl = $res['next_url'];

            if ($nextUrl === null || isset($seenCursors[$nextUrl])) {
                return $newest;
            }

            $seenCursors[$nextUrl] = true;
        }

        if ($nextUrl !== null) {
            $this->truncated = true;
        }

        return $newest;
    }

    /** @param array<string, array<string, string>> $rows */
    private function readHubSpotObject(string $object, int $sinceEpoch, int $maxRecords, int $maxPages, int $excerptLimit, array &$rows): ?string
    {
        $props = CrmRules::HUBSPOT_PROPERTIES[$object] ?? [];
        $sinceMs = (string) ($sinceEpoch * 1000);
        $after = null;
        $seenCursors = [];
        $newest = null;

        for ($page = 0; $page < $maxPages; $page++) {
            $res = $this->client->hubspotSearch($object, $props, $sinceMs, $after);

            foreach ($res['results'] as $raw) {
                $norm = CrmNormalizer::normalize('hubspot', $object, $raw, $this->connectionId, $this->accountLabel, $excerptLimit);

                if ($norm === null) {
                    continue;
                }

                if ($norm['occurred_at'] !== '' && ($newest === null || strcmp($norm['occurred_at'], $newest) > 0)) {
                    $newest = $norm['occurred_at'];
                }

                if (count($rows) >= $maxRecords && ! isset($rows[$norm['_src_key']])) {
                    $this->truncated = true;

                    return $newest;
                }

                $rows[$norm['_src_key']] = $norm;
            }

            $after = $res['after'];

            if ($after === null || isset($seenCursors[$after])) {
                return $newest;
            }

            $seenCursors[$after] = true;
        }

        if ($after !== null) {
            $this->truncated = true;
        }

        return $newest;
    }

    /** @param array<string, array<string, string>> $rows */
    private function readZohoObject(string $object, string $sinceIso, int $maxRecords, int $maxPages, int $excerptLimit, array &$rows): ?string
    {
        $fields = CrmRules::ZOHO_FIELDS[$object] ?? [];
        $pageToken = null;
        $seenCursors = [];
        $newest = null;

        for ($page = 0; $page < $maxPages; $page++) {
            $res = $this->client->zohoListRecords($object, $fields, $sinceIso, $pageToken);

            foreach ($res['data'] as $raw) {
                $norm = CrmNormalizer::normalize('zohocrm', $object, $raw, $this->connectionId, $this->accountLabel, $excerptLimit);

                if ($norm === null) {
                    continue;
                }

                if ($norm['occurred_at'] !== '' && ($newest === null || strcmp($norm['occurred_at'], $newest) > 0)) {
                    $newest = $norm['occurred_at'];
                }

                if (count($rows) >= $maxRecords && ! isset($rows[$norm['_src_key']])) {
                    $this->truncated = true;

                    return $newest;
                }

                $rows[$norm['_src_key']] = $norm;
            }

            $pageToken = $res['next_page_token'];

            if ($pageToken === null || isset($seenCursors[$pageToken])) {
                return $newest;
            }

            $seenCursors[$pageToken] = true;
        }

        if ($pageToken !== null) {
            $this->truncated = true;
        }

        return $newest;
    }

    /**
     * @param  array<int, string>  $objects
     * @return array<string, mixed>
     */
    private function readState(?string $since, array $objects, int $days): array
    {
        if ($since === null || $since === '') {
            return [];
        }

        $s = json_decode($since, true);

        if (! is_array($s) || ($s['v'] ?? null) !== 1 || ($s['days_back'] ?? null) !== $days || ($s['objects'] ?? null) !== $objects) {
            return [];
        }

        return ['latest' => array_filter((array) ($s['latest'] ?? []), 'is_string')];
    }
}
