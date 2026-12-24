# Connector Reusability Assessment: EB, ScholarClone K-12 & G2G

**Date:** 2026-12-19  
**Constraint:** Read-only assessment of `hp-enterprise-brain`; no modifications made to K-12 or G2G codebases.

---

## 1. Architectural Separation Summary

The Enterprise Brain connector subsystem is already split cleanly into **product-agnostic infrastructure** and **EB-specific product layers**, making cross-product reuse realistic with modest extraction:

| Layer | Existing EB Implementation | Product-Agnostic? | Reuse Verdict (EB / K-12 / G2G) |
|---|---|---|---|
| **1. Common Ingestion Seam** | `DataSource` interface + `IngestionBatch` (`app/Domain/Ingestion/`) | Yes | Reusable verbatim as a shared Composer package (`enterprise-connect/core`) across EB, K-12, and G2G. |
| **2. Network & Security Guards** | `NetworkGuard` (`app/Domain/DatabaseConnector/`), `CrmRules`, `HrIdentityRules`, `RestRules`, `ExternalIntelRules` SSRF/IP-pinning, `LIBXML_NONET`, `TextExcerpt` | Yes | Directly reusable across K-12 and G2G to guarantee consistent SSRF/XXE/secret-redaction safety. |
| **3. Encrypted Credential & OAuth Handling** | Per-tenant sealed settings/tokens (`app('encrypter')`), signed HMAC state (`tenant_id + user_id + service + exp`), `429 Retry-After` injectable sleeper clients | Mostly (depends on Laravel `encrypter` & DB repositories) | Reusable if `TenantContextInterface` + `CredentialStoreInterface` replace hardcoded `hpbrain_*` table names and `Jwt::issueAccess` assumptions. |
| **4. Vendor Adapters (`Sources/` + Clients)** | All 14 domain clients + normalizers (`DatabaseConnector`, `GoogleDrive`, `Microsoft`, `GoogleWorkspace`, `Slack`, `RestConnector`, `Storage`, `AtlassianNotion`, `Crm`, `EnterpriseSystems`, `HrIdentity`, `AnalyticsConnectors`, `CatalogLineageGithub`, `ExternalIntelligence`) | Yes | Vendor wire protocols, pagination, delta tokens, and PII-minimizing normalizers contain zero EB-only business logic and can be extracted 1:1. |
| **5. Canonical Storage & Entity Resolution** | `hpbrain_operational_records`, `hpbrain_data_sources`, `hpbrain_import_jobs`, `EntityResolver`, `CrossProductIdentityResolver` (`cross_product_identity_links`) | EB-specific table names (`hpbrain_*`, `sub_institute_id`) | Tables and `EntityResolver` / `CrossProductIdentityResolver` intentionally separate tenant schemas per product. |
| **6. Product Intelligence Workflows** | `OrganizationDataProfiler`, `IntelligenceEngine`, `OperationalSignalRules`, `ContextGraphService` (`Person`, `Department`, `Organization` vs K-12 `Learner`) | Product-specific | Must stay inside each product (`ContextGraphService` docblock explicitly notes K-12 is learner-centric vs EB org/department/person-centric). |

---

## 2. Product-by-Product Integration Readiness

### A. Enterprise Brain (EB)
- **Status:** Operational (`14` backend domains, `43` catalogue entries in UI, `settings.manage` RBAC, `TenantOwnedTables` dynamic tenant purge discovery).
- **Existing Cross-Product Seam:** `CrossProductIdentityResolver` (`app/Domain/Universal/CrossProductIdentityResolver.php`, verified by `CrossProductIdentityResolverEbTest`) resolves `k12_user_id` / `g2g_user_id` <-> `eb_person_id` only after explicit confirmation (`status = 'confirmed'`), never auto-merging unverified identities.

### B. ScholarClone K-12
- **Needs:** SIS/LMS records (`Student`, attendance, exam marks, Google Classroom / Google Drive / Microsoft Teams / OneDrive / SQL ERP connectors), guardian/faculty privacy filtering, and learner-centric Context Graph mapping.
- **Fit & Required Adaptation:**
  - K-12 can reuse all vendor clients (`GoogleDrive`, `Microsoft`, `GoogleWorkspace`, `DatabaseConnector`, `Storage`, `AnalyticsConnectors`) to normalize external streams into `IngestionBatch`.
  - **Gap:** EB controllers bind `permission:settings.manage`, `Jwt` tenant middleware (`tenantId`), and `hpbrain_*` connection tables directly inside `App\Repositories\*`. K-12 uses `sub_institute_id` / product auth middleware and K-12 sink repositories.

### C. G2G (Gov / Enterprise Operations)
- **Needs:** Document & citizen/department ticketing stores (`S3`, `LocalFs`, `SAP`, `ServiceNow`, `Jira`, `Confluence`, `ExternalIntelligence` RSS/data.gov.in/RBI/SEBI/WorldBank, `SQL` connectors).
- **Fit & Required Adaptation:**
  - `ExternalIntelligence`, `Storage`, `EnterpriseSystems`, `DatabaseConnector`, and `RestConnector` align directly with G2G public-sector & enterprise operational intelligence.
  - **Gap:** Same tight coupling to Laravel app controllers/repositories (`hpbrain_*`) and `config/brain.php` keys.

---

## 3. Tenant, Credential & Permission Isolation Guarantee Model

To let EB, K-12, and G2G reuse connectors **without** sharing tenant data, credentials, or permissions improperly:
1. **Zero Shared Credential Tables:** Each product deploys its own database/schema and encrypts secrets with its own `APP_KEY`. Never centralize OAuth tokens or connection rows in a cross-product shared table.
2. **Adapter Contract Extraction:** Extract `NetworkGuard`, vendor `*Client`, `*Normalizer`, and `*Source` classes into a stateless PHP package (`app/Packages/Connectors` or Composer library) accepting DTO configs (`ClientCredentials`, `SyncCursor`, `HostAllowlist`) rather than querying `hpbrain_*` directly.
3. **Product Sink & RBAC Adapter per Host:** Each product implements its own controller middleware (`permission:settings.manage` in EB, equivalent admin permission in K-12/G2G), connection repository, and `IngestionSink` (writing to `hpbrain_operational_records` in EB vs K-12/G2G's own scoped tables).
4. **Controlled Identity Bridging:** Only `CrossProductIdentityResolver` (`confirmed` opt-in rows) bridges person identities across EB, K-12, and G2G when explicitly linked by an administrator.
