<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Sources;

/**
 * OneDrive's adapter: the signed-in user's own drive (/me/drive; the scope carries its drive id,
 * read from Graph when the scope was chosen), optionally one folder of it. Delta, folder filtering,
 * text-only-for-text-like-files, download-host validation, the file cap and "removals are counted,
 * not propagated" are exactly SharePointSource's rules; only the source type, dataset and keys differ.
 */
final class OneDriveSource extends SharePointSource
{
    public const TYPE = 'onedrive';

    public static function datasetName(string $connectionId): string
    {
        return 'onedrive_'.substr(str_replace('-', '', $connectionId), 0, 8).'_files';
    }

    public static function sourceKey(string $connectionId): string
    {
        return substr('onedrive:'.$connectionId, 0, 190);
    }
}
