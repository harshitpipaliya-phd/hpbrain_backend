<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Schema;
use PDO;

/**
 * An ISOLATED stand-in for a customer's multi-organization school ERP, built as
 * a throwaway SQLite file in a temp directory. No real database, host or
 * credential is involved anywhere in the connector tests.
 *
 * Deliberately awkward, to exercise the mapping edge cases:
 *  - institutes: three organizations, two with the SAME NAME (25 and 27)
 *  - students.institute_id        INTEGER   (organization column #1)
 *  - teachers.school_code         TEXT      (same organization, different column AND string-typed id)
 *  - attendance                   no organization column, FK -> students
 *  - subjects                     no organization column at all (shared reference data)
 *  - audit_trail                  no primary key
 *  - students.password_hash       a secret column that must never be ingested
 */
trait BuildsConnectorFixture
{
    protected string $fixtureDir = '';

    protected function buildConnectorTables(): void
    {
        if (! Schema::hasTable('hpbrain_db_connections')) {
            Schema::create('hpbrain_db_connections', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('name', 150);
                $t->string('driver', 20);
                $t->string('host')->nullable();
                $t->integer('port')->nullable();
                $t->string('database_name');
                $t->string('schema_name', 128)->nullable();
                $t->string('username_hint', 32)->nullable();
                $t->text('secret_encrypted')->nullable();
                $t->text('options')->nullable();
                $t->string('status', 24)->default('untested');
                $t->string('status_message', 500)->nullable();
                $t->dateTime('last_tested_at')->nullable();
                $t->text('schema_snapshot')->nullable();
                $t->string('schema_fingerprint', 64)->nullable();
                $t->dateTime('schema_discovered_at')->nullable();
                $t->text('mapping')->nullable();
                $t->string('mapping_status', 24)->default('none');
                $t->string('mapping_hash', 64)->nullable();
                $t->string('approved_by', 64)->nullable();
                $t->dateTime('approved_at')->nullable();
                $t->text('sync_state')->nullable();
                $t->boolean('sync_enabled')->default(false);
                $t->dateTime('last_sync_at')->nullable();
                $t->string('last_sync_status', 24)->nullable();
                $t->boolean('is_active')->default(true);
                $t->string('created_by', 64);
                $t->timestamp('created_date')->nullable();
                $t->timestamp('updated_date')->nullable();
                $t->unique(['tenant_id', 'name']);
            });

            Schema::create('hpbrain_db_sync_runs', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('connection_id', 36);
                $t->string('trigger_type', 16)->default('manual');
                $t->string('status', 24)->default('queued');
                $t->string('source_org_label')->nullable();
                $t->string('source_org_value', 191)->nullable();
                $t->text('tables_detail')->nullable();
                $t->integer('records_imported')->default(0);
                $t->integer('records_updated')->default(0);
                $t->integer('records_skipped')->default(0);
                $t->integer('error_count')->default(0);
                $t->string('error_message', 1000)->nullable();
                $t->dateTime('started_at')->nullable();
                $t->dateTime('finished_at')->nullable();
                $t->integer('duration_ms')->nullable();
                $t->string('started_by', 64);
                $t->timestamp('created_date')->nullable();
            });
        }

        if (! Schema::hasTable('hpbrain_tenants')) {
            Schema::create('hpbrain_tenants', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('name');
            });
        }
    }

    /** Creates the SQLite "customer" file and points the connector at its directory. */
    protected function buildExternalDatabase(string $file = 'school_erp.sqlite'): PDO
    {
        $this->fixtureDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'eb_connector_'.bin2hex(random_bytes(6));
        mkdir($this->fixtureDir, 0700, true);
        config(['brain.db_connector.sqlite_base_path' => $this->fixtureDir]);

        $pdo = new PDO('sqlite:'.$this->fixtureDir.DIRECTORY_SEPARATOR.$file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec("
            CREATE TABLE institutes (id INTEGER PRIMARY KEY, name TEXT NOT NULL, city TEXT);
            CREATE TABLE students (
                id INTEGER PRIMARY KEY, institute_id INTEGER NOT NULL, name TEXT, email TEXT,
                class_id INTEGER, password_hash TEXT, updated_at DATETIME,
                FOREIGN KEY (institute_id) REFERENCES institutes(id)
            );
            CREATE TABLE teachers (id INTEGER PRIMARY KEY, school_code TEXT NOT NULL, name TEXT, updated_at DATETIME);
            CREATE TABLE attendance (
                id INTEGER PRIMARY KEY, student_id INTEGER NOT NULL, day TEXT, status TEXT,
                FOREIGN KEY (student_id) REFERENCES students(id)
            );
            CREATE TABLE subjects (id INTEGER PRIMARY KEY, name TEXT);
            CREATE TABLE audit_trail (note TEXT, institute_id INTEGER);
        ");

        $pdo->exec("
            INSERT INTO institutes VALUES (25, 'ABC School', 'Pune'), (26, 'XYZ School', 'Delhi'), (27, 'ABC School', 'Goa');
            INSERT INTO students (id, institute_id, name, email, class_id, password_hash, updated_at) VALUES
              (1, 25, 'Asha Rao',  'asha@abc.test',  10, 'x1', '2026-01-01 10:00:00'),
              (2, 25, 'Ben Iyer',  'ben@abc.test',   10, 'x2', '2026-01-02 10:00:00'),
              (3, 25, 'Cara Nair', 'cara@abc.test',  11, 'x3', '2026-01-03 10:00:00'),
              (4, 26, 'Dev Shah',  'dev@xyz.test',   10, 'x4', '2026-01-04 10:00:00'),
              (5, 26, 'Esha Roy',  'esha@xyz.test',  12, 'x5', '2026-01-05 10:00:00'),
              (6, 27, 'Fay Kapoor','fay@abc2.test',  10, 'x6', '2026-01-06 10:00:00');
            INSERT INTO teachers VALUES (1, '25', 'T. Mehta', '2026-02-01 09:00:00'), (2, '25', 'T. Bose', '2026-02-02 09:00:00'), (3, '26', 'T. Khan', '2026-02-03 09:00:00');
            INSERT INTO attendance VALUES (1, 1, '2026-03-01', 'P'), (2, 2, '2026-03-01', 'A'), (3, 4, '2026-03-01', 'P'), (4, 5, '2026-03-01', 'P'), (5, 3, '2026-03-02', 'P');
            INSERT INTO subjects VALUES (1, 'Maths'), (2, 'Science');
            INSERT INTO audit_trail VALUES ('a', 25), ('b', 26);
        ");

        return $pdo;
    }

    /** @return array<string, mixed> a valid connection payload for the SQLite fixture */
    protected function connectionPayload(string $name = 'ABC ERP', string $file = 'school_erp.sqlite'): array
    {
        return ['name' => $name, 'driver' => 'sqlite', 'database' => $file];
    }

    /** The approved-shape mapping for the fixture: ABC School = institutes.id 25. @return array<string, mixed> */
    protected function abcMapping(array $override = []): array
    {
        return array_replace_recursive([
            'mode' => 'multi_tenant',
            'source_organization' => ['table' => 'institutes', 'pk_column' => 'id', 'value' => '25', 'name_column' => 'name'],
            'tables' => [
                'students' => [
                    'enabled' => true, 'domain' => 'students', 'columns' => ['id', 'name', 'email', 'class_id', 'password_hash', 'updated_at'],
                    'scope' => ['type' => 'column', 'column' => 'institute_id'],
                ],
                'teachers' => [
                    'enabled' => true, 'domain' => 'teachers', 'columns' => ['id', 'name', 'updated_at'],
                    'scope' => ['type' => 'column', 'column' => 'school_code'],
                ],
                'attendance' => [
                    'enabled' => true, 'domain' => 'attendance', 'columns' => ['id', 'student_id', 'day', 'status'],
                    'fields' => ['state' => 'status', 'subject' => 'student_id'],
                    'scope' => ['type' => 'parent', 'parent_table' => 'students', 'child_columns' => ['student_id'], 'parent_columns' => ['id']],
                ],
            ],
        ], $override);
    }

    protected function cleanupExternalDatabase(): void
    {
        if ($this->fixtureDir !== '' && is_dir($this->fixtureDir)) {
            foreach (glob($this->fixtureDir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->fixtureDir);
        }
    }
}
