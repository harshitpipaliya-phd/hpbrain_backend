# Group 6: Analytics Connectors

Read-only analytics warehouse and BI metadata connectors for Enterprise Brain:

- **Snowflake** (`service: 'snowflake'`, `sourceType: 'snowflake'`)
- **Google BigQuery** (`service: 'bigquery'`, `sourceType: 'bigquery'`)
- **Power BI** (`service: 'powerbi'`, `sourceType: 'powerbi'`)
- **Tableau** (`service: 'tableau'`, `sourceType: 'tableau'`)

## Architecture & Security

1. **Tenant isolation**: All authenticated routes derive `tenant_id` solely from the verified JWT (`$this->tenantId($request)`) and require `permission:settings.manage`. `AnalyticsConnectionRepository` extends `BaseRepository` and scopes every query with `$this->scoped($tenantId)`.
2. **Encrypted credentials**: Secrets (Snowflake PAT / key-pair JSON, BigQuery service-account JSON key, Power BI OAuth secret & tokens, Tableau PAT secret) are entered in-app, sealed per tenant with `app('encrypter')->encryptString(...)`, never logged, and never returned in API responses.
3. **Snowflake SQL API v2**:
   - Account identifier is validated by `^[A-Za-z0-9][A-Za-z0-9_-]{1,62}(\.[A-Za-z0-9_-]{1,32})?$` so requests only reach `https://<account>.snowflakecomputing.com/api/v2/statements`.
   - Enforces user-supplied read-only `role` and `warehouse`, `SELECT`-only SQL guard, statement timeout, and `LIMIT 10000` row cap.
4. **Google BigQuery**:
   - Generates an RS256 JWT assertion with `openssl_sign` from the sealed service-account JSON (`client_email`, `private_key`, `project_id`) and exchanges it at `https://oauth2.googleapis.com/token` for `https://www.googleapis.com/auth/bigquery.readonly`.
   - Fixed host `bigquery.googleapis.com`. Runs a mandatory **dry-run** (`dryRun: true`) first and rejects queries whose `totalBytesProcessed` exceeds `config('brain.analytics.bigquery_max_bytes', 1073741824)` (1 GB).
5. **Power BI (Metadata only)**:
   - Independent `PowerBiClient` / `AnalyticsService` in `app/Domain/AnalyticsConnectors/`. Optionally reads `hpbrain_ms_settings` (when `Schema::hasTable('hpbrain_ms_settings')`) or accepts connection-specific Entra app credentials.
   - Public OAuth callback `GET /api/v1/analytics-connectors/powerbi/callback` (`throttle:30,1`) verifies encrypted expiring state and redirects to `/?analytics=connected|denied|error&service=powerbi`.
   - Calls fixed host `https://api.powerbi.com/v1.0/myorg` to ingest workspace, report, dataset (with last refresh status/time & endorsement), and dashboard metadata only — never dataset row contents.
6. **Tableau (Metadata only)**:
   - Server URL must be HTTPS (`*.online.tableau.com` or validated public customer Tableau Server) and is checked on every request via `NetworkGuard::assertAllowed()` + `CURLOPT_RESOLVE` IP pinning.
   - Signs in via `/api/3.22/auth/signin` (configurable `api_version`) with a Personal Access Token and ingests site, project, workbook, view, and data source metadata only.
7. **Ingestion & Sync**:
   - Syncs use atomic claim (`claimSync`, stale after 30 min) and flow through `AnalyticsConnectorSource` -> `IngestionBatch` -> `IngestionService` (`upsert` + `measure_optional`).
   - Missing `hpbrain_analytics_connections` table degrades gracefully to HTTP `409` (`migration_pending`).
