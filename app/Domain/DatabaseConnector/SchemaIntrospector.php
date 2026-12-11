<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

/**
 * Reads table / column / key metadata from the engine's own catalogue, using
 * fixed, parameterised, read-only queries. It never reads row data.
 *
 * VERIFIED against real engines in the test suite: SQLite and MySQL/MariaDB-
 * family SQL is exercised where a server exists; PostgreSQL and SQL Server
 * catalogue queries are written to the information_schema / sys-catalog
 * standard but are marked unverified until run against a real server (see
 * DatabaseConnectorController::capabilities()).
 */
final class SchemaIntrospector
{
    public function __construct(private readonly ExternalDatabase $db, private readonly ?string $schema = null)
    {
    }

    public function discover(): SchemaSnapshot
    {
        $maxTables = (int) config('brain.db_connector.discovery_max_tables', 2000);
        $maxCols = (int) config('brain.db_connector.discovery_max_columns', 500);

        [$tables, $columns, $pks, $fks, $schema] = match ($this->db->dialect->family) {
            Dialect::SQLITE => $this->sqlite(),
            Dialect::MYSQL => $this->mysql(),
            Dialect::PGSQL => $this->information('public'),
            default => $this->information('dbo'),
        };

        $out = [];

        foreach (array_slice($tables, 0, $maxTables, true) as $name => $type) {
            $cols = [];

            foreach (array_slice($columns[$name] ?? [], 0, $maxCols) as $c) {
                $cols[$c['name']] = [
                    'type'     => $c['type'],
                    'category' => $this->db->dialect->category($c['data_type']),
                    'nullable' => $c['nullable'],
                    'position' => $c['position'],
                ];
            }

            $out[$name] = [
                'type'         => $type,
                'columns'      => $cols,
                'primary_key'  => array_values(array_filter($pks[$name] ?? [], fn ($c) => isset($cols[$c]))),
                'foreign_keys' => array_values($fks[$name] ?? []),
            ];
        }

        ksort($out);

        return SchemaSnapshot::make($out, $schema);
    }

    /** @return array{0: array<string,string>, 1: array, 2: array, 3: array, 4: ?string} */
    private function mysql(): array
    {
        $t = [];

        foreach ($this->db->select("SELECT table_name AS t, table_type AS tt FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type IN ('BASE TABLE','VIEW')") as $r) {
            $r = array_change_key_case($r);
            $t[(string) $r['t']] = strtoupper((string) $r['tt']) === 'VIEW' ? 'view' : 'table';
        }

        $cols = [];

        foreach ($this->db->select('SELECT table_name AS t, column_name AS c, data_type AS dt, column_type AS ct, is_nullable AS n, ordinal_position AS p, column_key AS k FROM information_schema.columns WHERE table_schema = DATABASE()') as $r) {
            $r = array_change_key_case($r);
            $cols[(string) $r['t']][] = ['name' => (string) $r['c'], 'type' => (string) $r['ct'], 'data_type' => (string) $r['dt'], 'nullable' => strtoupper((string) $r['n']) === 'YES', 'position' => (int) $r['p']];
        }

        $pks = [];
        $fks = [];

        foreach ($this->db->select('SELECT table_name AS t, constraint_name AS cn, column_name AS c, referenced_table_name AS rt, referenced_column_name AS rcol, ordinal_position AS p FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND (constraint_name = \'PRIMARY\' OR referenced_table_name IS NOT NULL)') as $r) {
            $r = array_change_key_case($r);
            $this->collect($pks, $fks, $r);
        }

        return [$t, $cols, $this->orderPk($pks), $this->finishFks($fks), null];
    }

    /** PostgreSQL and SQL Server share the information_schema layout. */
    private function information(string $defaultSchema): array
    {
        $schema = $this->schema ?: $defaultSchema;
        $t = [];

        foreach ($this->db->select("SELECT table_name AS t, table_type AS tt FROM information_schema.tables WHERE table_schema = ? AND table_type IN ('BASE TABLE','VIEW')", [$schema]) as $r) {
            $t[(string) $r['t']] = strtoupper((string) $r['tt']) === 'VIEW' ? 'view' : 'table';
        }

        $cols = [];

        foreach ($this->db->select('SELECT table_name AS t, column_name AS c, data_type AS dt, data_type AS ct, is_nullable AS n, ordinal_position AS p FROM information_schema.columns WHERE table_schema = ?', [$schema]) as $r) {
            $cols[(string) $r['t']][] = ['name' => (string) $r['c'], 'type' => (string) $r['ct'], 'data_type' => (string) $r['dt'], 'nullable' => strtoupper((string) $r['n']) === 'YES', 'position' => (int) $r['p']];
        }

        $pks = [];
        $fks = [];

        foreach ($this->db->select("SELECT kcu.table_name AS t, tc.constraint_name AS cn, kcu.column_name AS c, NULL AS rt, NULL AS rcol, kcu.ordinal_position AS p FROM information_schema.table_constraints tc JOIN information_schema.key_column_usage kcu ON tc.constraint_name = kcu.constraint_name AND tc.table_schema = kcu.table_schema AND tc.table_name = kcu.table_name WHERE tc.constraint_type = 'PRIMARY KEY' AND tc.table_schema = ?", [$schema]) as $r) {
            $r['cn'] = 'PRIMARY';
            $this->collect($pks, $fks, $r);
        }

        $fkSql = $this->db->dialect->family === Dialect::SQLSRV
            ? 'SELECT OBJECT_NAME(fkc.parent_object_id) AS t, fk.name AS cn, pc.name AS c, OBJECT_NAME(fkc.referenced_object_id) AS rt, rcc.name AS rcol, fkc.constraint_column_id AS p FROM sys.foreign_key_columns fkc JOIN sys.foreign_keys fk ON fk.object_id = fkc.constraint_object_id JOIN sys.columns pc ON pc.object_id = fkc.parent_object_id AND pc.column_id = fkc.parent_column_id JOIN sys.columns rcc ON rcc.object_id = fkc.referenced_object_id AND rcc.column_id = fkc.referenced_column_id WHERE SCHEMA_NAME(fk.schema_id) = ?'
            : "SELECT kcu.table_name AS t, kcu.constraint_name AS cn, kcu.column_name AS c, rkcu.table_name AS rt, rkcu.column_name AS rcol, kcu.ordinal_position AS p FROM information_schema.referential_constraints rc JOIN information_schema.key_column_usage kcu ON kcu.constraint_name = rc.constraint_name AND kcu.constraint_schema = rc.constraint_schema JOIN information_schema.key_column_usage rkcu ON rkcu.constraint_name = rc.unique_constraint_name AND rkcu.constraint_schema = rc.unique_constraint_schema AND rkcu.ordinal_position = kcu.position_in_unique_constraint WHERE kcu.table_schema = ?";

        foreach ($this->db->select($fkSql, [$schema]) as $r) {
            $this->collect($pks, $fks, $r);
        }

        return [$t, $cols, $this->orderPk($pks), $this->finishFks($fks), $schema];
    }

    private function sqlite(): array
    {
        $t = [];
        $cols = [];
        $pks = [];
        $fks = [];

        foreach ($this->db->select("SELECT name AS t, type AS tt FROM sqlite_master WHERE type IN ('table','view') AND name NOT LIKE 'sqlite_%'") as $r) {
            $t[(string) $r['t']] = $r['tt'] === 'view' ? 'view' : 'table';
        }

        foreach (array_keys($t) as $table) {
            foreach ($this->db->select('SELECT cid AS p, name AS c, type AS dt, "notnull" AS nn, pk AS k FROM pragma_table_info(?)', [$table]) as $r) {
                $cols[$table][] = ['name' => (string) $r['c'], 'type' => (string) $r['dt'], 'data_type' => (string) $r['dt'], 'nullable' => ! (int) $r['nn'] && ! (int) $r['k'], 'position' => (int) $r['p']];

                if ((int) $r['k'] > 0) {
                    $pks[$table][(int) $r['k']] = (string) $r['c'];
                }
            }

            foreach ($this->db->select('SELECT id AS cn, seq AS p, "table" AS rt, "from" AS c, "to" AS rcol FROM pragma_foreign_key_list(?)', [$table]) as $r) {
                $this->collect($pks, $fks, ['t' => $table, 'cn' => 'fk'.$r['cn'], 'c' => $r['c'], 'rt' => $r['rt'], 'rcol' => $r['rcol'], 'p' => (int) $r['p'] + 1], true);
            }
        }

        foreach ($pks as $table => $list) {
            ksort($list);
            $pks[$table] = array_values($list);
        }

        return [$t, $cols, $pks, $this->finishFks($fks), null];
    }

    /** @param array<string, mixed> $r */
    private function collect(array &$pks, array &$fks, array $r, bool $fkOnly = false): void
    {
        $table = (string) $r['t'];

        if (! $fkOnly && ($r['cn'] ?? null) === 'PRIMARY' && empty($r['rt'])) {
            $pks[$table][(int) $r['p']] = (string) $r['c'];

            return;
        }

        if (! empty($r['rt'])) {
            $fks[$table][(string) $r['cn']]['columns'][(int) $r['p']] = (string) $r['c'];
            $fks[$table][(string) $r['cn']]['ref_columns'][(int) $r['p']] = (string) ($r['rcol'] ?? '');
            $fks[$table][(string) $r['cn']]['ref_table'] = (string) $r['rt'];
            $fks[$table][(string) $r['cn']]['name'] = (string) $r['cn'];
        }
    }

    /** @param array<string, array<int, string>> $pks */
    private function orderPk(array $pks): array
    {
        foreach ($pks as $t => $list) {
            ksort($list);
            $pks[$t] = array_values($list);
        }

        return $pks;
    }

    private function finishFks(array $fks): array
    {
        $out = [];

        foreach ($fks as $table => $byName) {
            foreach ($byName as $fk) {
                ksort($fk['columns']);
                ksort($fk['ref_columns']);
                $fk['columns'] = array_values($fk['columns']);
                $fk['ref_columns'] = array_values($fk['ref_columns']);
                $out[$table][] = $fk;
            }
        }

        return $out;
    }
}
