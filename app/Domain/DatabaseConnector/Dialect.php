<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

/**
 * Everything that differs between SQL engines, in one place: identifier
 * quoting, row limiting, and the catalogue queries used for discovery.
 *
 * Nothing here ever receives a user-typed identifier. Table and column names
 * reach quote() only after SchemaSnapshot has confirmed they exist in the
 * discovered schema; quote() still escapes the quote character defensively.
 */
final class Dialect
{
    public const MYSQL = 'mysql';
    public const PGSQL = 'pgsql';
    public const SQLSRV = 'sqlsrv';
    public const SQLITE = 'sqlite';

    public function __construct(public readonly string $family)
    {
    }

    /** 'mariadb' is the MySQL wire protocol; everything else maps to itself. */
    public static function forDriver(string $driver): self
    {
        return new self(match ($driver) {
            'mysql', 'mariadb' => self::MYSQL,
            'pgsql' => self::PGSQL,
            'sqlsrv' => self::SQLSRV,
            'sqlite' => self::SQLITE,
            default => throw new ConnectorException('unsupported_driver', 'Unsupported database type.'),
        });
    }

    public function quote(string $identifier): string
    {
        return match ($this->family) {
            self::MYSQL => '`'.str_replace('`', '``', $identifier).'`',
            self::SQLSRV => '['.str_replace(']', ']]', $identifier).']',
            default => '"'.str_replace('"', '""', $identifier).'"',
        };
    }

    /** schema-qualified table reference. */
    public function table(string $table, ?string $schema): string
    {
        $q = $this->quote($table);

        if ($schema !== null && $schema !== '' && $this->family !== self::MYSQL && $this->family !== self::SQLITE) {
            return $this->quote($schema).'.'.$q;
        }

        return $q;
    }

    /**
     * SELECT with a row limit, in the engine's own syntax.
     *
     * @param  array<int, string>  $columnsSql  already-quoted column expressions
     */
    public function select(array $columnsSql, string $tableSql, string $whereSql, string $orderSql, int $limit, int $offset = 0): string
    {
        $limit = max(1, $limit);
        $offset = max(0, $offset);
        $cols = implode(', ', $columnsSql);
        $where = $whereSql !== '' ? " WHERE {$whereSql}" : '';
        $order = $orderSql !== '' ? " ORDER BY {$orderSql}" : '';

        if ($this->family === self::SQLSRV) {
            if ($offset === 0) {
                return "SELECT TOP ({$limit}) {$cols} FROM {$tableSql}{$where}{$order}";
            }

            // OFFSET/FETCH requires an ORDER BY.
            $order = $order !== '' ? $order : ' ORDER BY (SELECT NULL)';

            return "SELECT {$cols} FROM {$tableSql}{$where}{$order} OFFSET {$offset} ROWS FETCH NEXT {$limit} ROWS ONLY";
        }

        $tail = $offset > 0 ? " LIMIT {$limit} OFFSET {$offset}" : " LIMIT {$limit}";

        return "SELECT {$cols} FROM {$tableSql}{$where}{$order}{$tail}";
    }

    /** Coarse type bucket used for validation and for binding the right PHP type. */
    public function category(string $nativeType): string
    {
        $t = strtolower(trim(preg_replace('/\(.*$/', '', $nativeType) ?? $nativeType));

        return match (true) {
            in_array($t, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'int2', 'int4', 'int8', 'serial', 'bigserial', 'smallserial'], true) => 'integer',
            in_array($t, ['decimal', 'numeric', 'float', 'double', 'real', 'money', 'smallmoney', 'double precision', 'float4', 'float8'], true) => 'decimal',
            in_array($t, ['bit', 'bool', 'boolean'], true) => 'boolean',
            in_array($t, ['date'], true) => 'date',
            in_array($t, ['datetime', 'datetime2', 'smalldatetime', 'timestamp', 'timestamptz', 'timestamp without time zone', 'timestamp with time zone', 'datetimeoffset'], true) => 'datetime',
            in_array($t, ['char', 'varchar', 'text', 'tinytext', 'mediumtext', 'longtext', 'nchar', 'nvarchar', 'ntext', 'character varying', 'character', 'citext', 'uuid', 'uniqueidentifier', 'enum', 'set', 'year', 'time'], true) => 'string',
            in_array($t, ['blob', 'tinyblob', 'mediumblob', 'longblob', 'binary', 'varbinary', 'bytea', 'image', 'geometry'], true) => 'binary',
            $t === '' => 'other',
            default => 'other',
        };
    }
}
