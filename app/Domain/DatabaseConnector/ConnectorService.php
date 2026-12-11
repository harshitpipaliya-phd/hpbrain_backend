<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

use App\Repositories\DbConnectionRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Application service for connection lifecycle: test, save, discover, rotate
 * credentials, disconnect. Controllers stay thin; every read of a stored
 * connection goes through find(tenant, id), so the tenant is always in the query.
 */
final class ConnectorService
{
    public function __construct(
        private readonly DbConnectionRepository $connections,
        private readonly DriverRegistry $drivers,
        private readonly NetworkGuard $guard,
        private readonly CredentialVault $vault,
    ) {
    }

    public function drivers(): DriverRegistry
    {
        return $this->drivers;
    }

    /** Open the stored connection. Plaintext credentials live only in this call. */
    public function open(array $row): ExternalDatabase
    {
        $secret = $this->vault->open($row['secret_encrypted'] ?? null);
        $config = ConnectionConfig::fromStored($row, $secret, $this->drivers);

        return ExternalDatabase::open($config, $this->guard, $this->drivers);
    }

    /**
     * Test credentials that have not been saved (or saved ones, via test()).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function testInput(array $input): array
    {
        $config = ConnectionConfig::fromInput($input, $this->drivers);
        $db = ExternalDatabase::open($config, $this->guard, $this->drivers);

        try {
            return $this->probe($db);
        } finally {
            $db->close();
        }
    }

    /** @return array<string, mixed> */
    public function test(string $tenantId, string $id): array
    {
        $row = $this->require($tenantId, $id);

        try {
            $db = $this->open($row);
        } catch (ConnectorException $e) {
            $this->connections->update($tenantId, $id, [
                'status' => in_array($e->errorCode, ['auth_failed', 'credentials_unreadable', 'credentials_missing'], true) ? 'credentials_invalid' : 'failed',
                'status_message' => $e->getMessage(),
                'last_tested_at' => gmdate('Y-m-d H:i:s'),
            ]);

            throw $e;
        }

        try {
            $result = $this->probe($db);
        } finally {
            $db->close();
        }

        $this->connections->update($tenantId, $id, ['status' => 'connected', 'status_message' => null, 'last_tested_at' => gmdate('Y-m-d H:i:s')]);

        return $result;
    }

    /**
     * Save a new connection. Credentials are tested first: an unusable
     * connection is never stored as if it were healthy.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(string $tenantId, string $actorId, array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 150) {
            throw new ConnectorException('invalid_name', 'Enter a connection name (up to 150 characters).');
        }

        if ($this->connections->nameTaken($tenantId, $name)) {
            throw new ConnectorException('name_taken', 'A connection with that name already exists for this organization.', 409);
        }

        if (count($this->connections->list($tenantId)) >= 25) {
            throw new ConnectorException('connection_limit', 'This organization has reached the maximum number of connections.', 409);
        }

        $config = ConnectionConfig::fromInput($input, $this->drivers);
        $db = ExternalDatabase::open($config, $this->guard, $this->drivers);

        try {
            $probe = $this->probe($db);
        } finally {
            $db->close();
        }

        $row = $this->connections->create($tenantId, [
            'name'             => $name,
            'driver'           => $config->driver,
            'host'             => $config->host,
            'port'             => $config->port,
            'database_name'    => $config->database,
            'schema_name'      => $config->schema,
            'username_hint'    => $this->vault->hint($config->username),
            'secret_encrypted' => $this->vault->seal($config->secret()),
            'options'          => $this->storedOptions($config),
            'status'           => 'connected',
            'created_by'       => $actorId,
        ]);

        $this->connections->update($tenantId, $row['id'], ['last_tested_at' => gmdate('Y-m-d H:i:s')]);

        return ['connection' => $this->connections->find($tenantId, $row['id']), 'test' => $probe];
    }

    /**
     * Update non-secret settings, and/or rotate credentials. A connection whose
     * target (host/db/driver) changed loses its discovered schema and approval:
     * a mapping approved against one database must never run against another.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $tenantId, string $id, array $input): array
    {
        $row = $this->require($tenantId, $id);
        $fields = [];

        if (isset($input['name'])) {
            $name = trim((string) $input['name']);

            if ($name === '' || mb_strlen($name) > 150) {
                throw new ConnectorException('invalid_name', 'Enter a connection name (up to 150 characters).');
            }

            if ($this->connections->nameTaken($tenantId, $name, $id)) {
                throw new ConnectorException('name_taken', 'A connection with that name already exists for this organization.', 409);
            }

            $fields['name'] = $name;
        }

        // The stored secret must never follow a changed destination: it would be
        // sent to whatever server the new address points at.
        $moves = ['driver' => 'driver', 'host' => 'host', 'port' => 'port', 'database' => 'database_name', 'schema' => 'schema_name'];

        foreach ($moves as $in => $col) {
            if (array_key_exists($in, $input) && (string) $input[$in] !== (string) ($row[$col] ?? '')) {
                if (empty($input['password']) || empty($input['username'])) {
                    throw new ConnectorException('credentials_required', 'Changing the server or database requires re-entering the username and password.');
                }
            }
        }

        if (array_key_exists('options', $input) && json_encode((array) $input['options']) !== json_encode((array) ($row['options'] ?? [])) && (empty($input['password']) || empty($input['username']))) {
            throw new ConnectorException('credentials_required', 'Changing connection options requires re-entering the username and password.');
        }

        $targetKeys = ['driver', 'host', 'port', 'database', 'schema', 'options'];
        $touchesTarget = (bool) array_intersect(array_keys($input), $targetKeys);
        $rotates = ! empty($input['password']) || ! empty($input['username']);

        if ($touchesTarget || $rotates) {
            $secret = $this->vault->open($row['secret_encrypted'] ?? null);
            $merged = [
                'driver'   => $input['driver'] ?? $row['driver'],
                'host'     => $input['host'] ?? $row['host'],
                'port'     => $input['port'] ?? $row['port'],
                'database' => $input['database'] ?? $row['database_name'],
                'schema'   => array_key_exists('schema', $input) ? $input['schema'] : $row['schema_name'],
                'username' => ! empty($input['username']) ? $input['username'] : $secret['username'],
                'password' => ! empty($input['password']) ? $input['password'] : $secret['password'],
                'options'  => $input['options'] ?? ($row['options'] ?? []),
            ];

            $config = ConnectionConfig::fromInput($merged, $this->drivers);
            $db = ExternalDatabase::open($config, $this->guard, $this->drivers);

            try {
                $this->probe($db);
            } finally {
                $db->close();
            }

            $fields += [
                'driver' => $config->driver, 'host' => $config->host, 'port' => $config->port,
                'database_name' => $config->database, 'schema_name' => $config->schema,
                'username_hint' => $this->vault->hint($config->username),
                'secret_encrypted' => $this->vault->seal($config->secret()),
                'options' => $this->storedOptions($config),
                'status' => 'connected', 'status_message' => null, 'last_tested_at' => gmdate('Y-m-d H:i:s'),
            ];

            $moved = $config->driver !== $row['driver'] || $config->host !== $row['host'] || (int) $config->port !== (int) $row['port']
                || $config->database !== $row['database_name'] || $config->schema !== $row['schema_name'];

            if ($moved) {
                $fields += [
                    'schema_snapshot' => null, 'schema_fingerprint' => null, 'schema_discovered_at' => null,
                    'mapping_status' => $row['mapping'] ? 'needs_review' : 'none', 'mapping_hash' => null,
                    'approved_by' => null, 'approved_at' => null, 'sync_state' => null, 'sync_enabled' => 0,
                ];
            }
        }

        return $this->connections->update($tenantId, $id, $fields) ?? [];
    }

    /**
     * Discover (or refresh) the schema. Reads catalogue metadata only.
     *
     * @return array<string, mixed>
     */
    public function discover(string $tenantId, string $id): array
    {
        $row = $this->require($tenantId, $id);
        $db = $this->open($row);

        try {
            $snapshot = (new SchemaIntrospector($db, $row['schema_name'] ?? null))->discover();
        } finally {
            $db->close();
        }

        $drift = null;

        if (! empty($row['schema_fingerprint']) && $row['schema_fingerprint'] !== $snapshot->fingerprint()) {
            $drift = true;
        }

        $this->connections->update($tenantId, $id, [
            'schema_snapshot' => $snapshot->toArray(),
            'schema_fingerprint' => $snapshot->fingerprint(),
            'schema_discovered_at' => gmdate('Y-m-d H:i:s'),
            'status' => 'connected', 'status_message' => null,
        ]);

        return ['snapshot' => $snapshot, 'schema_changed' => $drift];
    }

    /** Remove the stored secret and stop syncing. Imported records are kept. */
    public function disconnect(string $tenantId, string $id): void
    {
        $this->require($tenantId, $id);

        $this->connections->update($tenantId, $id, [
            'secret_encrypted' => null, 'status' => 'disconnected', 'status_message' => 'Disconnected. Re-enter credentials to reconnect.',
            'sync_enabled' => 0, 'is_active' => 0,
        ]);

        DB::table('hpbrain_data_sources')->where('tenant_id', $tenantId)
            ->where('source_key', 'like', 'dbc:'.$id.':%')->update(['is_active' => 0]);
    }

    /** @return array<string, mixed> */
    public function require(string $tenantId, string $id): array
    {
        $row = $this->connections->find($tenantId, $id);

        if ($row === null) {
            throw new ConnectorException('connection_not_found', 'Connection not found.', 404);
        }

        return $row;
    }

    public function snapshotOf(array $row): ?SchemaSnapshot
    {
        $snap = $row['schema_snapshot'] ?? null;

        return is_array($snap) && $snap !== [] ? SchemaSnapshot::fromArray($snap) : null;
    }

    /** @return array<string, mixed> */
    private function probe(ExternalDatabase $db): array
    {
        $warnings = [];

        if (! $db->readOnlySession) {
            $warnings[] = 'The server did not confirm a read-only session. Enterprise Brain only issues SELECT statements, but use a SELECT-only database user.';
        }

        if ($w = $db->writePrivilegeWarning()) {
            $warnings[] = $w;
        }

        $tables = (new SchemaIntrospector($db))->discover();

        return [
            'ok' => true,
            'driver' => $db->driver,
            'read_only_session' => $db->readOnlySession,
            'table_count' => count($tables->tables),
            'warnings' => $warnings,
        ];
    }

    /** @return array<string, mixed> */
    private function storedOptions(ConnectionConfig $c): array
    {
        // CA certificate text is public material, but is kept out of API output.
        return $c->options;
    }

    /** Safe, secret-free log line. */
    public static function log(string $event, array $context = []): void
    {
        Log::info('db_connector.'.$event, array_diff_key($context, array_flip(['password', 'secret', 'username', 'dsn'])));
    }
}
