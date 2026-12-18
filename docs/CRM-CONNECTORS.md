# CRM Connectors (Salesforce, HubSpot, Zoho CRM)

Read-only CRM ingestion connectors for **Salesforce** (`salesforce`), **HubSpot** (`hubspot`), and **Zoho CRM** (`zohocrm`). Imports normalized CRM records into `hpbrain_operational_records` via `IngestionService` (`upsert`, `measure_optional`).

Code:
- `app/Domain/Crm/*` (`CrmException`, `CrmRules`, `CrmNormalizer`, `CrmClient`, `CrmService`)
- `app/Domain/Ingestion/Sources/CrmSource.php`
- `app/Jobs/RunCrmSyncJob.php`
- `app/Http/Controllers/Api/CrmController.php`
- `app/Repositories/CrmSettingsRepository.php`, `app/Repositories/CrmConnectionRepository.php`
- Migration: `database/migrations/2026_12_18_030000_crm_connectors.php`

## Privacy-first design (no personal PII stored by default)

To minimize personal data exposure in the intelligence layer, these connectors enforce a strict field allowlist at query time **and** during normalization:

- **Excluded fields:** `email`, `phone`, `mobile`, `fax`, street/mailing/billing/shipping `address`, and personal contact `first_name` / `last_name` are **never** requested from the upstream API and **never** written to `hpbrain_operational_records`.
- **Normalized schema:** Every imported record is mapped exclusively to:
  - `id` — upstream CRM record ID
  - `object_type` — selected CRM object (`Opportunity`, `deals`, `Deals`, etc.)
  - `name_or_title` — record name, deal/account name, ticket subject, or job title/company (fallback `<ObjectType> #<id>`)
  - `stage_or_status` — pipeline stage, lifecycle stage, type, status, or department
  - `owner` — owner name or owner ID
  - `amount` — numeric deal/revenue amount when applicable
  - `occurred_at` — UTC ISO-8601 `LastModifiedDate` / `hs_lastmodifieddate` / `Modified_Time`
  - `description_excerpt` — HTML-stripped, whitespace-normalized excerpt capped at `brain.crm.text_excerpt_chars` (default `2000`)
- **Provenance:** `_src_connection`, `_src_key` (`<service>:<object_type>:<id>`), `_src_account`.

## Supported services, OAuth 2.0 hosts, and safe objects

Every tenant stores its own OAuth app `client_id` and encrypted `client_secret` in `hpbrain_crm_settings` (never returned by the API; no `.env` fallback credentials).

### 1. Salesforce (`salesforce`)
- **Environment option:** `env` = `login` (default) or `test` (sandbox).
- **Authorize & Token hosts:** Strictly `https://login.salesforce.com` or `https://test.salesforce.com`.
- **Scopes:** `api refresh_token`.
- **Instance validation:** `instance_url` from the token response must match `https://<sub.>(salesforce.com|force.com|my.salesforce.com)` with no userinfo, no non-443 port, and public-only IP resolution via `NetworkGuard`.
- **Safe objects:** `Account`, `Contact`, `Opportunity`, `Lead`, `Case`.
- **Query & pagination:** Read-only SOQL `SELECT <safe fields> FROM <Object> WHERE LastModifiedDate >= <iso> ORDER BY LastModifiedDate ASC`. `nextRecordsUrl` cursors are strictly validated against the connected instance host.

### 2. HubSpot (`hubspot`)
- **Authorize URL:** `https://app.hubspot.com/oauth/authorize`.
- **Token & API host:** Strictly `https://api.hubapi.com` (`POST /oauth/v1/token`).
- **Scopes:** `crm.objects.companies.read crm.objects.contacts.read crm.objects.deals.read tickets`.
- **Safe objects:** `companies`, `contacts`, `deals`, `tickets`.
- **Query & pagination:** CRM v3 Search (`POST /crm/v3/objects/<object>/search`) filtering on `hs_lastmodifieddate >= <epoch_ms>` sorted ascending with `after` paging.

### 3. Zoho CRM (`zohocrm`)
- **Data center option:** `dc` in `com | in | eu | com.au | jp | ca | sa` (default `com`).
- **Auth host:** `https://accounts.zoho.<dc>`.
- **API host:** `https://www.zohoapis.<dc>` (if `api_domain` is returned in the token response, it is strictly validated against `https://www.zohoapis.(com|in|eu|com.au|jp|ca|sa)` and `NetworkGuard`).
- **Scope:** `ZohoCRM.modules.READ`.
- **Safe objects:** `Accounts`, `Contacts`, `Deals`, `Leads`.
- **Query & pagination:** v6 Records API (`GET /crm/v6/<Module>`) with `If-Modified-Since` header and `page_token` cursor pagination.

## Security & operational guarantees

- **SSRF & transport safety:** HTTPS only, no redirects followed (`allow_redirects => false`), 5 MB response cap, `NetworkGuard` DNS resolution + `CURLOPT_RESOLVE` IP pinning, and OAuth tokens sent exclusively in `Authorization` headers.
- **Tenant isolation:** Authenticated routes take the tenant strictly from the verified JWT (`settings.manage` permission required, no `{tenantId}` route parameter). The public `GET crm/callback` (`throttle:30,1`) trusts only encrypted, expiring OAuth state binding `tenant + user + service`.
- **Sync & idempotency:** Atomic sync claim (`sync_active` 409 if running; stale after 30 minutes). Clean, non-truncated runs advance encrypted per-object checkpoints; records are upserted by `_src_key`. Deletions in the upstream CRM are not propagated.
- **Rate limits:** `429` / `503` responses retry up to 3 times honoring `Retry-After` (bounded, via injectable sleeper).
- **Graceful degradation:** Missing migration tables return `ready: false` on `GET crm` and `409 migration_pending` on mutations without leaking SQL.
