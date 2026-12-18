<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

use App\Domain\Ingestion\DataSource;
use App\Domain\Ingestion\IngestionBatch;

/**
 * Ingestion adapter for Group 7 connectors (Atlan, OpenMetadata, dbt Cloud, OpenLineage, GitHub).
 *
 * All five connectors produce metadata-only / bounded-excerpt rows with deterministic natural keys
 * (`_src_key`) so IngestionService upserts idempotently without duplicating records.
 */
final class CatalogLineageGithubSource implements DataSource
{
    /**
     * @param  array<int, array<string, string>>  $rows
     */
    public function __construct(
        private readonly string $tenantId,
        private readonly string $connectionId,
        private readonly string $service,
        private readonly array $rows,
        private readonly string $syncType = 'incremental_sync',
    ) {
    }

    public function fetch(?string $sinceCheckpoint = null): IngestionBatch
    {
        return self::batch($this->tenantId, $this->connectionId, $this->service, $this->rows, $this->syncType);
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     */
    public static function batch(
        string $tenantId,
        string $connectionId,
        string $service,
        array $rows,
        string $syncType = 'incremental_sync',
    ): IngestionBatch {
        $values = array_values($rows);
        $headers = $values !== [] ? array_keys($values[0]) : ['_src_key', 'subject_ref'];

        return new IngestionBatch(
            tenantId: $tenantId,
            sourceKey: self::sourceKey($connectionId),
            sourceType: $service,
            syncType: $syncType,
            rows: [],
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            nextCheckpoint: null,
            sourceRef: $service.':'.$connectionId,
            rowStream: function () use ($values): \Generator {
                foreach ($values as $i => $row) {
                    yield $i => $row;
                }
            },
            streamCount: count($values),
            streamHeaders: $headers,
            streamSample: array_slice($values, 0, 5),
        );
    }

    public static function sourceKey(string $connectionId): string
    {
        return 'clg:'.$connectionId;
    }

    public static function datasetName(string $service, string $connectionId): string
    {
        return 'clg_'.$service.'_'.$connectionId;
    }
}
