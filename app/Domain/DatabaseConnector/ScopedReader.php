<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

/**
 * The ONLY component that builds queries against an external table.
 *
 * INVARIANTS (enforced here, not trusted from the caller):
 *  1. Every identifier is checked against the discovered SchemaSnapshot and then
 *     quoted. Nothing a client typed is concatenated into SQL.
 *  2. Every value is a bound parameter.
 *  3. A query cannot be built without a scope predicate. The predicate comes
 *     from the approved mapping; "no scope" is not a representable state —
 *     buildScope() throws, so an unscoped read fails closed instead of reading
 *     every organization.
 *  4. Every read is bounded: LIMIT on sample/page/lookup, an overall row cap per
 *     sync, and the connection's statement timeout.
 *
 * Callers pass a mapping that has ALREADY passed MappingValidator; this class
 * re-checks the parts that decide what is read, because the cost of a missed
 * check is another organization's data.
 */
final class ScopedReader
{
    private Dialect $d;

    /** @param array<string, mixed> $mapping normalized, validated mapping */
    public function __construct(
        private readonly ExternalDatabase $db,
        private readonly SchemaSnapshot $schema,
        private readonly array $mapping,
    ) {
        $this->d = $db->dialect;
    }

    /** Rows that match this table's scope (and optional watermark). */
    public function count(string $table, ?string $since = null): int
    {
        [$where, $bind] = $this->where($table, $since);
        $sql = 'SELECT COUNT(*) AS n FROM '.$this->tableSql($table).' AS t0'.($where !== '' ? ' WHERE '.$where : '');

        return (int) ($this->db->select($sql, $bind)[0]['n'] ?? 0);
    }

    /** @return array<int, array<string, mixed>> */
    public function sample(string $table, int $limit): array
    {
        return $this->page($table, 0, max(1, min($limit, 50)), null);
    }

    /**
     * @return array<int, array<string, mixed>> rows keyed by source column name
     */
    public function page(string $table, int $offset, int $limit, ?string $since): array
    {
        [$where, $bind] = $this->where($table, $since);
        $cols = array_map(fn (string $c) => 't0.'.$this->d->quote($c), $this->selectColumns($table));
        $order = implode(', ', array_map(fn (string $c) => 't0.'.$this->d->quote($c), $this->orderColumns($table)));

        $sql = $this->d->select($cols, $this->tableSql($table).' AS t0', $where, $order, min($limit, (int) config('brain.db_connector.page_size', 1000)), $offset);

        return $this->db->select($sql, $bind);
    }

    /** True when the table's key is NOT unique within the scope. */
    public function hasDuplicateKeys(string $table): bool
    {
        $keys = $this->keyColumns($table);
        [$where, $bind] = $this->where($table, null);
        $q = array_map(fn ($c) => 't0.'.$this->d->quote($c), $keys);

        // GROUP BY / HAVING cannot ride the generic select(); append it in the
        // one position every engine accepts: after WHERE, before ORDER/LIMIT.
        $grouped = 'SELECT '.($this->d->family === Dialect::SQLSRV ? 'TOP (1) ' : '').implode(', ', $q)
            .' FROM '.$this->tableSql($table).' AS t0'.($where !== '' ? ' WHERE '.$where : '')
            .' GROUP BY '.implode(', ', $q).' HAVING COUNT(*) > 1'
            .($this->d->family === Dialect::SQLSRV ? '' : ' LIMIT 1');

        return $this->db->select($grouped, $bind) !== [];
    }

    /** Rows in scope where the watermark is NULL (they would never sync incrementally). */
    public function nullWatermarkCount(string $table): int
    {
        $w = (string) ($this->mapping['tables'][$table]['watermark_column'] ?? '');

        if ($w === '') {
            return 0;
        }

        $this->schema->requireColumn($table, $w);
        [$where, $bind] = $this->where($table, null);
        $cond = 't0.'.$this->d->quote($w).' IS NULL'.($where !== '' ? ' AND '.$where : '');

        return (int) ($this->db->select('SELECT COUNT(*) AS n FROM '.$this->tableSql($table).' AS t0 WHERE '.$cond, $bind)[0]['n'] ?? 0);
    }

    /** Highest watermark value in scope, used as the next checkpoint. */
    public function maxWatermark(string $table): ?string
    {
        $w = (string) ($this->mapping['tables'][$table]['watermark_column'] ?? '');

        if ($w === '') {
            return null;
        }

        $this->schema->requireColumn($table, $w);
        [$where, $bind] = $this->where($table, null);
        $sql = 'SELECT MAX(t0.'.$this->d->quote($w).') AS m FROM '.$this->tableSql($table).' AS t0'.($where !== '' ? ' WHERE '.$where : '');
        $v = $this->db->select($sql, $bind)[0]['m'] ?? null;

        return $v === null ? null : (string) $v;
    }

    /** Re-read the chosen source organization row (existence + name check). */
    public function sourceOrganization(): ?array
    {
        $o = (array) ($this->mapping['source_organization'] ?? []);

        if (empty($o['table']) || empty($o['pk_column']) || ! isset($o['value'])) {
            return null;
        }

        $this->schema->requireColumn($o['table'], $o['pk_column']);
        $cols = ['t0.'.$this->d->quote($o['pk_column']).' AS org_pk'];

        if (! empty($o['name_column'])) {
            $this->schema->requireColumn($o['table'], $o['name_column']);
            $cols[] = 't0.'.$this->d->quote($o['name_column']).' AS org_name';
        }

        $sql = $this->d->select($cols, $this->tableSql($o['table']).' AS t0', 't0.'.$this->d->quote($o['pk_column']).' = ?', '', 2);
        $rows = $this->db->select($sql, [$this->bindValue($o['table'], $o['pk_column'], (string) $o['value'])]);

        if (count($rows) !== 1) {
            return $rows === [] ? null : ['ambiguous' => true];
        }

        return ['pk' => (string) $rows[0]['org_pk'], 'name' => isset($rows[0]['org_name']) ? (string) $rows[0]['org_name'] : null];
    }

    /** @return array<int, string> */
    public function keyColumns(string $table): array
    {
        $t = $this->mapping['tables'][$table] ?? [];
        $keys = ($t['key_columns'] ?? []) !== [] ? $t['key_columns'] : $this->schema->primaryKey($table);

        if ($keys === []) {
            throw new ConnectorException('no_key', 'This table has no usable key.');
        }

        foreach ($keys as $k) {
            $this->schema->requireColumn($table, $k);
        }

        return $keys;
    }

    /**
     * Columns actually read: keys + chosen + mapped fields + watermark, never binary.
     *
     * @return array<int, string>
     */
    public function selectColumns(string $table): array
    {
        $t = $this->mapping['tables'][$table] ?? [];
        $cols = array_merge($this->keyColumns($table), (array) ($t['columns'] ?? []), array_values((array) ($t['fields'] ?? [])));

        if (! empty($t['watermark_column'])) {
            $cols[] = $t['watermark_column'];
        }

        if (($spec = $this->scopeCheck($table)) !== null) {
            $cols[] = $spec['column'];
        }

        $out = [];

        foreach (array_unique($cols) as $c) {
            $this->schema->requireColumn($table, $c);

            if ($this->schema->category($table, $c) !== 'binary') {
                $out[] = $c;
            }
        }

        return $out;
    }

    /**
     * The column/value a returned row must match EXACTLY. Databases compare text
     * with the column's collation (case/accent/padding-insensitive on many
     * engines), so `= 'ab'` can also return 'AB'. Rows are re-checked in PHP.
     *
     * @return array{column: string, value: string, category: string}|null
     */
    public function scopeCheck(string $table): ?array
    {
        $s = (array) ($this->mapping['tables'][$table]['scope'] ?? []);

        if (($s['type'] ?? null) !== 'column' || empty($s['column'])) {
            return null;
        }

        $value = $s['value'] ?? ($this->mapping['source_organization']['value'] ?? null);

        return $value === null ? null : ['column' => (string) $s['column'], 'value' => (string) $value, 'category' => $this->schema->category($table, (string) $s['column'])];
    }

    /** @return array<int, string> */
    private function orderColumns(string $table): array
    {
        $w = (string) ($this->mapping['tables'][$table]['watermark_column'] ?? '');

        return array_values(array_unique(array_merge($w !== '' ? [$w] : [], $this->keyColumns($table))));
    }

    /**
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function where(string $table, ?string $since): array
    {
        [$sql, $bind] = $this->buildScope($table);
        $parts = $sql !== '' ? [$sql] : [];

        $w = (string) ($this->mapping['tables'][$table]['watermark_column'] ?? '');

        if ($since !== null && $since !== '' && $w !== '') {
            $this->schema->requireColumn($table, $w);
            // >= : a row written in the same instant as the checkpoint must not
            // be skipped; re-reading it is harmless because ingestion is
            // idempotent on (table, key, content hash).
            $parts[] = 't0.'.$this->d->quote($w).' >= ?';
            $bind[] = $this->bindValue($table, $w, $since);
        }

        return [implode(' AND ', $parts), $bind];
    }

    /**
     * The scope predicate for one table, from the approved mapping.
     *
     * @return array{0: string, 1: array<int, mixed>}
     *
     * @throws ConnectorException when the table has no valid scope — never returns an empty "match all".
     */
    private function buildScope(string $table): array
    {
        $this->schema->requireTable($table);
        $t = $this->mapping['tables'][$table] ?? null;

        if ($t === null || ($t['enabled'] ?? false) !== true) {
            throw new ConnectorException('table_not_mapped', 'That table is not part of the approved mapping.');
        }

        $s = (array) ($t['scope'] ?? []);
        $single = ($this->mapping['mode'] ?? '') === 'single_tenant' && ($this->mapping['single_tenant_confirmed'] ?? false) === true;

        switch ($s['type'] ?? null) {
            case 'column':
                $col = (string) ($s['column'] ?? '');
                $this->schema->requireColumn($table, $col);
                $value = $s['value'] ?? ($this->mapping['source_organization']['value'] ?? null);

                if ($value === null || trim((string) $value) === '') {
                    throw new ConnectorException('unscoped_table', 'Refusing to read "'.$table.'": its organization filter value is empty.');
                }

                return ['t0.'.$this->d->quote($col).' = ?', [$this->bindValue($table, $col, (string) $value)]];

            case 'parent':
                $parent = (string) ($s['parent_table'] ?? '');
                $pt = $this->mapping['tables'][$parent] ?? null;

                if ($pt === null || ($pt['enabled'] ?? false) !== true || ($pt['scope']['type'] ?? null) !== 'column') {
                    throw new ConnectorException('unscoped_table', 'Refusing to read "'.$table.'": its parent table is not directly scoped.');
                }

                $this->schema->requireTable($parent);
                $join = [];

                foreach ($s['child_columns'] as $i => $cc) {
                    $this->schema->requireColumn($table, $cc);
                    $this->schema->requireColumn($parent, $s['parent_columns'][$i]);
                    $join[] = 'p0.'.$this->d->quote($s['parent_columns'][$i]).' = t0.'.$this->d->quote($cc);
                }

                $pcol = (string) $pt['scope']['column'];
                $this->schema->requireColumn($parent, $pcol);
                $pvalue = $pt['scope']['value'] ?? ($this->mapping['source_organization']['value'] ?? null);

                if ($pvalue === null || trim((string) $pvalue) === '') {
                    throw new ConnectorException('unscoped_table', 'Refusing to read "'.$table.'": its parent filter value is empty.');
                }

                $sql = 'EXISTS (SELECT 1 FROM '.$this->tableSql($parent).' AS p0 WHERE '.implode(' AND ', $join)
                    .' AND p0.'.$this->d->quote($pcol).' = ?)';

                return [$sql, [$this->bindValue($parent, $pcol, (string) $pvalue)]];

            case 'reference':
                if (($s['approved'] ?? false) !== true) {
                    throw new ConnectorException('unscoped_table', 'Refusing to read "'.$table.'": reference classification was not approved.');
                }

                return ['', []];

            case 'single_tenant':
                if (! $single) {
                    throw new ConnectorException('unscoped_table', 'Refusing to read "'.$table.'" without a filter: single-tenant mode is not confirmed.');
                }

                return ['', []];
        }

        throw new ConnectorException('unscoped_table', 'Refusing to read "'.$table.'": it has no organization scope.');
    }

    /** Bind with the column's own type so Postgres/SQL Server do not reject a text-vs-int comparison. */
    private function bindValue(string $table, string $column, string $value): int|string|float
    {
        return match ($this->schema->category($table, $column)) {
            'integer' => preg_match('/^-?\d{1,18}$/', $value) ? (int) $value : throw new ConnectorException('scope_value_type', 'The filter value does not fit the column type.'),
            'decimal' => is_numeric($value) ? (float) $value : throw new ConnectorException('scope_value_type', 'The filter value does not fit the column type.'),
            default => $value,
        };
    }

    private function tableSql(string $table): string
    {
        $this->schema->requireTable($table);

        return $this->d->table($table, $this->schema->schema);
    }
}
