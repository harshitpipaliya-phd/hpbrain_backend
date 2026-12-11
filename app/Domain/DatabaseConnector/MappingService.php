<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

use App\Repositories\DbConnectionRepository;

/**
 * Save / validate / preview / approve the Organization Data Mapping.
 *
 * APPROVAL IS BOUND TO WHAT WAS SEEN. approve() accepts only the hash of the
 * exact mapping the user previewed. Any later edit changes the hash, drops the
 * connection back to "draft", and sync refuses to run until it is previewed and
 * approved again.
 */
final class MappingService
{
    private const MAX_PREVIEW_TABLES = 40;

    public function __construct(
        private readonly ConnectorService $connector,
        private readonly DbConnectionRepository $connections,
        private readonly MappingValidator $validator,
    ) {
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public function save(string $tenantId, string $id, array $raw): array
    {
        $row = $this->connector->require($tenantId, $id);
        $schema = $this->snapshot($row);
        $mapping = Mapping::normalize($raw);

        if ($mapping['mode'] === 'multi_tenant' && ! empty($mapping['source_organization']['value'])) {
            $mapping = $this->recordOrganizationName($row, $schema, $mapping);
        }

        $this->connections->update($tenantId, $id, [
            'mapping' => $mapping, 'mapping_status' => 'draft', 'mapping_hash' => null,
            'approved_by' => null, 'approved_at' => null, 'sync_enabled' => 0,
        ]);

        return ['mapping' => $mapping, 'validation' => $this->validator->validate($mapping, $schema), 'mapping_hash' => Mapping::hash($mapping)];
    }

    /** @return array<string, mixed> */
    public function validate(string $tenantId, string $id): array
    {
        $row = $this->connector->require($tenantId, $id);
        $mapping = $this->mappingOf($row);

        return ['validation' => $this->validator->validate($mapping, $this->snapshot($row)), 'mapping_hash' => Mapping::hash($mapping)];
    }

    /**
     * Read-only preview. Every number comes from a scope-filtered query; the
     * sample rows are masked.
     *
     * @return array<string, mixed>
     */
    public function preview(string $tenantId, string $id): array
    {
        $row = $this->connector->require($tenantId, $id);
        $schema = $this->snapshot($row);
        $mapping = $this->mappingOf($row);
        $validation = $this->validator->validate($mapping, $schema);

        $out = [
            'mapping_hash' => Mapping::hash($mapping),
            'validation' => $validation,
            'source_organization' => null,
            'tables' => [],
            'errors' => [],
            'warnings' => $validation['warnings'],
            'approvable' => false,
        ];

        // A structurally invalid mapping reads nothing — not even a count.
        if (! $validation['valid']) {
            $out['errors'] = $validation['errors'];

            return $out;
        }

        $db = $this->connector->open($row);

        try {
            $reader = new ScopedReader($db, $schema, $mapping);
            $out['source_organization'] = $this->describeOrg($reader, $mapping, $out['errors']);

            if ($mapping['mode'] === 'single_tenant' && ! $this->singleTenantPlausible($db, $schema)) {
                $out['errors'][] = ['code' => 'single_tenant_multi_org', 'table' => null, 'message' => 'This database contains more than one organization, so it cannot be treated as single-tenant. Select the source organization instead.'];
            }

            if (count(Mapping::enabledTables($mapping)) > self::MAX_PREVIEW_TABLES) {
                $out['errors'][] = ['code' => 'preview_truncated', 'table' => null, 'message' => 'More than '.self::MAX_PREVIEW_TABLES.' tables are selected; every table must be previewed before approval. Select fewer tables.'];
            }
            $sampleN = (int) config('brain.db_connector.preview_sample_rows', 5);

            foreach (array_slice(Mapping::enabledTables($mapping), 0, self::MAX_PREVIEW_TABLES) as $table) {
                $t = $mapping['tables'][$table];
                $entry = [
                    'table' => $table, 'domain' => $t['domain'], 'filter' => $this->describeFilter($t, $mapping),
                    'scope_type' => $t['scope']['type'], 'count' => null, 'columns' => $reader->selectColumns($table),
                    'excluded_columns' => array_values(array_filter($t['columns'], fn ($c) => Masker::isSecret($c))),
                    'sample' => [], 'warnings' => [], 'errors' => [],
                    'sync_mode' => ! empty($t['watermark_column']) ? 'incremental' : 'full_refresh',
                ];

                try {
                    $entry['count'] = $reader->count($table);
                    $entry['sample'] = array_map([Masker::class, 'maskRow'], $reader->sample($table, $sampleN));

                    if ($reader->hasDuplicateKeys($table)) {
                        $entry['errors'][] = ['code' => 'duplicate_keys', 'message' => 'The chosen key is not unique within this organization\'s rows. Pick a unique key so records are not merged.'];
                    }

                    if (($n = $reader->nullWatermarkCount($table)) > 0) {
                        $entry['errors'][] = ['code' => 'watermark_has_nulls', 'message' => "{$n} rows have no value in the change-tracking column and would never sync incrementally. Choose another column or use full refresh."];
                    }

                    if ($entry['count'] > (int) config('brain.db_connector.max_rows_per_table')) {
                        $entry['warnings'][] = ['code' => 'row_cap', 'message' => 'This table exceeds the per-sync row cap; it will be read in several syncs.'];
                    }

                    if ($t['scope']['type'] === 'reference') {
                        $entry['warnings'][] = ['code' => 'reference_table', 'message' => 'Shared reference data — not filtered by organization.'];
                    }
                } catch (ConnectorException $e) {
                    $entry['errors'][] = ['code' => $e->errorCode, 'message' => $e->getMessage()];
                }

                foreach ($entry['errors'] as $e) {
                    $out['errors'][] = $e + ['table' => $table];
                }

                $out['tables'][] = $entry;
            }
        } finally {
            $db->close();
        }

        $out['approvable'] = $out['errors'] === [];

        $state = (array) ($row['sync_state'] ?? []);
        $state['last_preview'] = ['hash' => $out['mapping_hash'], 'ok' => $out['approvable'], 'at' => gmdate('Y-m-d H:i:s')];
        $this->connections->update($tenantId, $id, ['sync_state' => $state]);

        return $out;
    }

    /** @return array<string, mixed> */
    public function approve(string $tenantId, string $id, string $actorId, bool $confirmed, string $hash): array
    {
        $row = $this->connector->require($tenantId, $id);
        $mapping = $this->mappingOf($row);
        $schema = $this->snapshot($row);
        $current = Mapping::hash($mapping);

        if (! $confirmed) {
            throw new ConnectorException('confirmation_required', 'You must explicitly confirm the mapping before it can be approved.');
        }

        if (! hash_equals($current, $hash)) {
            throw new ConnectorException('mapping_changed', 'The mapping changed after it was previewed. Preview it again, then approve.', 409);
        }

        $validation = $this->validator->validate($mapping, $schema);

        if (! $validation['valid']) {
            throw new ConnectorException('mapping_invalid', 'The mapping has validation errors and cannot be approved.');
        }

        $state = (array) ($row['sync_state'] ?? []);
        $preview = (array) ($state['last_preview'] ?? []);

        if (($preview['hash'] ?? null) !== $current || ($preview['ok'] ?? false) !== true) {
            throw new ConnectorException('preview_required', 'Preview the data (with no blocking problems) before approving the mapping.');
        }

        $state['approved_fingerprint'] = $schema->fingerprintOf($this->involvedTables($mapping));

        return $this->connections->update($tenantId, $id, [
            'mapping_status' => 'approved', 'mapping_hash' => $current,
            'approved_by' => substr($actorId, 0, 64), 'approved_at' => gmdate('Y-m-d H:i:s'),
            'sync_state' => $state,
        ]) ?? [];
    }

    /** Tables whose structure the mapping depends on (enabled + parents + org table). @return array<int,string> */
    public function involvedTables(array $mapping): array
    {
        $tables = Mapping::enabledTables($mapping);

        foreach ($tables as $t) {
            if (! empty($mapping['tables'][$t]['scope']['parent_table'])) {
                $tables[] = $mapping['tables'][$t]['scope']['parent_table'];
            }
        }

        if (! empty($mapping['source_organization']['table'])) {
            $tables[] = $mapping['source_organization']['table'];
        }

        return array_values(array_unique($tables));
    }

    /** A database with an organization register of 2+ rows is not single-tenant. */
    public function singleTenantPlausible(ExternalDatabase $db, SchemaSnapshot $schema): bool
    {
        foreach ((new OrganizationDiscovery($schema))->registerRowCounts($db) as $n) {
            if ($n > 1) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function mappingOf(array $row): array
    {
        $m = $row['mapping'] ?? null;

        if (! is_array($m) || $m === []) {
            throw new ConnectorException('mapping_missing', 'No mapping has been saved for this connection yet.');
        }

        return Mapping::normalize($m);
    }

    private function snapshot(array $row): SchemaSnapshot
    {
        $s = $this->connector->snapshotOf($row);

        if ($s === null) {
            throw new ConnectorException('schema_not_discovered', 'Discover the schema first.');
        }

        return $s;
    }

    /** Look the chosen organization up and record its name beside its key. */
    private function recordOrganizationName(array $row, SchemaSnapshot $schema, array $mapping): array
    {
        $o = $mapping['source_organization'];

        if (empty($o['table']) || empty($o['pk_column']) || ! $schema->hasColumn($o['table'], $o['pk_column'])) {
            return $mapping; // the validator reports it
        }

        $db = $this->connector->open($row);

        try {
            $found = (new ScopedReader($db, $schema, $mapping))->sourceOrganization();
        } finally {
            $db->close();
        }

        $mapping['source_organization']['name'] = is_array($found) ? ($found['name'] ?? null) : null;

        return $mapping;
    }

    private function describeOrg(ScopedReader $reader, array $mapping, array &$errors): ?array
    {
        if ($mapping['mode'] === 'single_tenant') {
            return ['mode' => 'single_tenant', 'label' => 'Entire database (single-tenant, confirmed)'];
        }

        $o = $mapping['source_organization'];
        $found = $reader->sourceOrganization();

        if ($found === null || isset($found['ambiguous'])) {
            $errors[] = ['code' => 'source_org_not_found', 'table' => null, 'message' => 'The chosen source organization was not found (or its identifier is not unique).'];

            return null;
        }

        return ['mode' => 'multi_tenant', 'table' => $o['table'], 'pk_column' => $o['pk_column'], 'value' => $o['value'], 'name' => $found['name'] ?? $o['name']];
    }

    private function describeFilter(array $t, array $mapping): string
    {
        $s = $t['scope'];

        return match ($s['type']) {
            'column' => $s['column'].' = '.($s['value'] ?? $mapping['source_organization']['value']),
            'parent' => 'via '.$s['parent_table'].' ('.implode(', ', $s['child_columns']).' → '.implode(', ', $s['parent_columns']).')',
            'reference' => 'shared reference data (approved)',
            'single_tenant' => 'no filter (single-tenant database)',
            default => 'NONE',
        };
    }
}
