<?php

declare(strict_types=1);

namespace App\Domain\Storage;

use App\Domain\DatabaseConnector\ConnectorException;

/**
 * Containment and traversal guard for the Local File System connector.
 *
 * Only directories inside the admin allow-list `config('brain.local_fs.roots')` may be accessed.
 * Enforces:
 *  - No raw server paths from requests (callers choose by allowed root name + relative subpath).
 *  - Strict syntax rejection of `..`, null bytes, Windows drive letters (`C:`), and UNC/backslashes (`\\`).
 *  - `realpath()` containment check on the chosen folder AND on every directory and file before reading.
 */
final class LocalFsGuard
{
    /**
     * Normalized map of allowed root name => configured path.
     *
     * @return array<string, string>
     */
    public function configuredRoots(): array
    {
        $raw = config('brain.local_fs.roots');

        if (! is_array($raw) || $raw === []) {
            $raw = [storage_path('app/connectors/local')];
        }

        $out = [];
        $idx = 0;

        foreach ($raw as $key => $path) {
            if (! is_string($path) || trim($path) === '') {
                $idx++;
                continue;
            }

            $path = trim($path);

            if (is_string($key) && trim($key) !== '') {
                $name = trim($key);
            } else {
                $base = basename(rtrim($path, "/\\"));
                $name = ($base !== '' && $base !== '.' && $base !== '..' && ! isset($out[$base]))
                    ? $base
                    : 'root_'.$idx;
            }

            $out[$name] = $path;
            $idx++;
        }

        return $out;
    }

    /**
     * Safe metadata for `GET storage-connections/roots` (never leaks absolute server filesystem paths).
     *
     * @return array<int, array{name: string, exists: bool, readable: bool, available: bool}>
     */
    public function listRoots(): array
    {
        $out = [];

        foreach ($this->configuredRoots() as $name => $path) {
            $real = @realpath($path);
            $exists = $real !== false && is_dir($real);
            $readable = $exists && is_readable($real);
            $out[] = [
                'name' => $name,
                'exists' => $exists,
                'readable' => $readable,
                'available' => $readable,
            ];
        }

        return $out;
    }

    /**
     * Resolves and verifies that ($rootName, $subpath) stays strictly inside the allowed root.
     *
     * @return array{root_name: string, subpath: string, real_root: string, real_dir: string}
     *
     * @throws ConnectorException
     */
    public function resolveDirectory(string $rootName, string $subpath = ''): array
    {
        $roots = $this->configuredRoots();

        if (! isset($roots[$rootName])) {
            throw new ConnectorException('invalid_root', 'The selected root folder is not in the administrator allow-list.');
        }

        if (($err = StorageRules::subpath($subpath)) !== null) {
            throw new ConnectorException('invalid_subpath', $err);
        }

        $cleanSub = trim($subpath, '/');
        $realRoot = @realpath($roots[$rootName]);

        if ($realRoot === false || ! is_dir($realRoot)) {
            throw new ConnectorException('root_unavailable', 'The allowed root directory does not exist on the server.');
        }

        if (! is_readable($realRoot)) {
            throw new ConnectorException('root_unreadable', 'The allowed root directory is not readable by the server.');
        }

        $candidate = $cleanSub === ''
            ? $realRoot
            : $realRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $cleanSub);

        $realDir = @realpath($candidate);

        if ($realDir === false || ! is_dir($realDir)) {
            if (@is_link($candidate)) {
                throw new ConnectorException('path_escape', 'Symlink escapes outside the allowed root directory are not allowed.');
            }

            throw new ConnectorException('folder_not_found', 'The requested subfolder does not exist inside the allowed root.');
        }

        if (! self::isContained($realRoot, $realDir)) {
            throw new ConnectorException('path_escape', 'The folder resolves outside the allowed root directory.');
        }

        if (! is_readable($realDir)) {
            throw new ConnectorException('folder_unreadable', 'The selected folder is not readable by the server.');
        }

        return [
            'root_name' => $rootName,
            'subpath' => $cleanSub,
            'real_root' => $realRoot,
            'real_dir' => $realDir,
        ];
    }

    /**
     * Checks that $realPath is equal to or strictly inside $realRoot (both must be canonical realpath outputs).
     */
    public static function isContained(string $realRoot, string $realPath): bool
    {
        $root = rtrim($realRoot, DIRECTORY_SEPARATOR);
        $path = rtrim($realPath, DIRECTORY_SEPARATOR);
        $prefix = $root.DIRECTORY_SEPARATOR;

        if (PHP_OS_FAMILY === 'Windows') {
            return strcasecmp($path, $root) === 0 || strncasecmp($path, $prefix, strlen($prefix)) === 0;
        }

        return $path === $root || str_starts_with($path, $prefix);
    }

    /**
     * Verifies an individual file path right before reading it.
     *
     * @throws ConnectorException
     */
    public function assertSafeFile(string $realRoot, string $filePath): string
    {
        $realFile = @realpath($filePath);

        if ($realFile === false || ! is_file($realFile)) {
            throw new ConnectorException('file_not_found', 'The file could not be accessed.');
        }

        if (! self::isContained($realRoot, $realFile)) {
            throw new ConnectorException('path_escape', 'File symlink escapes outside the allowed root directory are blocked.');
        }

        return $realFile;
    }

    /**
     * Safely scans a verified directory up to $maxFiles, blocking any symlink escape on directories or files.
     *
     * @return array{
     *   files: array<int, array{rel_path: string, real_path: string, name: string, size: int, mtime: int}>,
     *   truncated: bool,
     *   skipped_symlinks: int
     * }
     */
    public function scanDirectory(string $realRoot, string $realDir, int $maxFiles): array
    {
        $files = [];
        $skippedSymlinks = 0;
        $truncated = false;
        $visitedDirs = [$realDir => true];
        $queue = [[$realDir, '']];

        while ($queue !== []) {
            [$dir, $relPrefix] = array_shift($queue);
            $entries = @scandir($dir, SCANDIR_SORT_ASCENDING);

            if (! is_array($entries)) {
                continue;
            }

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $full = $dir.DIRECTORY_SEPARATOR.$entry;
                $rel = $relPrefix === '' ? $entry : $relPrefix.'/'.$entry;
                $realEntry = @realpath($full);

                if ($realEntry === false || ! self::isContained($realRoot, $realEntry)) {
                    $skippedSymlinks++;
                    continue;
                }

                if (is_dir($realEntry)) {
                    if (! isset($visitedDirs[$realEntry])) {
                        $visitedDirs[$realEntry] = true;
                        $queue[] = [$realEntry, $rel];
                    }
                    continue;
                }

                if (! is_file($realEntry) || ! is_readable($realEntry)) {
                    continue;
                }

                if (count($files) >= $maxFiles) {
                    $truncated = true;
                    break 2;
                }

                $size = @filesize($realEntry);
                $mtime = @filemtime($realEntry);

                $files[] = [
                    'rel_path' => $rel,
                    'real_path' => $realEntry,
                    'name' => $entry,
                    'size' => $size === false ? 0 : (int) $size,
                    'mtime' => $mtime === false ? 0 : (int) $mtime,
                ];
            }
        }

        usort($files, static fn (array $a, array $b): int => strcmp($a['rel_path'], $b['rel_path']));

        return [
            'files' => $files,
            'truncated' => $truncated,
            'skipped_symlinks' => $skippedSymlinks,
        ];
    }

    /**
     * Reads at most $maxBytes from a file after re-verifying realpath containment.
     */
    public function readSafeFile(string $realRoot, string $filePath, int $maxBytes): string
    {
        $safe = $this->assertSafeFile($realRoot, $filePath);
        $fh = @fopen($safe, 'rb');

        if ($fh === false) {
            throw new ConnectorException('file_unreadable', 'Could not open file for reading.');
        }

        try {
            $data = fread($fh, $maxBytes + 1);

            return $data === false ? '' : substr($data, 0, $maxBytes);
        } finally {
            fclose($fh);
        }
    }
}
