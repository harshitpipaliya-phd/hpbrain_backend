<?php

declare(strict_types=1);

namespace App\Domain\School;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Temporary, complete result sets during a verified re-import. Never mix two sources. */
final class ResultImportCache
{
    private static function key(string $tenantId, string $dataset, string $ref): string
    {
        return 'result-import:'.hash('sha256', json_encode([$tenantId, $dataset, $ref], JSON_THROW_ON_ERROR));
    }

    public static function put(string $tenantId, string $dataset, string $ref, string $job, array $rows): void
    {
        Cache::put(self::key($tenantId, $dataset, $ref), [$job, $rows], now()->addDay());
    }

    public static function read(string $tenantId, string $dataset, array $student): ?array
    {
        $entry = Cache::get(self::key($tenantId, $dataset, $student['studentRef']));
        if (!$entry || $student['tenantId'] !== $tenantId) {
            return null;
        }
        [$job, $rows] = $entry;
        if (count($rows) !== $student['academicRecords']
            || round(array_sum(array_column($rows, 'metric_value')), 2) !== $student['totalObtained']
            || round(array_sum(array_column($rows, 'quantity')), 2) !== $student['totalMarks']) {
            return null;
        }

        return DB::table('hpbrain_import_jobs')->where('tenant_id', $tenantId)
            ->where('id', $job)->where('status', 'processing')->where('error_count', 0)->exists()
            ? $rows : null;
    }
}
