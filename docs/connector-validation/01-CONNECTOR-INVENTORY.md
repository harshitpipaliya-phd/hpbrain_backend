# Connector Inventory

**Repository:** `hp-enterprise-brain`  
**Audit Date:** 2026-12-19  
**Scope:** Actual implemented connector architecture in `app/Domain/`, `app/Http/Controllers/Api/`, `routes/api.php`, `config/brain.php`, `database/migrations/`, and `web/src/components/workspace/DatabaseConnector/`.

---

## 1. Architectural Count Overview

Enterprise Brain currently implements **14 backend connector domains** spanning **42 catalogued external connectors** (plus local **File Upload**, which brings `CATALOG` in `web/src/components/workspace/DatabaseConnector/catalog.ts` to **43 entries**):

- **6 Core Connector Domains (Pre-existing):** `DatabaseConnector`, `GoogleDrive`, `Microsoft`, `GoogleWorkspace`, `Slack`, `RestConnector`
- **8 Newly Built Enterprise Connect Groups (P0–P3):**
  1. `Storage` (`s3`, `localfs`)
  2. `AtlassianNotion` (`notion`, `confluence`, `jira`)
  3. `Crm` (`salesforce`, `hubspot`, `zohocrm`)
  4. `EnterpriseSystems` (`sap`, `odoo`, `servicenow`)
  5. `HrIdentity` (`workday`, `darwinbox`, `okta`, `entra`)
  6. `AnalyticsConnectors` (`snowflake`, `bigquery`, `powerbi`, `tableau`)
  7. `CatalogLineageGithub` (`atlan`, `openmetadata`, `dbt`, `openlineage`, `github`)
  8. `ExternalIntelligence` (`external_search`, `external_news`, `worldbank`, `datagovin`, `mca`, `rbi`, `sebi`)

Every implemented connector family uses:
- **`app('encrypter')->encryptString(...)`** for storing secrets/tokens per tenant.
- **`NetworkGuard`** (`app/Domain/DatabaseConnector/NetworkGuard.php`) for SSRF / private-CIDR / loopback / metadata address blocking and IP pinning where applicable.
- **`permission:settings.manage`** middleware on all authenticated management/sync routes (with public OAuth callbacks throttled at `30,1` and public signed webhooks throttled at `120,1`).
- **`DataSource -> IngestionBatch -> IngestionService::preview() + commit()`** (`commitDataset()` writing into `hpbrain_data_sources`, `hpbrain_import_jobs`, `hpbrain_import_logs`, and `hpbrain_operational_records`).

---

## 2. Complete Inventory Matrix

### A. Core Connector Domains (6 Domains)

| Domain (`app/Domain/*`) | Connectors / Drivers | Auth Method | Controllers & Queue Jobs | Migration File | Pending Operational / Runtime Dependencies |
|---|---|---|---|---|---|
| `DatabaseConnector` | `mysql`, `mariadb`, `pgsql`, `sqlsrv`, `sqlite` | Host + DB credentials encrypted per connection (optional SQLite `DB_CONNECTOR_SQLITE_PATH`) | `DatabaseConnectorController` | `2026_09_01_000100_db_connector.php` | Live PDO extension for target driver (`pdo_mysql`, `pdo_pgsql`, `pdo_sqlsrv`, `pdo_sqlite`); operator allowlist for private hosts (`DB_CONNECTOR_ALLOWED_CIDRS`/`ALLOWED_HOSTS`) |
| `GoogleDrive` | `google_drive` | Per-tenant or env Google OAuth 2.0 Web client (`drive.readonly`, encrypted refresh token) | `GoogleDriveController` | `2026_12_11_000100_google_drive_connector.php` | Admin Google Cloud OAuth Web client ID/secret + redirect URI |
| `Microsoft` | `sharepoint`, `outlook`, `onedrive`, `teams` | Entra ID OAuth 2.0 delegated read-only (`Sites.Read.All`, `Files.Read.All`, `Mail.Read`, `Calendars.Read`, `ChannelMessage.Read.All`) | `MicrosoftController` | `2026_12_16_000100_microsoft_connectors.php` | Entra app registration; Teams channel messages require admin consent |
| `GoogleWorkspace` | `gmail`, `google_calendar` | Shared Google OAuth 2.0 app keys (`hpbrain_drive_settings`, scopes `gmail.readonly`, `calendar.readonly`) | `GoogleWorkspaceController` | `2026_12_17_000100_google_workspace_connectors.php` | Google app keys + workspace redirect URI registered |
| `Slack` | `slack` | Slack OAuth v2 bot token (`channels:read`, `channels:history`, optional `users:read`) | `SlackController` | `2026_12_17_000300_slack_connector.php` | Slack App Client ID/Secret + bot channel invite |
| `RestConnector` | `rest_api` | None / Bearer / API Key header / Basic Auth + HMAC-SHA256 webhook secret (`X-Webhook-Signature`) | `RestConnectorController` | `2026_12_17_000400_rest_connector.php` | External HTTPS endpoint (public IP or allowlisted CIDR) |

### B. Extended 8 Connector Groups (29 Connectors Across P0–P3)

| Group | Domain (`app/Domain/*`) | Connectors (`CATALOG` IDs) | Auth Method | Controllers | Migration File | Capabilities & Guards |
|---|---|---|---|---|---|---|
| 1. Storage | `Storage` | `s3`, `localfs` | AWS SigV4 Access/Secret Key; Server allow-listed `brain.local_fs.roots` | `StorageConnectorController` (`RunStorageSyncJob`) | `2026_12_18_010000_storage_connectors.php` | S3 XML XXE protection (`LIBXML_NONET`), custom endpoint `NetworkGuard`, symlink escape & path-traversal rejection, incremental sync |
| 2. Atlassian & Notion | `AtlassianNotion` | `notion`, `confluence`, `jira` | Notion internal integration token; Atlassian OAuth 2.0 3LO | `NotionController`, `AtlassianController` (`RunNotionSyncJob`, `RunAtlassianSyncJob`) | `2026_12_18_020000_atlassian_notion_connectors.php` | Page/space/project scoping, 429 retry-after bounded sleeper, incremental cursor/JQL delta |
| 3. CRM | `Crm` | `salesforce`, `hubspot`, `zohocrm` | Per-service OAuth 2.0 (`salesforce` prod/sandbox, `hubspot`, `zohocrm` DC) | `CrmController` (`RunCrmSyncJob`) | `2026_12_18_030000_crm_connectors.php` | Object allowlists, PII field exclusion (`Email`/`Phone` stripped), `nextRecordsUrl` SSRF check, incremental checkpoints |
| 4. Enterprise Systems | `EnterpriseSystems` | `sap`, `odoo`, `servicenow` | Basic / Bearer / OData key (`sap`); JSON-RPC DB credentials (`odoo`); Basic/Bearer (`servicenow`) | `EnterpriseSystemController` (`RunEnterpriseSystemSyncJob`) | `2026_12_18_040000_enterprise_system_connectors.php` | SAP XXE rejection + sensitive field strip; Odoo allowlisted models (HR blocked); ServiceNow host allowlist |
| 5. HR & Identity | `HrIdentity` | `workday`, `darwinbox`, `okta`, `entra` | RaaS Basic Auth (`workday`); API Key/Auth (`darwinbox`); SSWS token (`okta`); OAuth (`entra`) | `HrIdentityController` (`RunHrIdentitySyncJob`) | `2026_12_18_050000_hr_identity_connectors.php` | Strict minimal workforce field projection (`display_name`, `department`, `job_title`, `status`), strict host allowlists |
| 6. Analytics | `AnalyticsConnectors` | `snowflake`, `bigquery`, `powerbi`, `tableau` | Keypair/PAT/OAuth (`snowflake`); GCP Service Account JWT dry-run (`bigquery`); MS OAuth (`powerbi`); PAT (`tableau`) | `AnalyticsConnectorController` (`RunAnalyticsSyncJob`) | `2026_12_18_060000_analytics_connectors.php` | Read-only `SELECT` AST/prefix enforcement, BigQuery `dryRun` byte cap (`1 GiB`), metadata-only BI extraction |
| 7. Catalog, Lineage & Code | `CatalogLineageGithub` | `atlan`, `openmetadata`, `dbt`, `openlineage`, `github` | Bearer/PAT tokens; HMAC-SHA256 webhook signature (`openlineage`); Fine-grained PAT (`github`) | `CatalogLineageGithubController` (`RunClgSyncJob`) | `2026_12_18_070000_catalog_lineage_github_connectors.php` | 20-repo cap (`github`), cursor/offset pagination, HMAC replay/timestamp skew window guard |
| 8. External Intelligence | `ExternalIntelligence` | `gsearch`, `gnews`, `worldbank`, `datagovin`, `mca`, `rbi`, `sebi` | Programmable Search API key (`gsearch`); Open Gov API key (`datagovin`/`mca`); Public RSS/Open API (`gnews`, `worldbank`, `rbi`, `sebi`) | `ExternalIntelligenceController` (`RunExternalIntelSyncJob`) | `2026_12_18_080000_external_intelligence_connectors.php` | Daily query cap (`gsearch`), `LIBXML_NONET` RSS parsing, host-pinned SSRF checks |

---

## 3. Operational Preconditions Note

- All `2026_12_*` connector migrations exist cleanly in `database/migrations/`, and every controller/service degrades with HTTP `409 migration_pending` when tables are not yet migrated.
- No live external vendor API calls or production migrations were executed during this audit.
