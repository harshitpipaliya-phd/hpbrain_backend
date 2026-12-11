<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

/**
 * The discovered shape of an external database, and the ALLOWLIST every query
 * builder checks identifiers against.
 *
 * A table or column name is only ever put into SQL after table()/column() has
 * confirmed it exists here. An identifier the user typed that is not in the
 * snapshot cannot become part of a query, which is what closes identifier
 * injection (quoting alone is not relied upon).
 *
 * Shape: tables[name] = {
 *   type: 'table'|'view',
 *   columns: [name => {type, category, nullable, position}],
 *   primary_key: [col...],
 *   foreign_keys: [{name, columns:[...], ref_table, ref_columns:[...]}]
 * }
 */
final class SchemaSnapshot
{
    /** @param array<string, array<string, mixed>> $tables */
    private function __construct(public readonly array $tables, public readonly ?string $schema)
    {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self((array) ($data['tables'] ?? []), $data['schema'] ?? null);
    }

    /** @param array<string, array<string, mixed>> $tables */
    public static function make(array $tables, ?string $schema = null): self
    {
        return new self($tables, $schema);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['schema' => $this->schema, 'tables' => $this->tables];
    }

    public function hasTable(string $table): bool
    {
        return array_key_exists($table, $this->tables);
    }

    public function hasColumn(string $table, string $column): bool
    {
        return isset($this->tables[$table]['columns'][$column]);
    }

    /** @throws ConnectorException */
    public function requireTable(string $table): void
    {
        if (! $this->hasTable($table)) {
            throw new ConnectorException('unknown_table', 'The table "'.self::display($table).'" is not part of the discovered schema.');
        }
    }

    /** @throws ConnectorException */
    public function requireColumn(string $table, string $column): void
    {
        $this->requireTable($table);

        if (! $this->hasColumn($table, $column)) {
            throw new ConnectorException('unknown_column', 'The column "'.self::display($column).'" does not exist in "'.self::display($table).'".');
        }
    }

    public function category(string $table, string $column): string
    {
        return (string) ($this->tables[$table]['columns'][$column]['category'] ?? 'other');
    }

    /** @return array<int, string> */
    public function columnNames(string $table): array
    {
        return array_keys($this->tables[$table]['columns'] ?? []);
    }

    /** @return array<int, string> */
    public function primaryKey(string $table): array
    {
        return array_values((array) ($this->tables[$table]['primary_key'] ?? []));
    }

    /** @return array<int, array<string, mixed>> */
    public function foreignKeys(string $table): array
    {
        return array_values((array) ($this->tables[$table]['foreign_keys'] ?? []));
    }

    /** Hash of the full structure — changes when any table/column/type changes. */
    public function fingerprint(): string
    {
        return $this->fingerprintOf(array_keys($this->tables));
    }

    /**
     * Hash of just the named tables — used to detect drift in what is mapped
     * without being tripped by unrelated tables changing.
     *
     * @param  array<int, string>  $tableNames
     */
    public function fingerprintOf(array $tableNames): string
    {
        sort($tableNames);
        $parts = [];

        foreach ($tableNames as $t) {
            $cols = [];

            foreach ($this->tables[$t]['columns'] ?? [] as $name => $meta) {
                $cols[] = $name.':'.($meta['category'] ?? '').':'.(($meta['nullable'] ?? true) ? '1' : '0');
            }

            sort($cols);
            $parts[] = $t.'['.implode(',', $cols).']pk('.implode(',', $this->primaryKey($t)).')';
        }

        return hash('sha256', implode('|', $parts));
    }

    /** Control characters stripped so a hostile table name cannot forge UI/log text. */
    private static function display(string $s): string
    {
        return mb_substr(preg_replace('/[^\PC]/u', '', $s) ?? '', 0, 80);
    }
}
