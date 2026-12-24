# Knowledge Graph & Provenance Validation Report

**Date:** 2026-12-19  
**Components Audited:** `IngestionService`, `GraphOutbox`, `GraphProjection`, `GraphVocabulary`, `ContextGraphService`, `GraphRagContextBuilder`, `DataCoverageService`, `OperationalSignalRules`, `EntityResolver`.

---

## 1. Ingestion-to-Graph Pipeline Architecture

1. **Connector -> Operational Dataset Seam (`IngestionService::commitDataset()`):**
   - Every connector authenticates externally (read-only), normalizes source records into canonical headers (`external_ref`, `subject_ref`, `category`, `sub_category`, `owner`, `state`, `evidence_timestamp`, optional `measure`), registers a row in `hpbrain_data_sources` (`source_type = 'dataset'`), and calls `IngestionService::preview()` + `commit()`.
   - `commitDataset()` deduplicates keys, assigns deterministic UUIDv5 IDs (`uuid5(ID_NAMESPACE, "operational-record|{$tenantId}|{$dataset}|{$naturalKey}")`), computes `row_hash` (`sha256`), inserts/upserts rows in `hpbrain_operational_records`, records per-job counts in `hpbrain_import_jobs` (`status = completed` + `rollback_data`), and stamps `hpbrain_data_sources.last_synced_at`.

2. **Provenance & Traceability Chain (Verified):**
   - Each record in `hpbrain_operational_records` preserves:
     - `tenant_id` (derived strictly from JWT / signed OAuth / verified connection row)
     - `dataset` + `natural_key` + `row_hash` (idempotent deduplication & change detection)
     - `import_job_id` -> FK/lookup into `hpbrain_import_jobs` (`import_type`, `source_id`, `source_ref`, timestamps)
     - `payload` JSON retaining `_src_connection`, `_src_key`, `_src_account`, or `_src_table` / `_src_org` metadata while omitting credentials/PII (`password_hash`, `Email`, `Phone`).

---

## 2. Phase 3 Defect Found & Remediated

### Missing `Dataset` & `ran_job` GraphOutbox Events in `commitDataset()`
- **Finding:** `IngestionService::commit()` (the Signal/CSV upload path) emitted `$this->outbox->relationship($tenantId, 'ran_job', 'Dataset', $batch->sourceKey, 'ImportJob', $jobId)` into `hpbrain_kg_graph_outbox`, whereas `IngestionService::commitDataset()` returned before reaching line 180 and **never emitted `Dataset` nodes or `ran_job` relationships** for any connector sync.
- **Resolution Applied (`IngestionService.php`):** Added idempotent `GraphOutbox::node($tenantId, 'Dataset', $dataset, ...)` and `GraphOutbox::relationship($tenantId, 'ran_job', 'Dataset', $dataset, 'ImportJob', $jobId)` inside `commitDataset()` on job start. Because `GraphOutbox` already checks `md5(idempotency_key)` and degrades gracefully if `hpbrain_kg_graph_outbox` is absent in minimal test schemas, this is 100% backward compatible.
- **Verified By:** `CrossSourceIntelligenceValidationTest`, `GraphOutboxProducerTest`, `GraphDrainAndReconcileTest`, `IngestionCommitPipelineTest` (**ALL PASS**).

---

## 3. Graph Boundaries & Validated Invariants

| Validation Criterion | Measured Behaviour | Evidence / Test Coverage |
|---|---|---|
| **1. Normalization accuracy** | Connector normalizers project heterogeneous vendor payloads into canonical columns (`subject_ref`, `category`, `sub_category`, `owner_name`, `status`, `occurred_at`, `metric_value`) without mutating raw source systems. | Per-connector tests + `CrossSourceIntelligenceValidationTest` |
| **2. Entity & Identity resolution** | `EntityResolver` resolves mapped ERP entities (`Organization`, `Person`, `Department`, `Position`, `Student`) and fails closed when unmapped. *Limitation:* No automatic identity resolution merges external SaaS users (e.g. `Slack`/`Jira`/`Okta` users) into `hpbrain_people` rows yet (`subject_ref` / `owner_name` remain string attributes on operational rows). | `EntityResolver.php`, `CrossSourceIntelligenceValidationTest` |
| **3. Graph node/edge projection** | `GraphProjection::overview()` dynamically reads `hpbrain_operational_records` + `hpbrain_data_sources` and emits `Dataset` nodes linked via `Organization -[:contains]-> Dataset` edges up to `24` top datasets. `GraphOutbox` now receives `Dataset -[:ran_job]-> ImportJob` for every connector run. | `GraphProjection::datasetRows()`, `GraphPathAndSourceTest`, `CrossSourceIntelligenceValidationTest` |
| **4. Signal & ContextGraph reachability** | *Important Architectural Boundary:* Connector rows land in `hpbrain_operational_records`, NOT `hpbrain_signals`/`hpbrain_evidence` directly. `OperationalSignalRules` currently evaluates only 6 legacy dataset keys (`complaint`, `work_order`, `helpdesk_month`, `school_fee`, `attendance`, `academic`). Therefore, newly synced SaaS/CRM/HR/Workspace connector datasets feed `OrganizationDataProfiler` + `IntelligenceEngine` + `GraphProjection` `Dataset` nodes directly, **but do not automatically raise rows in `hpbrain_signals` or `ContextGraphService` (`personActivity`)** without connector-specific signal rules or asset ingestion. | `OperationalSignalRules.php:45-88`, `ContextGraphService.php:90-140`, `GraphRagContextBuilder.php:79-85` |
| **5. `hpbrain_data_sources.source_key` vs `dataset` lookup** | In `GraphProjection::datasetRows()` (line 3914), metadata lookup indexes `hpbrain_data_sources` by `source_key` and matches against `hpbrain_operational_records.dataset`. When a connector uses a different string for `dataset` than `source_key` (e.g. `salesforce:sf1` vs `crm_salesforce_sf1`), the graph `Dataset` node falls back to displaying the `dataset` slug as `name` instead of `display_name`. | `GraphProjection.php:3914-3932`, logged in `06-PENDING-IMPROVEMENTS.md` |
| **6. Duplicate & Tenant Isolation** | `datasetRecordId` hashes `(tenant_id, dataset, natural_key)`, preventing cross-tenant collisions and idempotently deduping/updating existing rows. `GraphProjection`, `OrganizationDataProfiler`, and `GraphOutbox` enforce strict `tenant_id` predicates on every query. | `CrossTenantIsolationTest`, `CrossSourceIntelligenceValidationTest`, `DataCoverageTest` |
