<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

/**
 * Which database types this server can actually talk to.
 *
 * A type is offered only when (a) the operator enabled it in config AND (b) its
 * PDO extension is loaded. "Supported" therefore means "usable on this server
 * right now", never "listed in a dropdown". SQLite additionally requires an
 * operator-defined base directory, because a SQLite "host" is a local file.
 */
final class DriverRegistry
{
    private const META = [
        'mysql'   => ['label' => 'MySQL',                'ext' => 'pdo_mysql',  'port' => 3306, 'schema' => false],
        'mariadb' => ['label' => 'MariaDB',              'ext' => 'pdo_mysql',  'port' => 3306, 'schema' => false],
        'pgsql'   => ['label' => 'PostgreSQL',           'ext' => 'pdo_pgsql',  'port' => 5432, 'schema' => true],
        'sqlsrv'  => ['label' => 'Microsoft SQL Server', 'ext' => 'pdo_sqlsrv', 'port' => 1433, 'schema' => true],
        'sqlite'  => ['label' => 'SQLite (local file)',  'ext' => 'pdo_sqlite', 'port' => null, 'schema' => false],
    ];

    /** @return array<int, array<string, mixed>> */
    public function describe(): array
    {
        $out = [];

        foreach (self::META as $key => $meta) {
            $enabled = in_array($key, (array) config('brain.db_connector.drivers', []), true);
            $loaded = extension_loaded($meta['ext']);
            $reason = null;

            if (! $enabled) {
                $reason = 'Disabled by the administrator.';
            } elseif (! $loaded) {
                $reason = "The {$meta['ext']} PHP extension is not installed on this server.";
            } elseif ($key === 'sqlite' && ! $this->sqliteBase()) {
                $reason = 'SQLite file connections are disabled on this server.';
            }

            $out[] = [
                'driver'        => $key,
                'label'         => $meta['label'],
                'default_port'  => $meta['port'],
                'uses_schema'   => $meta['schema'],
                'is_file'       => $key === 'sqlite',
                'available'     => $reason === null,
                'unavailable_reason' => $reason,
            ];
        }

        return $out;
    }

    public function assertAvailable(string $driver): void
    {
        foreach ($this->describe() as $d) {
            if ($d['driver'] === $driver) {
                if (! $d['available']) {
                    throw new ConnectorException('driver_unavailable', (string) $d['unavailable_reason']);
                }

                return;
            }
        }

        throw new ConnectorException('unsupported_driver', 'Unsupported database type.');
    }

    public function defaultPort(string $driver): ?int
    {
        return self::META[$driver]['port'] ?? null;
    }

    public function sqliteBase(): ?string
    {
        $base = config('brain.db_connector.sqlite_base_path');

        return is_string($base) && $base !== '' && is_dir($base) ? (realpath($base) ?: null) : null;
    }

    /**
     * Resolve a SQLite "database name" to a real file inside the base directory.
     * Never creates a file and never leaves the base directory.
     */
    public function sqlitePath(string $name): string
    {
        $base = $this->sqliteBase();

        if ($base === null) {
            throw new ConnectorException('driver_unavailable', 'SQLite file connections are disabled on this server.');
        }

        if ($name === '' || str_contains($name, "\0") || preg_match('/[\\\\\/:]|\.\./', $name)) {
            throw new ConnectorException('invalid_database', 'The SQLite file name must be a plain file name inside the allowed directory.');
        }

        $path = realpath($base.DIRECTORY_SEPARATOR.$name);

        if ($path === false || ! is_file($path) || ! str_starts_with($path, $base.DIRECTORY_SEPARATOR)) {
            throw new ConnectorException('database_not_found', 'That SQLite file was not found in the allowed directory.');
        }

        return $path;
    }
}
