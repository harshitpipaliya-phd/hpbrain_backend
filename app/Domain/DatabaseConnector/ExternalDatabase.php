<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

use PDO;
use PDOException;

/**
 * A read-only handle on a customer's database.
 *
 * THE ONLY WAY SQL REACHES THE EXTERNAL DATABASE IS select(). It:
 *   - refuses anything that is not a single SELECT statement (defence in depth —
 *     the SQL is produced by our own builders, never by a client);
 *   - always uses bound parameters;
 *   - runs on a session put into read-only mode and given a statement timeout,
 *     and reports whether the server actually accepted those settings.
 *
 * Failures are classified into ConnectorException with a hand-written message;
 * raw driver messages (which can echo users, hosts and DSN fragments) are never
 * surfaced and never logged.
 */
final class ExternalDatabase
{
    /** @var array<int, string> temp files holding CA certs, removed on close */
    private array $tempFiles = [];

    public bool $readOnlySession = false;

    private function __construct(private readonly PDO $pdo, public readonly Dialect $dialect, public readonly string $driver)
    {
    }

    /** @throws ConnectorException */
    public static function open(ConnectionConfig $c, NetworkGuard $guard, DriverRegistry $drivers): self
    {
        $timeout = (int) ($c->options['connect_timeout'] ?? config('brain.db_connector.connect_timeout', 8));
        $temps = [];

        try {
            if ($c->driver === 'sqlite') {
                $pdo = new PDO('sqlite:'.$drivers->sqlitePath($c->database), null, null, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);
            } else {
                $ip = $guard->assertAllowed((string) $c->host, (int) $c->port);
                $target = config('brain.db_connector.pin_resolved_ip', true) ? $ip : (string) $c->host;
                [$dsn, $attrs] = self::dsn($c, $target, $timeout, $temps);
                $pdo = new PDO($dsn, $c->username, $c->password(), $attrs + [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_TIMEOUT => $timeout,
                ]);
            }
        } catch (PDOException $e) {
            self::cleanup($temps);

            throw self::classify($e);
        }

        $db = new self($pdo, Dialect::forDriver($c->driver), $c->driver);
        $db->tempFiles = $temps;
        $db->harden();
        self::cleanup($temps);

        return $db;
    }

    /**
     * @param  array<int, mixed>  $bindings  positional values
     * @return array<int, array<string, mixed>>
     *
     * @throws ConnectorException
     */
    public function select(string $sql, array $bindings = []): array
    {
        $this->assertSelectOnly($sql);

        try {
            $st = $this->pdo->prepare($sql);

            foreach (array_values($bindings) as $i => $value) {
                $st->bindValue($i + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }

            $st->execute();

            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            throw self::classify($e, true);
        }
    }

    public function close(): void
    {
        self::cleanup($this->tempFiles);
        $this->tempFiles = [];
    }

    /** Dangerous-write detection for MySQL/MariaDB users (best effort; others report unknown). */
    public function writePrivilegeWarning(): ?string
    {
        if ($this->dialect->family !== Dialect::MYSQL) {
            return null;
        }

        try {
            $st = $this->pdo->query('SHOW GRANTS FOR CURRENT_USER()');

            foreach ($st ? $st->fetchAll(PDO::FETCH_NUM) : [] as $row) {
                if (preg_match('/\b(ALL PRIVILEGES|INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|FILE)\b/i', (string) ($row[0] ?? ''))) {
                    return 'This database user has write privileges. Enterprise Brain only ever reads, but best practice is a SELECT-only user.';
                }
            }
        } catch (PDOException) {
            return null;
        }

        return null;
    }

    private function assertSelectOnly(string $sql): void
    {
        $trim = trim($sql);

        if (! preg_match('/^SELECT\b/i', $trim) || str_contains($trim, ';') || str_contains($trim, '--') || str_contains($trim, '/*')) {
            throw new ConnectorException('query_rejected', 'Only read-only SELECT statements are permitted.', 500);
        }

        if (preg_match('/\b(INTO\s+(OUTFILE|DUMPFILE)|FOR\s+UPDATE|LOAD_FILE|PG_READ_FILE|XP_CMDSHELL|OPENROWSET)\b/i', $trim)) {
            throw new ConnectorException('query_rejected', 'That statement is not permitted.', 500);
        }
    }

    /** Put the session in read-only mode with a statement timeout, as far as the engine allows. */
    private function harden(): void
    {
        $ms = (int) config('brain.db_connector.query_timeout_ms', 15000);

        $try = function (string $sql): bool {
            try {
                $this->pdo->exec($sql);

                return true;
            } catch (PDOException) {
                return false;
            }
        };

        switch ($this->dialect->family) {
            case Dialect::MYSQL:
                $this->readOnlySession = $try('SET SESSION TRANSACTION READ ONLY');
                $try('SET SESSION max_execution_time = '.$ms);          // MySQL
                $try('SET SESSION max_statement_time = '.max(1, intdiv($ms, 1000))); // MariaDB
                break;
            case Dialect::PGSQL:
                $this->readOnlySession = $try('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');
                $try('SET statement_timeout = '.$ms);
                break;
            case Dialect::SQLSRV:
                $try('SET LOCK_TIMEOUT '.$ms);
                $this->readOnlySession = false; // enforced by the account's grants + the SELECT-only guard
                break;
            case Dialect::SQLITE:
                $this->readOnlySession = $try('PRAGMA query_only = ON');
                break;
        }
    }

    /**
     * @param  array<int, string>  $temps
     * @return array{0: string, 1: array<int, mixed>}
     */
    private static function dsn(ConnectionConfig $c, string $target, int $timeout, array &$temps): array
    {
        $ssl = (string) ($c->options['ssl_mode'] ?? 'preferred');
        $host = str_contains($target, ':') ? '['.trim($target, '[]').']' : $target;
        $caFile = null;

        if (! empty($c->options['ssl_ca'])) {
            $caFile = tempnam(sys_get_temp_dir(), 'ebca');
            file_put_contents($caFile, (string) $c->options['ssl_ca']);
            @chmod($caFile, 0600);
            $temps[] = $caFile;
        }

        switch (Dialect::forDriver($c->driver)->family) {
            case Dialect::MYSQL:
                $charset = $c->options['charset'] ?? 'utf8mb4';
                $attrs = [PDO::ATTR_EMULATE_PREPARES => false];

                if (defined('PDO::MYSQL_ATTR_LOCAL_INFILE')) {
                    $attrs[PDO::MYSQL_ATTR_LOCAL_INFILE] = false;
                }

                if ($ssl !== 'disabled' && defined('PDO::MYSQL_ATTR_SSL_CA')) {
                    if ($caFile !== null) {
                        $attrs[PDO::MYSQL_ATTR_SSL_CA] = $caFile;
                    } elseif (in_array($ssl, ['required', 'verify'], true)) {
                        // Encrypt the channel; with no CA given, peer identity is not verified.
                        $attrs[PDO::MYSQL_ATTR_SSL_CIPHER] = 'DEFAULT';
                    }
                    $attrs[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = $ssl === 'verify';
                }

                return ["mysql:host={$host};port={$c->port};dbname={$c->database};charset={$charset}", $attrs];

            case Dialect::PGSQL:
                $mode = match ($ssl) { 'disabled' => 'disable', 'preferred' => 'prefer', 'required' => 'require', default => 'verify-full' };
                // host= keeps the name for certificate verification; hostaddr= pins the validated IP.
                $hostPart = $target !== $c->host ? "host={$c->host};hostaddr={$target}" : "host={$target}";
                $dsn = "pgsql:{$hostPart};port={$c->port};dbname={$c->database};connect_timeout={$timeout};sslmode={$mode}";

                if ($caFile !== null) {
                    $dsn .= ';sslrootcert='.$caFile;
                }

                if (! empty($c->options['application_name'])) {
                    $dsn .= ';application_name='.str_replace(';', '', (string) $c->options['application_name']);
                }

                return [$dsn, []];

            default: // sqlsrv
                $encrypt = $ssl === 'disabled' ? 0 : 1;
                $trust = $ssl === 'verify' ? 0 : 1;

                $attrs = defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT') ? [PDO::SQLSRV_ATTR_QUERY_TIMEOUT => max(1, intdiv((int) config('brain.db_connector.query_timeout_ms', 15000), 1000))] : [];

                return ["sqlsrv:Server={$target},{$c->port};Database={$c->database};LoginTimeout={$timeout};Encrypt={$encrypt};TrustServerCertificate={$trust};ApplicationIntent=ReadOnly", $attrs];
        }
    }

    /** @param array<int, string> $files */
    private static function cleanup(array $files): void
    {
        foreach ($files as $f) {
            if (is_string($f) && is_file($f)) {
                @unlink($f);
            }
        }
    }

    public static function classify(PDOException $e, bool $duringQuery = false): ConnectorException
    {
        $msg = strtolower($e->getMessage());
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());

        $code = match (true) {
            str_contains($msg, 'could not find driver') => 'driver_unavailable',
            (bool) preg_match('/access denied|authentication|password|login failed|invalid authorization|28000|28p01/', $msg.' '.strtolower($state)) => 'auth_failed',
            (bool) preg_match('/unknown database|does not exist|1049|3d000|cannot open database/', $msg.' '.strtolower($state)) => 'database_not_found',
            (bool) preg_match('/ssl|tls|certificate/', $msg) => 'ssl_error',
            (bool) preg_match('/timed out|timeout|max_execution_time|statement timeout|interrupted|canceling statement/', $msg) => $duringQuery ? 'query_timeout' : 'unreachable',
            (bool) preg_match('/refused|2002|2003|could not connect|no route|network|getaddrinfo|name or service|unreachable|lost connection|gone away/', $msg) => 'unreachable',
            $duringQuery && (bool) preg_match('/no such (table|column)|unknown column|doesn.t exist|invalid (object|column)|42s02|42s22|42p01|42703|42s/', $msg.' '.strtolower($state)) => 'schema_changed',
            default => $duringQuery ? 'query_failed' : 'connection_failed',
        };

        return new ConnectorException($code, self::messageFor($code));
    }

    public static function messageFor(string $code): string
    {
        return match ($code) {
            'driver_unavailable' => 'The database driver is not installed on this server.',
            'auth_failed' => 'The database rejected the username or password.',
            'database_not_found' => 'The database name was not found on that server.',
            'ssl_error' => 'The secure (SSL/TLS) connection could not be established. Check the SSL mode and CA certificate.',
            'unreachable' => 'The database server could not be reached. Check the host, port and that the server allows connections from Enterprise Brain.',
            'query_timeout' => 'The database took too long to answer and the read was stopped. Narrow the mapping or retry later.',
            'schema_changed' => 'A mapped table or column no longer exists in the source database. Refresh the schema and review the mapping.',
            'query_failed' => 'The database could not complete the read. Check that the connection user can SELECT the mapped tables.',
            default => 'The connection to the database failed.',
        };
    }
}
