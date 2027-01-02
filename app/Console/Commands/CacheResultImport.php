<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Ingestion\FieldMap;
use App\Domain\Ingestion\IngestionService;
use App\Domain\Ingestion\Sources\CsvUploadSource;
use App\Domain\School\DatasetRegistry;
use App\Domain\School\ResultImportCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CacheResultImport extends Command
{
    protected $signature = 'students:cache-results {tenant} {source}';
    protected $description = 'Serve matching student results during a running academic CSV re-import';

    public function handle(DatasetRegistry $datasets): int
    {
        $tenant = (string) $this->argument('tenant');
        $source = (string) $this->argument('source');
        $config = DB::table('hpbrain_data_sources')->where('tenant_id', $tenant)
            ->where('source_key', $source)->where('is_active', 1)->firstOrFail();
        $settings = json_decode($config->config, true);
        $dataset = $settings['dataset'] ?? $source;
        if (($settings['dataset_role'] ?? null) !== 'academic' || $datasets->academic($tenant) !== $dataset) {
            $this->error('Select the active academic source.');
            return self::FAILURE;
        }
        $job = DB::table('hpbrain_import_jobs')->where('tenant_id', $tenant)
            ->where('source_id', $source)->where('status', 'processing')->latest('created_date')->firstOrFail();
        $path = realpath((string) $job->source_ref);
        $dir = realpath(storage_path('app/ingestion/'.$tenant));
        if (!$path || !$dir || dirname($path) !== $dir || !str_ends_with($path, '.csv')) {
            $this->error('Expected a CSV in this tenant’s upload directory.');
            return self::FAILURE;
        }

        $map = FieldMap::fromConfig(json_decode($config->field_map, true));
        $batch = (new CsvUploadSource($tenant, $path, $source))->fetch();
        $groups = [];
        foreach ($batch->chunks(500) as $chunk) {
            foreach ($chunk as $row) {
                $ref = $map->value($row, 'subject_ref');
                $key = IngestionService::canonicalNaturalKey($map->value($row, 'external_ref') ?? '');
                $marks = $map->value($row, 'measure');
                $total = $map->value($row, 'quantity');
                if ($ref === null || $key === '' || !is_numeric($marks) || !is_numeric($total)) {
                    continue;
                }
                $groups[$ref][$key] ??= (object) [
                    'id' => IngestionService::datasetRecordId($tenant, $dataset, $key),
                    'natural_key' => $key, 'status' => $map->value($row, 'state'),
                    'category' => $map->value($row, 'category'), 'sub_category' => $map->value($row, 'sub_category'),
                    'metric_value' => (float) $marks, 'quantity' => (int) round((float) $total),
                    'payload' => json_encode(['syear' => $row['syear'] ?? null]),
                ];
            }
        }
        foreach ($groups as $ref => $rows) {
            ksort($rows, SORT_STRING);
            ResultImportCache::put($tenant, $dataset, (string) $ref, $job->id, array_values($rows));
        }
        $this->info(count($groups).' result sets indexed. Each read checks the student totals and import status.');
        return self::SUCCESS;
    }
}
