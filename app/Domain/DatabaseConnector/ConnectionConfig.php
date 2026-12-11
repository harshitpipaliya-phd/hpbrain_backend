<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

/**
 * A validated, in-memory description of an external database connection.
 *
 * Built ONLY through fromInput(), which treats every field as hostile. It holds
 * the plaintext secret for the shortest possible time — constructed, used to
 * open a PDO handle, discarded — and is never serialised, logged or returned.
 * __debugInfo hides the secret from var_dump / exception traces.
 */
final class ConnectionConfig
{
    public const SSL_MODES = ['disabled', 'preferred', 'required', 'verify'];

    /**
     * @param  array<string, mixed>  $options  allowlisted driver options
     */
    private function __construct(
        public readonly string $driver,
        public readonly ?string $host,
        public readonly ?int $port,
        public readonly string $database,
        public readonly ?string $schema,
        public readonly string $username,
        private readonly string $password,
        public readonly array $options,
    ) {
    }

    /** @param array<string, mixed> $in */
    public static function fromInput(array $in, DriverRegistry $drivers): self
    {
        $driver = strtolower(trim((string) ($in['driver'] ?? '')));
        $drivers->assertAvailable($driver);

        $isFile = $driver === 'sqlite';
        $database = trim((string) ($in['database'] ?? ''));

        if ($database === '' || strlen($database) > 255 || preg_match('/[\x00-\x1F]/', $database)) {
            throw new ConnectorException('invalid_database', 'Enter the database name.');
        }

        $host = null;
        $port = null;

        if (! $isFile) {
            $host = trim((string) ($in['host'] ?? ''));
            $port = isset($in['port']) && $in['port'] !== '' ? (int) $in['port'] : $drivers->defaultPort($driver);

            if ($host === '' || $port === null || $port < 1 || $port > 65535) {
                throw new ConnectorException('invalid_host', 'Enter a valid host and port.');
            }

            if (! preg_match('/^[A-Za-z0-9_.\-]{1,128}$/', $database)) {
                throw new ConnectorException('invalid_database', 'The database name may only contain letters, digits, underscore, dot and hyphen.');
            }
        }

        $schema = isset($in['schema']) && trim((string) $in['schema']) !== '' ? trim((string) $in['schema']) : null;

        if ($schema !== null && ! preg_match('/^[A-Za-z0-9_$\-]{1,128}$/', $schema)) {
            throw new ConnectorException('invalid_schema', 'The schema name contains unsupported characters.');
        }

        $username = (string) ($in['username'] ?? '');
        $password = (string) ($in['password'] ?? '');

        if (! $isFile && ($username === '' || strlen($username) > 128 || preg_match('/[\x00-\x1F;]/', $username))) {
            throw new ConnectorException('invalid_username', 'Enter the database username.');
        }

        if (strlen($password) > 512 || str_contains($password, "\0")) {
            throw new ConnectorException('invalid_password', 'The password is not valid.');
        }

        return new self($driver, $host, $port, $database, $schema, $username, $password, self::cleanOptions($driver, (array) ($in['options'] ?? [])));
    }

    /** Rebuild from storage: same validation, secret supplied by the vault. */
    public static function fromStored(array $row, array $secret, DriverRegistry $drivers): self
    {
        return self::fromInput([
            'driver'   => $row['driver'],
            'host'     => $row['host'],
            'port'     => $row['port'],
            'database' => $row['database_name'],
            'schema'   => $row['schema_name'],
            'username' => $secret['username'] ?? '',
            'password' => $secret['password'] ?? '',
            'options'  => is_array($row['options'] ?? null) ? $row['options'] : (json_decode((string) ($row['options'] ?? ''), true) ?: []),
        ], $drivers);
    }

    public function password(): string
    {
        return $this->password;
    }

    /** @return array{username: string, password: string} */
    public function secret(): array
    {
        return ['username' => $this->username, 'password' => $this->password];
    }

    /** Non-secret options only, exactly what is safe to persist and display. */
    public function publicOptions(): array
    {
        $o = $this->options;
        unset($o['ssl_ca']); // certificate text is stored, but never echoed back

        return $o;
    }

    /** A label safe to show on a card: no credentials, no connection string. */
    public function hostLabel(): string
    {
        return $this->driver === 'sqlite'
            ? 'local file'
            : ($this->host.':'.$this->port.'/'.$this->database);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['driver' => $this->driver, 'host' => $this->host, 'database' => $this->database, 'password' => '***'];
    }

    /**
     * Only these options exist. Anything else is dropped, so a client cannot
     * smuggle a driver flag (local infile, init commands, proxy…) through.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private static function cleanOptions(string $driver, array $in): array
    {
        $out = [];

        $ssl = isset($in['ssl_mode']) ? strtolower((string) $in['ssl_mode']) : null;

        if ($ssl !== null && $ssl !== '') {
            if (! in_array($ssl, self::SSL_MODES, true)) {
                throw new ConnectorException('invalid_options', 'SSL mode must be disabled, preferred, required or verify.');
            }
            $out['ssl_mode'] = $ssl;
        }

        if (! empty($in['ssl_ca'])) {
            $pem = (string) $in['ssl_ca'];

            if (strlen($pem) > 20000 || ! str_contains($pem, '-----BEGIN CERTIFICATE-----')) {
                throw new ConnectorException('invalid_options', 'The CA certificate must be PEM text.');
            }
            $out['ssl_ca'] = $pem;
        }

        if (isset($in['connect_timeout']) && $in['connect_timeout'] !== '') {
            $out['connect_timeout'] = max(1, min(30, (int) $in['connect_timeout']));
        }

        if ($driver !== 'pgsql' && $driver !== 'sqlsrv' && isset($in['charset']) && $in['charset'] !== '') {
            if (! preg_match('/^[A-Za-z0-9_]{1,32}$/', (string) $in['charset'])) {
                throw new ConnectorException('invalid_options', 'The character set name is not valid.');
            }
            $out['charset'] = (string) $in['charset'];
        }

        if ($driver === 'pgsql' && isset($in['application_name']) && $in['application_name'] !== '') {
            if (! preg_match('/^[A-Za-z0-9_. \-]{1,64}$/', (string) $in['application_name'])) {
                throw new ConnectorException('invalid_options', 'The application name is not valid.');
            }
            $out['application_name'] = (string) $in['application_name'];
        }

        return $out;
    }
}
