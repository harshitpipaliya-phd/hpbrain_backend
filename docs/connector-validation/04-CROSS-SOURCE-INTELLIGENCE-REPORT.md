# Cross-Source Intelligence Validation Report

**Date:** 2026-12-19  
**Test Suite:** `tests/Feature/DatabaseConnector/CrossSourceIntelligenceValidationTest.php`  
**Execution Result:** Verified against real `OrganizationDataProfiler`, `IntelligenceEngine` (`KnowledgeAnalyzer`, `PatternDetector`, `RiskAnalyzer`, `GapDetector`, `OrganizationalStateAnalyzer`, `RecommendationEngine`), `DataCoverageService`, `GraphProjection`, and `GraphOutbox` on isolated synthetic multi-source data (**PASS — 3 scenario tests covering 4 scenarios + 18 existing GraphOutbox/Ingestion pipeline assertions, 111 assertions total**).

---

## 1. Scenario Validation Results

### Scenario 1 — Organisation Intelligence (Documents + Email + SQL Operational Data)
- **Sources Combined (`TENANT_A`):**
  1. SQL DatabaseConnector (`mysql`/`sqlite` external ERP fixture: `students`, `teachers`, `attendance` -> 8 rows across 3 tables)
  2. Google Drive (`google_drive`, `gdrive:conn-doc-1`: 6 policy & playbook documents spanning Sept–Dec 2026)
  3. Gmail (`gmail`, `gmail:conn-mail-1`: 2 operational escalation/audit email metadata records)
- **Observed Intelligence Output:**
  - `OrganizationDataProfiler::profile()` recognized all **5 datasets** and exact total **16 operational records** across `TENANT_A` (and `0` for `TENANT_B`).
  - `IntelligenceEngine::forOrganization()` computed Knowledge Domains for every connector dataset (`dataset:gdrive:conn-doc-1`, `dataset:gmail:conn-mail-1`, plus the 3 SQL tables).
  - `KnowledgeAnalyzer` identified primary classifier axis `category`, established **1 recurring cross-month pattern** (`Policy Doc`, appearing >= 3 times across >= 2 calendar months on `gdrive:conn-doc-1`), calculated confidence components (volume, classification completeness, recency, while dropping unmeasured conclusion/consistency weights honestly instead of scoring `0`), and attached SQL-reproducible `Provenance` pointing back to `hpbrain_operational_records` (`dataset = 'gdrive:conn-doc-1'`, `rows = 6`).
  - `GraphProjection::overview()` projected all **5 `Dataset` nodes** into the organization graph cleanly without altering tenant structure.

### Scenario 2 — Employee Intelligence (Workforce HR + Identity + Confluence Docs)
- **Sources Combined (`TENANT_A`):**
  1. Workday (`workday`, `hri_workday_hr1`: 2 workers with `display_name`, `department`, `job_title`, `status`)
  2. Okta (`okta`, `hri_okta_id1`: active directory account for `'Asha Rao'`)
  3. Confluence (`confluence`, `atlassian_confluence_cf1`: wiki page authored by `'Asha Rao'`)
- **Observed Intelligence Output:**
  - Exact cross-source attribution query confirmed `'Asha Rao'` is traceable across all 3 disparate datasets (`hri_workday_hr1`, `hri_okta_id1`, `atlassian_confluence_cf1`) via `subject_ref` and `owner_name`, preserving `sub_category = 'Academic Operations'` on HR & Identity records.
  - `DataCoverageService::forTenant()` reported `activeSourceCount = 3` and `cleanRatePct = 100.0`.
  - **Measured Limitation:** Without a cross-source identity-linking table binding SaaS emails/names to `hpbrain_people.id`, `ContextGraphService::build(..., 'Person', $personId)` does **not** automatically resolve string-matched `hpbrain_operational_records` into a person's Context Graph activity layer.

### Scenario 3 — Business Intelligence (CRM + Project Tracking + S3 Enterprise Documents)
- **Sources Combined (`TENANT_A`):**
  1. Salesforce (`salesforce`, `crm_salesforce_sf1`: 3 Opportunity records across Oct–Dec 2026)
  2. Jira (`jira`, `atlassian_jira_j1`: deliverable issue `'DEV-101'`)
  3. Amazon S3 (`s3`, `storage_s3_s1`: PDF contract object `'enterprise-renewal-q4.pdf'`)
- **Observed Intelligence Output:**
  - All 3 business datasets flowed through `OrganizationDataProfiler` and `KnowledgeAnalyzer` (`domains >= 3`), surfacing dataset-level volume, classifier completeness, freshness, and concentration metrics across Sales, Engineering, and Document repositories.
  - `DataCoverageService` captured record completeness (`subject_ref`, `owner`, `category`, `occurred_at`) across all 3 datasets simultaneously.

### Scenario 4 — Evidence Validation & End-to-End Traceability
- **Verified Provenance Chain:**
  - Querying `hpbrain_operational_records` (`crm_salesforce_sf1` / `salesforce:Opportunity:006A1`) verified:
    - Exact `import_job_id` linking to `hpbrain_import_jobs` (`import_type = 'salesforce'`, `source_id = 'salesforce:sf1'`, `status = 'completed'`).
    - Non-empty 64-char SHA-256 `row_hash` covering canonical business columns.
    - Embedded `_src_connection` (`sf1`) and `_src_key` (`salesforce:Opportunity:006A1`) inside `payload`.
    - Matching `GraphOutbox` `Dataset` node and `ran_job` (`Dataset -> ImportJob`) relationship rows created during `commitDataset()` for Salesforce, Jira, and S3.
  - Verified that repeating syncs or adding new records preserves strict `TENANT_B` isolation (`0` rows leaked).

---

## 2. Analytical Assessment of Cross-Source Intelligence Depth

| Capability | Current Readiness | Observation |
|---|---|---|
| Unified ingestion & schema normalization | **Operational** | All 14 connector families land cleanly in `hpbrain_operational_records` with `row_hash` + `import_job_id`. |
| Organization-wide domain/pattern/risk synthesis | **Operational** | `IntelligenceEngine` aggregates metrics across every connector dataset in `hpbrain_operational_records` and feeds `ExecutiveIntelligenceInterpreter`. |
| Multi-source operational correlation rules | **Partial Gap** | `OperationalSignalRules` only inspects legacy hardcoded dataset names (`complaint`, `work_order`, `school_fee`, `attendance`, `academic`, `helpdesk_month`) — connector datasets do not emit cross-source operational signals yet. |
| AI / GraphRAG semantic text search over connector docs | **Partial Gap** | `RetrievalService::searchDocuments()` searches `hpbrain_knowledge_assets` (with embeddings), whereas connector document excerpts (`GoogleDrive`, `SharePoint`, `Notion`, `Confluence`, `Slack`, `Gmail`, `S3`) are stored in `hpbrain_operational_records.payload` and are not yet mirrored/chunked into `KnowledgeIngestionService` (`hpbrain_knowledge_assets`). |
