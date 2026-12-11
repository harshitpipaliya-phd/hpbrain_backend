<?php

declare(strict_types=1);

namespace Tests\Unit\DatabaseConnector;

use App\Domain\DatabaseConnector\ConnectionConfig;
use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\Dialect;
use App\Domain\DatabaseConnector\DriverRegistry;
use App\Domain\DatabaseConnector\ExternalDatabase;
use App\Domain\DatabaseConnector\Masker;
use App\Domain\DatabaseConnector\NetworkGuard;
use Tests\TestCase;

/**
 * Pure logic that does not need a database: SQL generation per engine, the
 * network guard, masking, and driver-exception classification.
 *
 * HONESTY NOTE: PostgreSQL and SQL Server cannot be connected to from this
 * environment (no pdo_pgsql / pdo_sqlsrv, no servers). What is verified here for
 * them is the SQL the connector WOULD send; live connection and discovery for
 * those engines remain unverified.
 */
final class ConnectorUnitTest extends TestCase
{
    public function test_identifier_quoting_escapes_the_quote_character_per_engine(): void
    {
        $this->assertSame('`a``b`', Dialect::forDriver('mysql')->quote('a`b'));
        $this->assertSame('`a`', Dialect::forDriver('mariadb')->quote('a'));
        $this->assertSame('"a""b"', Dialect::forDriver('pgsql')->quote('a"b'));
        $this->assertSame('[a]]b]', Dialect::forDriver('sqlsrv')->quote('a]b'));
        $this->assertSame('"a"', Dialect::forDriver('sqlite')->quote('a'));
    }

    public function test_row_limiting_uses_each_engines_own_syntax(): void
    {
        $cols = ['t0."id"'];
        $this->assertSame('SELECT t0."id" FROM "t" AS t0 WHERE x = ? ORDER BY t0."id" LIMIT 10', Dialect::forDriver('pgsql')->select($cols, '"t" AS t0', 'x = ?', 't0."id"', 10));
        $this->assertSame('SELECT t0."id" FROM "t" AS t0 LIMIT 10 OFFSET 20', Dialect::forDriver('sqlite')->select($cols, '"t" AS t0', '', '', 10, 20));
        $this->assertSame('SELECT TOP (10) t0.[id] FROM [dbo].[t] AS t0 WHERE x = ? ORDER BY t0.[id]', Dialect::forDriver('sqlsrv')->select(['t0.[id]'], '[dbo].[t] AS t0', 'x = ?', 't0.[id]', 10));
        $this->assertSame('SELECT t0.[id] FROM [t] AS t0 ORDER BY t0.[id] OFFSET 20 ROWS FETCH NEXT 10 ROWS ONLY', Dialect::forDriver('sqlsrv')->select(['t0.[id]'], '[t] AS t0', '', 't0.[id]', 10, 20));
        $this->assertStringEndsWith('LIMIT 1', Dialect::forDriver('mysql')->select(['1'], '`t`', '', '', 0), 'a limit is always present');
    }

    public function test_schema_qualification_only_where_the_engine_has_schemas(): void
    {
        $this->assertSame('"public"."t"', Dialect::forDriver('pgsql')->table('t', 'public'));
        $this->assertSame('[dbo].[t]', Dialect::forDriver('sqlsrv')->table('t', 'dbo'));
        $this->assertSame('`t`', Dialect::forDriver('mysql')->table('t', 'ignored'));
    }

    public function test_native_types_map_to_safe_categories(): void
    {
        $d = Dialect::forDriver('mysql');

        foreach ([['int(11)', 'integer'], ['bigint', 'integer'], ['varchar(255)', 'string'], ['datetime', 'datetime'], ['timestamp', 'datetime'],
            ['decimal(10,2)', 'decimal'], ['longblob', 'binary'], ['uniqueidentifier', 'string'], ['timestamp with time zone', 'datetime'], ['geometry', 'binary'], ['weird', 'other']] as [$native, $expected]) {
            $this->assertSame($expected, $d->category($native), $native);
        }
    }

    public function test_network_guard_blocks_internal_destinations_and_allows_public_ones(): void
    {
        config(['brain.db_connector.allowed_cidrs' => [], 'brain.db_connector.allowed_hosts' => [], 'brain.db_connector.allow_loopback' => false]);
        $g = new NetworkGuard();

        foreach (['127.0.0.1', '127.1.2.3', '::1', '10.1.1.1', '172.20.0.1', '192.168.0.1', '100.64.0.1', '169.254.169.254', '169.254.1.1', '0.0.0.0',
            '224.0.0.1', 'fe80::1', 'fc00::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '::ffff:169.254.169.254', '255.255.255.255'] as $ip) {
            try {
                $g->assertAllowed($ip, 3306);
                $this->fail("{$ip} must be refused");
            } catch (ConnectorException $e) {
                $this->assertContains($e->errorCode, ['host_blocked', 'host_private'], $ip);
            }
        }

        $this->assertSame('93.184.216.34', $g->assertAllowed('93.184.216.34', 3306));
        $this->assertSame('2606:4700:4700::1111', $g->assertAllowed('2606:4700:4700::1111', 5432));
    }

    public function test_operator_allowlist_opens_private_ranges_but_never_link_local(): void
    {
        config(['brain.db_connector.allowed_cidrs' => ['10.20.0.0/16', '169.254.0.0/16'], 'brain.db_connector.allowed_hosts' => []]);
        $g = new NetworkGuard();

        $this->assertSame('10.20.5.9', $g->assertAllowed('10.20.5.9', 3306));

        $this->expectException(ConnectorException::class);
        $g->assertAllowed('10.21.0.1', 3306);
    }

    public function test_hostnames_that_resolve_to_loopback_are_blocked(): void
    {
        config(['brain.db_connector.allowed_cidrs' => [], 'brain.db_connector.allowed_hosts' => [], 'brain.db_connector.allow_loopback' => false]);

        $this->expectException(ConnectorException::class);
        (new NetworkGuard())->assertAllowed('localhost', 3306);
    }

    public function test_malformed_hosts_and_ports_are_rejected(): void
    {
        $g = new NetworkGuard();

        foreach (['', 'http://evil.test', 'evil.test/path', 'user@evil.test', 'evil.test:3306', 'ev il.test', "ev\nil.test", 'a..b', '-bad.test', str_repeat('a', 300)] as $host) {
            try {
                $g->assertAllowed($host, 3306);
                $this->fail('accepted host: '.addcslashes($host, "\0..\37"));
            } catch (ConnectorException $e) {
                $this->assertSame('invalid_host', $e->errorCode);
            }
        }

        foreach ([0, 70000, 22, 80, 25] as $port) {
            try {
                $g->assertAllowed('93.184.216.34', $port);
                $this->fail("port {$port} accepted");
            } catch (ConnectorException $e) {
                $this->assertSame('invalid_port', $e->errorCode);
            }
        }
    }

    public function test_connection_input_is_validated_and_unknown_options_are_dropped(): void
    {
        $drivers = app(DriverRegistry::class);
        $base = ['driver' => 'mysql', 'host' => 'db.example.com', 'port' => 3306, 'database' => 'erp', 'username' => 'u', 'password' => 'p'];

        $c = ConnectionConfig::fromInput($base + ['options' => ['ssl_mode' => 'verify', 'connect_timeout' => 999, 'local_infile' => 1, 'init_command' => 'DROP DATABASE x', 'charset' => 'utf8mb4']], $drivers);
        $this->assertSame(['ssl_mode' => 'verify', 'connect_timeout' => 30, 'charset' => 'utf8mb4'], $c->options);
        $this->assertSame('***', $c->__debugInfo()['password']);

        foreach ([['database' => 'erp; DROP'], ['database' => ''], ['host' => ''], ['port' => 70000], ['username' => ''], ['schema' => 'a b'], ['options' => ['ssl_mode' => 'maybe']], ['options' => ['charset' => "x';--"]], ['driver' => 'oracle']] as $bad) {
            try {
                ConnectionConfig::fromInput($bad + $base, $drivers);
                $this->fail('accepted '.json_encode($bad));
            } catch (ConnectorException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_driver_errors_are_classified_without_leaking_their_text(): void
    {
        $cases = [
            ["SQLSTATE[HY000] [1045] Access denied for user 'root'@'10.0.0.1' (using password: YES)", 'auth_failed'],
            ['SQLSTATE[HY000] [1049] Unknown database \'secret_db\'', 'database_not_found'],
            ['SQLSTATE[HY000] [2002] Connection refused', 'unreachable'],
            ['SQLSTATE[08006] connection timeout expired', 'unreachable'],
            ['could not find driver', 'driver_unavailable'],
            ['SSL connection error: certificate verify failed', 'ssl_error'],
        ];

        foreach ($cases as [$message, $code]) {
            $e = ExternalDatabase::classify(new \PDOException($message));
            $this->assertSame($code, $e->errorCode, $message);
            foreach (['root', '10.0.0.1', 'secret_db', 'YES'] as $leak) {
                $this->assertStringNotContainsString($leak, $e->getMessage());
            }
        }

        $this->assertSame('query_timeout', ExternalDatabase::classify(new \PDOException('Query execution was interrupted, max_execution_time exceeded'), true)->errorCode);
        $this->assertSame('schema_changed', ExternalDatabase::classify(new \PDOException('SQLSTATE[42S22]: Column not found: 1054 Unknown column'), true)->errorCode);
    }

    public function test_masker_hides_secrets_and_personal_data_but_leaves_ordinary_values(): void
    {
        $this->assertSame('••••••', Masker::mask('password_hash', 'abc'));
        $this->assertSame('••••••', Masker::mask('api_key', 'abc'));
        $this->assertSame('a***@school.test', Masker::mask('email', 'asha@school.test'));
        $this->assertStringEndsWith('321', Masker::mask('mobile_no', '9876543321'));
        $this->assertSame('Asha', Masker::mask('name', 'Asha'));
        $this->assertSame(10, Masker::mask('class_id', 10));
        $this->assertNull(Masker::mask('email', null));
        $this->assertTrue(Masker::isSecret('PasswordHash'));
        $this->assertTrue(Masker::isSecret('auth_token'));
        $this->assertFalse(Masker::isSecret('class_id'));
        $this->assertSame(201, mb_strlen((string) Masker::mask('notes', str_repeat('x', 500))));
    }
}
