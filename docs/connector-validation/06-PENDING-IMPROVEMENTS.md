# Pending Improvements (Prioritised Action List)

**Date:** 2026-12-19

---

## Critical

*None remaining after Phase 6 fixes (broken CRM mock pagination fixed; `Dataset -> ran_job -> ImportJob` `GraphOutbox` lineage added cleanly in `IngestionService::commitDataset`).*

---

## High

### 1. Bridge Connector Document Excerpts into RAG Knowledge Ingestion (`hpbrain_knowledge_assets`)
- **Reason:** Document, messaging, and email connectors (`GoogleDrive`, `SharePoint`, `OneDrive`, `Notion`, `Confluence`, `Slack`, `Teams`, `Gmail`, `S3`, `LocalFs`) extract rich text excerpts into `hpbrain_operational_records.payload`, whereas `RetrievalService::searchDocuments()` and `GraphRagContextBuilder::build()` query embedded chunks in `hpbrain_knowledge_assets`.
- **Impact:** Asking AI Assistant / Knowledge Ask questions over uploaded Drive/Notion/Slack content does not retrieve semantic chunks from connector syncs unless ingested separately into `hpbrain_knowledge_assets`.
- **Recommended Resolution:** Add an opt-in, tenant-scoped `ConnectorDocumentProjector` listener after `IngestionService::commitDataset()` completes for document-type sources (`google_drive`, `sharepoint`, `notion`, `confluence`, `s3`, `localfs`), writing redacted, idempotent assets to `hpbrain_knowledge_assets` and queueing `KnowledgeIngestionService::ingestAsset()` while preserving `tenant_id` and source revocation cleanup rules.

### 2. Cross-Source Entity & Identity Resolution (`subject_ref` / `owner_name` -> `Person` / `Department`)
- **Reason:** Connectors normalize actor/subject fields as plain text (`subject_ref`, `owner_name`, `sub_category`), and `ContextGraphService` queries `hpbrain_signals` / `hpbrain_decisions` keyed by canonical `Person` / `Department` IDs (`related_entity_id`).
- **Impact:** Scenario 2 (Employee Intelligence) confirmed `'Asha Rao'` appears consistently across Workday, Okta, and Confluence `hpbrain_operational_records`, yet `ContextGraphService` (`Person` view) does not automatically attribute those external connector events to `hpbrain_people` rows.
- **Recommended Resolution:** Build an explicit, draft-then-confirm or verified-directory-key matcher (mirroring `CrossProductIdentityResolver`) that maps verified `workday`/`okta`/`entra` employee identifiers to `hpbrain_people.id` per tenant without unverified fuzzy merging.

---

## Medium

### 3. Connector-Aware Rules in `OperationalSignalRules`
- **Reason:** `OperationalSignalRules::rulesFor()` (`app/Domain/Signals/OperationalSignalRules.php:45-88`) only triggers signal generation for 6 legacy dataset names (`complaint`, `work_order`, `helpdesk_month`, `school_fee`, `attendance`, `academic`).
- **Impact:** Synced connector datasets (CRM stalled deals, Jira high-priority backlog anomalies, ServiceNow/SAP open incidents, Okta inactive/failed accounts) feed `IntelligenceEngine` (`KnowledgeAnalyzer`, `PatternDetector`, `RiskAnalyzer`) cleanly, but never raise actionable operational `Signal` + `Evidence` rows for `Signals` -> `Cases` -> `Decisions` loop processing.
- **Recommended Resolution:** Register connector-type rule sets keyed on `hpbrain_data_sources.config['connector_type']` (with threshold guards and deduplicating `rule_key`s via `OperationalSignalWriter`), flowing into the existing `ObservationMade` event store.

### 4. Align `hpbrain_data_sources.source_key` vs `dataset` Lookup in `GraphProjection::datasetRows()`
- **Reason:** `GraphProjection::datasetRows()` (`app/Domain/Graph/GraphProjection.php:3914-3932`) indexes `hpbrain_data_sources` by `source_key`, while most connectors store `source_key` as `<service>:<uuid>` and `dataset` as `<group>_<service>_<prefix>` inside `config['dataset']`.
- **Impact:** Graph `Dataset` nodes for connectors fall back to raw dataset IDs (`crm_salesforce_...`) instead of human `display_name`, `sourceType`, and `lastSynced` metadata when `source_key !== dataset`.
- **Recommended Resolution:** Update `GraphProjection::datasetRows()` to also index `hpbrain_data_sources` by decoded `config['dataset']` (falling back to `source_key`), preserving backward compatibility.

### 5. Live Cloud Integration Verification (Sandbox / Staging Secrets)
- **Reason:** All 14 connector families are verified end-to-end against `Http::fake`, in-memory SQLite, and local files, while real external vendor APIs (Google, Microsoft Entra/Graph, Slack, Salesforce, HubSpot, Zoho, Notion, Atlassian, SAP, Odoo, ServiceNow, Workday, Darwinbox, Okta, Snowflake, BigQuery, Power BI, Tableau, Atlan, OpenMetadata, dbt, GitHub, External feeds) are unreachable without tenant credentials/sandbox accounts.
- **Impact:** Upstream vendor API payload drift (optional response fields or pagination quirks not covered by test fixtures) remains unverified until run against live vendor sandboxes.
- **Recommended Resolution:** Execute staged smoke syncs against vendor sandbox apps with operator test accounts and run `php artisan migrate` prior to production rollout.

---

## Low

### 6. Extract Framework-Agnostic Connector Adapter Package for K-12 & G2G
- **Reason:** Connector HTTP clients, normalizers, SSRF guards (`NetworkGuard`), and `DataSource` contracts currently sit inside `app/Domain/*` alongside Laravel controller/repository classes.
- **Impact:** Direct copy/paste into K-12 or G2G would risk drift in SSRF rules, SigV4 signing, or rate-limit handling.
- **Recommended Resolution:** Extract `*Client`, `*Normalizer`, `*Source`, `NetworkGuard`, and `TextExcerpt` into a versioned internal Composer library (`packages/enterprise-connect`) consumed independently by EB, K-12, and G2G.

### 7. Pre-existing Unrelated Repo Gaps Observed (Outside Connector Scope)
- **`FiberValleyImportTest`:** Fails if PHP runtime lacks `ext-zip` (`ZipArchive` missing on local PHP build).
- **`web/src/components/people/PersonCreate.tsx:56`:** Pre-existing lint item outside connector files.
- **Pending Migrations:** Operators must run `php artisan migrate` to apply `2026_12_16_*`, `2026_12_17_*`, and `2026_12_18_*` migrations before enabling connectors on an unmigrated DB (until then, APIs safely return `409 migration_pending`).
