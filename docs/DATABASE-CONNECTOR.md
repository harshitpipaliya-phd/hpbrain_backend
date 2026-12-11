# Universal SQL Database Connector

Lets a Brain organization (tenant) connect **its own** SQL database from the Ingestion Engine, map **one** source organization out of that database, preview it, approve the mapping, and ingest only that organization's rows into the existing intelligence pipeline.

## How it fits the existing architecture

```
SQL database ──ScopedReader──▶ DatabaseConnectorSource ──IngestionBatch──▶ IngestionService
 (read-only)   (only SQL         implements the existing      preview() → commit()
                builder)         DataSource interface         └▶ hpbrain_operational_records
                                                                  └▶ OrganizationDataProfiler, signals,
                                                                     academic/fee intelligence (existing)
```

No second pipeline. Rows land in `hpbrain_operational_records` with `import_job_id`, `source_file = db:<connection>:<table>`, `natural_key = <table>:<pk>` and a payload carrying `_src_connection`, `_src_table`, `_src_key`, `_src_org`. Tables mapped as domain `academic` / `fees` register `dataset_role` so `DatasetRegistry` feeds the existing academic and fee intelligence.

## Database types

| Type | Driver | Verified in this repo |
|---|---|---|
| SQLite (local file) | `pdo_sqlite` | **Yes** — end-to-end tests (connect, discover, map, preview, sync) |
| MySQL / MariaDB | `pdo_mysql` | SQL generation and error classification unit-tested; **no live server in CI** — verify against a staging server before relying on it |
| PostgreSQL | `pdo_pgsql` | SQL generation unit-tested only; extension not installed here — **unverified live** |
| SQL Server | `pdo_sqlsrv` | SQL generation unit-tested only; extension not installed here — **unverified live** |

A type is offered in the UI only when enabled in `config('brain.db_connector.drivers')` **and** its PDO extension is loaded. `GET /api/v1/db-connectors/drivers` reports the reason when it is not.

## Security model

* **Credentials** are sealed with the application key (Laravel Encrypter, AES-256-CBC + HMAC) into `secret_encrypted`; never returned, logged or audited. Only a 2-character `username_hint` is shown. Rotate with `PATCH /db-connections/{id}` (`username`/`password`). Key rotation works through `APP_PREVIOUS_KEYS`.
* **Browser never connects** to the customer database; everything is server-side.
* **No arbitrary SQL.** `ExternalDatabase::select()` accepts a single `SELECT` only (no `;`, comments, `INTO OUTFILE`, `FOR UPDATE` …). The session is put in read-only mode and given a statement timeout where the engine supports it (`readOnlySession` is reported). Use a **SELECT-only database user** regardless.
* **Identifiers** are never concatenated from input: every table/column must exist in the discovered `SchemaSnapshot` and is then quoted. **Values** are always bound parameters, typed by the column category (int columns bind ints).
* **Every read has a scope.** `ScopedReader` cannot build a query for a table without a valid scope (`column`, `parent`, approved `reference`, or confirmed `single_tenant`); an empty value throws. There is no "match all" default.
* **Network (SSRF).** `NetworkGuard` validates host syntax, resolves it, and refuses loopback, private, CGNAT, link-local (cloud metadata `169.254.0.0/16`), multicast, reserved and IPv4-mapped IPv6 forms, and a deny-list of non-database ports. It then **connects to the validated IP** (`pin_resolved_ip`), defeating DNS rebinding. SQLite is a local file, so it is off unless `DB_CONNECTOR_SQLITE_PATH` names a directory, and only existing files directly inside it open.
* **Tenant isolation.** No route carries a tenant id. The tenant is the verified token's; every repository query includes it; another tenant's connection id is a 404. Background jobs carry the tenant captured from the token at dispatch.
* **Approval is bound to what was previewed.** The approval stores the mapping hash and the schema fingerprint of every involved table. Each sync re-checks: approved + hash unchanged, schema unchanged, mapping still validates, source organization still exists, is unique and still has the recorded name. Any failure marks the run `blocked` and reads nothing.
* **Sensitive data.** Columns named like passwords/tokens/hashes are never ingested; personal columns (email, phone, DOB, address …) are masked in previews.
* **Audit.** Every action writes `hpbrain_audit_logs` (`db_connector.*`) without secrets.
* **Rate limits.** `throttle` on test/create/discover/preview/sync endpoints.

## Reaching a private customer database

Never weaken the guard. Choose one:

1. **Public, firewalled endpoint** – expose the DB on a public address and allow only the Brain server's egress IP in the customer's firewall (recommended).
2. **Operator allowlist** – set in the server environment (not editable by users):
   `DB_CONNECTOR_ALLOWED_CIDRS=10.20.0.0/16` and/or `DB_CONNECTOR_ALLOWED_HOSTS=erp.internal.example`. Link-local/metadata ranges can never be allowlisted.
3. **VPN / private link / SSH tunnel** terminated on the server, then allowlist the tunnel's address.
4. `DB_CONNECTOR_ALLOW_LOOPBACK=true` is for local development only.

## Mapping model (stored in `hpbrain_db_connections.mapping`)

`mode` (`multi_tenant` | `single_tenant` + `single_tenant_confirmed`), `source_organization {table, pk_column, value, name_column, name}`, `tables{ name → enabled, domain, key_columns, columns, fields{subject,measure,state,category,timestamp,owner,quantity}, watermark_column, scope{type, column, value, value_confirmed, parent_table, child_columns, parent_columns, approved, note} }`, `relationships[]`.

Validation rules (all enforced by `MappingValidator`, re-run at preview, approval and every sync): explicit scope per table; no empty filter values; value must fit the column type; a different per-table identifier needs explicit confirmation; parent scopes need a real foreign key or a user-confirmed relationship and a column-scoped parent; every table needs a key; reference tables need individual approval; single-tenant must be confirmed; unknown identifiers rejected.

## Sync behaviour

* Manual (`POST /db-connections/{id}/sync`) or hourly scheduled (`dbconnector:sync-due`, enable with `PATCH …/schedule`). Needs a queue worker (`QUEUE_CONNECTION=database` is already in use) and the existing cron entry for `schedule:run`.
* **Incremental** only when the user selects a date/time/integer `watermark_column` **and** preview finds no NULLs in it. Otherwise **bounded full refresh** (cap `max_rows_per_table`, default 200 000 per table per sync). Paging is OFFSET-based; the checkpoint is the watermark of the last row actually read and is re-read with `>=` so boundary rows are never lost (dedupe makes the re-read free).
* **Idempotent.** Identity is `<table>:<primary key>`; unchanged rows are skipped (`row_hash`), changed rows update in place (`sync_mode=upsert`, connector datasets only — other datasets keep the first-value-wins rule).
* Failures: per-table errors are recorded; transient network errors retry (3 attempts, backoff); credential/permission failures flag the connection `credentials_invalid`; schema/organization problems are `blocked` with an actionable message.
* Rows deleted at the source are **not** removed from Brain (provenance is kept).

## Required deployment steps (nothing has been run)

1. `php artisan migrate` — creates **two new tables** only: `hpbrain_db_connections`, `hpbrain_db_sync_runs` (`database/migrations/2026_09_01_000100_db_connector.php`, guarded `CREATE TABLE IF NOT EXISTS`). No existing table or ERP table is altered. Rollback drops only these two; ingested records remain.
2. Ensure `APP_KEY` is set and **backed up** — losing it makes stored credentials unreadable (users must re-enter them).
3. Ensure a queue worker is running and cron runs `php artisan schedule:run`.
4. Install `pdo_pgsql` / `pdo_sqlsrv` only if those engines are needed.
5. Optionally set `DB_CONNECTOR_ALLOWED_CIDRS` / `DB_CONNECTOR_ALLOWED_HOSTS` (see above).
6. Frontend: `cd web && npm run build` (the `web/` folder is git-ignored; deploy its build as you do today).

## Known limitations

* PostgreSQL / SQL Server live behaviour (catalogue queries, `ApplicationIntent`, SSL options) is untested; MySQL/MariaDB live behaviour is untested in CI.
* PostgreSQL/SQL Server composite-foreign-key column ordering via `constraint_column_usage` is approximate for multi-column FKs.
* Parent scope supports one level (child → directly column-scoped parent).
* Offset paging can skip/duplicate rows if the source is written to during a very large read; upsert + dedupe make repeat syncs converge.
* Deletions at the source are not propagated.
* `verify` SSL mode with a pinned IP checks the certificate chain against the CA but may fail hostname matching; use `required` + CA, or set `pin_resolved_ip=false` if your network policy allows.
* Domain mapping reuses existing roles (`academic`, `fees`); other domains are stored as generic operational datasets that the profiler and signals read, not new domain tables.
