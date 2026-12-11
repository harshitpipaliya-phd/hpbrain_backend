<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

/**
 * Step 2 of the wizard: which organizations does this database hold?
 *
 * Everything here is a SUGGESTION. Heuristics (column names, FK targets) rank
 * candidates for the user; they never decide. The user picks the exact source
 * organization row, and the mapping stores its primary-key value — an
 * organization is never inferred from a name.
 */
final class OrganizationDiscovery
{
    /** Normalised (lower-case, no separators) names that usually carry an organization key. */
    private const TENANT_COLUMN_EXACT = [
        'organizationid', 'organisationid', 'orgid', 'instituteid', 'institutionid', 'tenantid',
        'schoolid', 'collegeid', 'universityid', 'companyid', 'customerid', 'clientid', 'businessid',
        'accountid', 'orgcode', 'institutecode', 'schoolcode', 'tenantcode', 'companycode',
    ];

    private const ORG_TABLE_HINTS = [
        'organizations', 'organisations', 'organization', 'organisation', 'orgs', 'institutes', 'institute',
        'institutedetail', 'institutions', 'institution', 'tenants', 'tenant', 'schools', 'school', 'colleges',
        'college', 'universities', 'companies', 'company', 'customers', 'clients', 'businesses', 'accounts',
    ];

    public function __construct(private readonly SchemaSnapshot $schema)
    {
    }

    /**
     * Tables that look like an organization register, best first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function organizationTables(): array
    {
        $referenced = [];

        foreach ($this->schema->tables as $table => $meta) {
            foreach ((array) ($meta['foreign_keys'] ?? []) as $fk) {
                foreach ((array) $fk['columns'] as $col) {
                    if ($this->isTenantColumnName($col)) {
                        $referenced[(string) $fk['ref_table']] = ($referenced[(string) $fk['ref_table']] ?? 0) + 1;
                    }
                }
            }
        }

        $out = [];

        foreach ($this->schema->tables as $table => $meta) {
            $score = 0;
            $reasons = [];
            $norm = $this->norm($table);

            if (in_array($norm, self::ORG_TABLE_HINTS, true)) {
                $score += 3;
                $reasons[] = 'name_matches';
            }

            if (isset($referenced[$table])) {
                $score += 4;
                $reasons[] = 'referenced_by_org_columns';
            }

            if ($score === 0 || count($this->schema->primaryKey($table)) !== 1 && $this->guessPk($table) === null) {
                continue;
            }

            $pk = $this->schema->primaryKey($table)[0] ?? $this->guessPk($table);
            $out[] = [
                'table'       => $table,
                'pk_column'   => $pk,
                'name_column' => $this->guessNameColumn($table),
                'score'       => $score,
                'reasons'     => $reasons,
            ];
        }

        usort($out, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['table'], $b['table']));

        return $out;
    }

    /**
     * Columns that may scope a table to one organization.
     *
     * @return array<int, array<string, mixed>> best first
     */
    public function tenantColumns(string $table): array
    {
        $fkTargets = [];

        foreach ($this->schema->foreignKeys($table) as $fk) {
            foreach ((array) $fk['columns'] as $i => $col) {
                $fkTargets[$col] = ['ref_table' => $fk['ref_table'], 'ref_column' => $fk['ref_columns'][$i] ?? null];
            }
        }

        $orgTables = array_column($this->organizationTables(), 'table');
        $out = [];

        foreach ($this->schema->tables[$table]['columns'] ?? [] as $col => $meta) {
            $nameMatch = $this->isTenantColumnName($col);
            $fkToOrg = isset($fkTargets[$col]) && in_array($fkTargets[$col]['ref_table'], $orgTables, true);

            if (! $nameMatch && ! $fkToOrg) {
                continue;
            }

            $out[] = [
                'column'     => $col,
                'category'   => $meta['category'],
                'confidence' => $fkToOrg ? 'high' : 'medium',
                'reason'     => $fkToOrg ? 'foreign_key_to_organization_table' : 'column_name',
                'ref_table'  => $fkTargets[$col]['ref_table'] ?? null,
            ];
        }

        usort($out, fn ($a, $b) => ($b['confidence'] === 'high') <=> ($a['confidence'] === 'high'));

        return $out;
    }

    /**
     * Bounded, read-only list of organization rows for the user to choose from.
     *
     * @return array<string, mixed>
     */
    public function listOrganizations(ExternalDatabase $db, string $table, string $pkColumn, ?string $nameColumn, ?string $search, int $limit = 0): array
    {
        $this->schema->requireColumn($table, $pkColumn);

        // This endpoint reads WITHOUT a mapping, so it is confined to what an
        // organization register looks like: the table's own single-column key,
        // a non-sensitive text name, and a table that is not itself owned by an
        // organization (a students/orders table is not a register).
        $isRegister = in_array($table, array_column($this->organizationTables(), 'table'), true);

        if (! $isRegister && $this->tenantColumns($table) !== []) {
            throw new ConnectorException('not_an_organization_table', 'That table holds organization-owned records, not an organization list.');
        }

        if ($this->schema->primaryKey($table) !== [$pkColumn]) {
            throw new ConnectorException('invalid_organization_key', 'The identifier column must be the table\'s single-column primary key.');
        }

        if ($nameColumn !== null && $nameColumn !== '') {
            $this->schema->requireColumn($table, $nameColumn);

            if (Masker::isSecret($nameColumn) || Masker::isPersonal($nameColumn) || Masker::isSecret($pkColumn) || Masker::isPersonal($pkColumn)
                || $this->schema->category($table, $nameColumn) !== 'string') {
                throw new ConnectorException('invalid_organization_name', 'That column cannot be used as an organization name.');
            }
        } else {
            $nameColumn = null;
        }

        $limit = $limit > 0 ? min($limit, 200) : (int) config('brain.db_connector.org_discovery_limit', 100);
        $d = $db->dialect;
        $t = $d->table($table, $this->schema->schema);
        $cols = [$d->quote($pkColumn).' AS org_pk'];
        $where = '';
        $bind = [];

        if ($nameColumn !== null) {
            $cols[] = $d->quote($nameColumn).' AS org_name';

            if ($search !== null && trim($search) !== '' && $this->schema->category($table, $nameColumn) === 'string') {
                $where = 'LOWER('.$d->quote($nameColumn).') LIKE ?';
                $bind[] = '%'.preg_replace('/([!%_\[\]])/', '!$1', mb_strtolower(trim($search))).'%';
                $where .= " ESCAPE '!'";
            }
        }

        $rows = $db->select($d->select($cols, $t, $where, $nameColumn !== null ? $d->quote($nameColumn) : $d->quote($pkColumn), $limit + 1), $bind);
        $truncated = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        $orgs = array_map(fn ($r) => [
            'value' => (string) $r['org_pk'],
            'name'  => $nameColumn !== null ? (string) ($r['org_name'] ?? '') : null,
        ], $rows);

        // Same normalised name on more than one row: the UI must make the user
        // choose by identifier, never by name.
        $seen = [];

        foreach ($orgs as $o) {
            $k = $this->norm((string) $o['name']);
            $seen[$k] = ($seen[$k] ?? 0) + 1;
        }

        foreach ($orgs as &$o) {
            $o['similar_name_count'] = $o['name'] === null || $o['name'] === '' ? 0 : $seen[$this->norm((string) $o['name'])] - 1;
        }
        unset($o);

        return ['table' => $table, 'pk_column' => $pkColumn, 'name_column' => $nameColumn, 'organizations' => $orgs, 'truncated' => $truncated];
    }

    /**
     * For one chosen organization, which other tables hold rows for it (counts
     * are bounded to tables with a discovered tenant-column candidate).
     *
     * @return array<int, array<string, mixed>>
     */
    public function relatedCounts(ExternalDatabase $db, string $orgValue, int $maxTables = 25): array
    {
        $out = [];
        $d = $db->dialect;

        foreach ($this->schema->tables as $table => $meta) {
            if (count($out) >= $maxTables) {
                break;
            }

            $cands = $this->tenantColumns($table);

            if ($cands === []) {
                continue;
            }

            $col = $cands[0]['column'];
            $cat = $this->schema->category($table, $col);
            $value = in_array($cat, ['integer', 'decimal'], true) ? (is_numeric($orgValue) ? $orgValue + 0 : null) : $orgValue;

            if ($value === null) {
                continue;
            }

            try {
                $rows = $db->select('SELECT COUNT(*) AS n FROM '.$d->table($table, $this->schema->schema).' WHERE '.$d->quote($col).' = ?', [$value]);
                $out[] = ['table' => $table, 'column' => $col, 'rows' => (int) ($rows[0]['n'] ?? 0)];
            } catch (ConnectorException) {
                $out[] = ['table' => $table, 'column' => $col, 'rows' => null];
            }
        }

        return $out;
    }

    /**
     * Row counts of every discovered organization register, for the
     * "this database really is single-tenant" plausibility check.
     *
     * @return array<string, int>
     */
    public function registerRowCounts(ExternalDatabase $db): array
    {
        $out = [];

        foreach ($this->organizationTables() as $t) {
            $rows = $db->select('SELECT COUNT(*) AS n FROM '.$db->dialect->table($t['table'], $this->schema->schema));
            $out[$t['table']] = (int) ($rows[0]['n'] ?? 0);
        }

        return $out;
    }

    public function isTenantColumnName(string $column): bool
    {
        $n = $this->norm($column);

        return in_array($n, self::TENANT_COLUMN_EXACT, true)
            || (bool) preg_match('/^(org|organization|organisation|institute|institution|tenant|school|college|company|customer|client)(id|code|uuid|ref)$/', $n);
    }

    private function norm(string $s): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]/i', '', $s));
    }

    private function guessPk(string $table): ?string
    {
        foreach (['id', 'ID', 'Id', $table.'_id', 'code'] as $c) {
            if ($this->schema->hasColumn($table, $c)) {
                return $c;
            }
        }

        return null;
    }

    private function guessNameColumn(string $table): ?string
    {
        $cols = $this->schema->columnNames($table);

        foreach (['name', 'organization_name', 'organisation_name', 'institute_name', 'school_name', 'company_name', 'title'] as $c) {
            foreach ($cols as $col) {
                if (strcasecmp($col, $c) === 0 && $this->schema->category($table, $col) === 'string') {
                    return $col;
                }
            }
        }

        foreach ($cols as $col) {
            if (preg_match('/name$/i', $col) && $this->schema->category($table, $col) === 'string') {
                return $col;
            }
        }

        return null;
    }
}
