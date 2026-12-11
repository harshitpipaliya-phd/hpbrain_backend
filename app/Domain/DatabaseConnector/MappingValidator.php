<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

/**
 * Strict, structural validation of an Organization Data Mapping against the
 * discovered schema. Pure: no database access, so it is cheap to run on every
 * save, preview and sync.
 *
 * THE RULES (each is an error unless marked warning):
 *  - a source organization is chosen explicitly (table, pk, exact value), unless
 *    the user confirmed single-tenant mode;
 *  - every ENABLED table has exactly one explicit scope — column, parent,
 *    approved reference, or confirmed single-tenant — and nothing is inferred;
 *  - an empty filter value is never accepted, and never means "all rows";
 *  - a column scope value must be representable in the column's type;
 *  - a different scope value than the chosen organization's needs explicit
 *    confirmation (organization ids that differ per table are real, but they
 *    must never be silently assumed equal);
 *  - a parent scope must follow a REAL foreign key or a user-confirmed
 *    relationship, and the parent must itself be column-scoped;
 *  - every table needs a stable key (primary key or explicit unique key);
 *  - selected / mapped columns must exist and not be binary;
 *  - a watermark must be a date/time/integer column.
 */
final class MappingValidator
{
    /** @return array{valid: bool, errors: array<int, array<string,mixed>>, warnings: array<int, array<string,mixed>>} */
    public function validate(array $mapping, SchemaSnapshot $schema): array
    {
        $errors = [];
        $warnings = [];
        $err = function (string $code, string $message, ?string $table = null) use (&$errors): void {
            $errors[] = ['code' => $code, 'table' => $table, 'message' => $message];
        };
        $warn = function (string $code, string $message, ?string $table = null) use (&$warnings): void {
            $warnings[] = ['code' => $code, 'table' => $table, 'message' => $message];
        };

        $single = ($mapping['mode'] ?? '') === 'single_tenant';
        $org = (array) ($mapping['source_organization'] ?? []);

        if ($single) {
            if (($mapping['single_tenant_confirmed'] ?? false) !== true) {
                $err('single_tenant_unconfirmed', 'Single-tenant mode must be explicitly confirmed: this database holds only this organization\'s data.');
            }
        } else {
            $orgOk = ! empty($org['table']) && ! empty($org['pk_column']) && isset($org['value']) && $org['value'] !== '';

            if (! $orgOk) {
                $err('source_org_missing', 'Select the source organization (table, key column and exact identifier) before mapping tables.');
            } elseif (! $schema->hasColumn((string) $org['table'], (string) $org['pk_column'])) {
                $err('source_org_invalid', 'The source organization table or key column does not exist in the discovered schema.');
            } elseif (! $this->castable($schema->category((string) $org['table'], (string) $org['pk_column']), (string) $org['value'])) {
                $err('source_org_value_type', 'The source organization identifier does not fit the key column\'s type.');
            }

            if (! empty($org['name_column']) && ! empty($org['table']) && ! $schema->hasColumn((string) $org['table'], (string) $org['name_column'])) {
                $err('source_org_name_column', 'The organization name column does not exist.');
            }
        }

        $enabled = Mapping::enabledTables($mapping);

        if ($enabled === []) {
            $err('no_tables', 'Select at least one table to import.');
        }

        $roles = [];

        foreach ($enabled as $name) {
            $t = $mapping['tables'][$name];

            if (! $schema->hasTable($name)) {
                $err('unknown_table', 'A selected table no longer exists in the source schema.', $name);

                continue;
            }

            $this->columns($t, $name, $schema, $err, $warn);
            $this->scope($t, $name, $mapping, $schema, $single, $org, $err, $warn);
            $this->keys($t, $name, $schema, $err);

            if (! empty($t['watermark_column'])) {
                $w = (string) $t['watermark_column'];

                if (! $schema->hasColumn($name, $w)) {
                    $err('watermark_unknown', 'The change-tracking column does not exist.', $name);
                } elseif (! in_array($schema->category($name, $w), ['datetime', 'date', 'integer'], true)) {
                    $err('watermark_type', 'Incremental sync needs a date/time or integer change-tracking column.', $name);
                }
            } else {
                $warn('full_refresh', 'No change-tracking column: every sync re-reads this table (bounded) and updates only rows that changed.', $name);
            }

            if (in_array($t['domain'], ['academic', 'fees'], true)) {
                foreach (['subject', 'measure'] as $need) {
                    if (empty($t['fields'][$need])) {
                        $err('domain_fields_missing', "A {$t['domain']} table needs its \"{$need}\" column mapped so intelligence can use it.", $name);
                    }
                }

                $roles[$t['domain']][] = $name;
            }
        }

        foreach ($roles as $role => $tables) {
            if (count($tables) > 1) {
                $warn('duplicate_role', "More than one table is marked {$role}; Enterprise Brain uses a single {$role} dataset per organization.", $tables[0]);
            }
        }

        return ['valid' => $errors === [], 'errors' => $errors, 'warnings' => $warnings];
    }

    private function columns(array $t, string $name, SchemaSnapshot $schema, callable $err, callable $warn): void
    {
        $wanted = array_merge($t['columns'], array_values($t['fields']), $t['key_columns']);

        foreach (array_unique($wanted) as $c) {
            if (! $schema->hasColumn($name, $c)) {
                $err('unknown_column', 'The column "'.mb_substr(preg_replace('/[^\PC]/u', '', $c) ?? '', 0, 60).'" does not exist.', $name);
            } elseif ($schema->category($name, $c) === 'binary' && in_array($c, $t['columns'], true)) {
                $err('binary_column', 'Binary column "'.$c.'" cannot be imported.', $name);
            }
        }

        if ($t['columns'] === []) {
            $warn('all_columns', 'No columns were chosen; only the key and mapped fields will be imported.', $name);
        }
    }

    private function scope(array $t, string $name, array $mapping, SchemaSnapshot $schema, bool $single, array $org, callable $err, callable $warn): void
    {
        $s = $t['scope'];

        switch ($s['type']) {
            case null:
                $err('unscoped_table', 'This table has no organization scope. Choose its organization column, a parent relationship, an approved reference classification, or single-tenant mode.', $name);
                break;

            case 'column':
                $col = (string) ($s['column'] ?? '');

                if ($col === '' || ! $schema->hasColumn($name, $col)) {
                    $err('scope_column_missing', 'Choose a valid organization column for this table.', $name);
                    break;
                }

                $value = $s['value'] ?? ($org['value'] ?? null);

                if (! in_array($col, array_column((new OrganizationDiscovery($schema))->tenantColumns($name), 'column'), true)) {
                    $warn('scope_column_unrecognised', 'Column "'.mb_substr($col, 0, 60).'" does not look like an organization column (no matching name or foreign key to an organization table). Make sure it really identifies the organization.', $name);
                }

                if ($single && $value === null) {
                    $err('scope_value_missing', 'Enter the organization identifier value for this table.', $name);
                    break;
                }

                if ($value === null || trim((string) $value) === '') {
                    $err('scope_value_missing', 'The organization identifier value for this table is empty. An empty filter never means "all records".', $name);
                    break;
                }

                if (! $this->castable($schema->category($name, $col), (string) $value)) {
                    $err('scope_value_type', 'The identifier "'.mb_substr((string) $value, 0, 40).'" cannot be compared with column "'.$col.'" ('.$schema->category($name, $col).').', $name);
                }

                if (! $single && isset($org['value']) && $s['value'] !== null && (string) $s['value'] !== (string) $org['value'] && ! $s['value_confirmed']) {
                    $err('scope_value_differs', 'This table\'s identifier differs from the selected source organization. Confirm explicitly that they are the same organization.', $name);
                }

                if ($schema->category($name, $col) === 'string' && ! $single && is_numeric((string) $value)) {
                    $warn('scope_string_numeric', 'This column stores identifiers as text; the value is matched as text.', $name);
                }
                break;

            case 'parent':
                $parent = (string) ($s['parent_table'] ?? '');
                $child = $s['child_columns'];
                $pcols = $s['parent_columns'];

                if (! $schema->hasTable($parent) || $child === [] || count($child) !== count($pcols)) {
                    $err('relationship_invalid', 'The parent relationship is incomplete.', $name);
                    break;
                }

                foreach ($child as $c) {
                    if (! $schema->hasColumn($name, $c)) {
                        $err('relationship_invalid', 'A relationship column does not exist.', $name);

                        return;
                    }
                }

                foreach ($pcols as $c) {
                    if (! $schema->hasColumn($parent, $c)) {
                        $err('relationship_invalid', 'A parent relationship column does not exist.', $name);

                        return;
                    }
                }

                if (! $this->relationshipValid($mapping, $schema, $name, $child, $parent, $pcols)) {
                    $err('relationship_unconfirmed', 'This relationship is not a foreign key and has not been confirmed. Confirm it explicitly; matching column names alone are never trusted.', $name);
                }

                $p = $mapping['tables'][$parent] ?? null;

                if ($p === null || ($p['enabled'] ?? false) !== true || ($p['scope']['type'] ?? null) !== 'column') {
                    $err('parent_unscoped', 'The parent table must also be selected and scoped directly by an organization column.', $name);
                }
                break;

            case 'reference':
                if ((new OrganizationDiscovery($schema))->tenantColumns($name) !== []) {
                    $err('reference_has_org_column', 'This table has an organization column, so it cannot be treated as shared reference data. Scope it by that column instead.', $name);
                    break;
                }

                if ($s['approved'] !== true) {
                    $err('reference_unapproved', 'A table with no organization column may only be imported if you individually approve it as shared reference data.', $name);
                } else {
                    $warn('reference_table', 'Imported as shared reference data (not organization-specific).', $name);
                }
                break;

            case 'single_tenant':
                if (! $single || ($mapping['single_tenant_confirmed'] ?? false) !== true) {
                    $err('single_tenant_unconfirmed', 'Reading this table without a filter requires confirmed single-tenant mode.', $name);
                }
                break;
        }
    }

    private function keys(array $t, string $name, SchemaSnapshot $schema, callable $err): void
    {
        $keys = $t['key_columns'] !== [] ? $t['key_columns'] : $schema->primaryKey($name);

        if ($keys === []) {
            $err('no_key', 'This table has no primary key. Choose the column(s) that uniquely identify a row so re-imports do not create duplicates.', $name);

            return;
        }

        foreach ($keys as $k) {
            if (! $schema->hasColumn($name, $k)) {
                $err('unknown_column', 'A key column does not exist.', $name);
            }
        }
    }

    /** Foreign key present in the schema, or a relationship the user confirmed. */
    private function relationshipValid(array $mapping, SchemaSnapshot $schema, string $child, array $cc, string $parent, array $pc): bool
    {
        // Whatever the relationship's origin, the parent side must be the
        // parent's PRIMARY KEY. A join on a non-unique column would match child
        // rows belonging to other organizations.
        if ($schema->primaryKey($parent) !== $pc) {
            return false;
        }

        foreach ($schema->foreignKeys($child) as $fk) {
            if ($fk['ref_table'] === $parent && $fk['columns'] === $cc && $fk['ref_columns'] === $pc) {
                return true;
            }
        }

        foreach ((array) ($mapping['relationships'] ?? []) as $r) {
            if (($r['confirmed'] ?? false) === true && $r['child_table'] === $child && $r['parent_table'] === $parent && $r['child_columns'] === $cc && $r['parent_columns'] === $pc) {
                return true;
            }
        }

        return false;
    }

    /** Can this text be compared to a column of that type without guessing? */
    public function castable(string $category, string $value): bool
    {
        return match ($category) {
            'integer' => (bool) preg_match('/^-?\d{1,18}$/', $value),
            'decimal' => is_numeric($value),
            'binary' => false,
            default => $value !== '',
        };
    }
}
