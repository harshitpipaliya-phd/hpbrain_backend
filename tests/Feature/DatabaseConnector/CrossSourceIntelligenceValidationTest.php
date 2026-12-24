<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\Graph\GraphProjection;
use App\Domain\Ingestion\DataCoverageService;
use App\Domain\Ingestion\IngestionBatch;
use App\Domain\Ingestion\IngestionService;
use App\Domain\Intelligence\IntelligenceEngine;
use App\Domain\Intelligence\OrganizationDataProfiler;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * End-to-end validation of Phase 3 (Knowledge Graph & Provenance) and
 * Phase 4 (Cross-Source Intelligence scenarios across multiple connectors).
 *
 * Uses synthetic multi-source batches routed through the real
 * IngestionService::preview()/commit() seam alongside SQL DatabaseConnector
 * ingestion, then executes OrganizationDataProfiler, IntelligenceEngine,
 * DataCoverageService, GraphProjection, and GraphOutbox verification.
 */
final class CrossSourceIntelligenceValidationTest extends ConnectorTestCase
{
    private function ingestConnectorBatch(
        string $tenantId,
        string $sourceType,
        string $sourceKey,
        string $dataset,
        string $displayName,
        array $fieldMap,
        array $rows,
    ): string {
        $now = gmdate('Y-m-d H:i:s');

        DB::table('hpbrain_data_sources')->updateOrInsert(
            ['tenant_id' => $tenantId, 'source_key' => $sourceKey],
            [
                'id' => Uuid::uuid4()->toString(),
                'source_type' => 'dataset',
                'display_name' => $displayName,
                'universal_entity' => null,
                'config' => json_encode([
                    'dataset' => $dataset,
                    'connector_type' => $sourceType,
                    'measure_optional' => true,
                    'sync_mode' => 'upsert',
                ]),
                'field_map' => json_encode($fieldMap),
                'is_active' => 1,
                'created_by' => 'system',
                'created_date' => $now,
                'updated_date' => $now,
            ]
        );

        $batch = new IngestionBatch(
            tenantId: $tenantId,
            sourceKey: $sourceKey,
            sourceType: $sourceType,
            syncType: 'incremental_sync',
            rows: $rows,
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            sourceRef: $sourceType.':'.$sourceKey,
        );

        /** @var IngestionService $ingestion */
        $ingestion = app(IngestionService::class);
        $preview = $ingestion->preview($batch, 'user-'.$tenantId, $fieldMap);
        $jobId = (string) $preview['job']['id'];

        $ingestion->commit($jobId, $batch, $fieldMap, 'user-'.$tenantId);

        return $jobId;
    }

    public function test_scenario_1_organisation_intelligence_combines_docs_email_and_sql_operational_data(): void
    {
        // 1) Operational ERP via SQL DatabaseConnector (8 rows across 3 tables)
        $dbId = $this->approvedConnection(self::TENANT_A);
        $this->api('POST', "db-connections/{$dbId}/sync", [], self::TENANT_A)->assertStatus(202);

        // 2) Organisational Documents (Google Drive) across 3 months for trend/domain coverage
        $this->ingestConnectorBatch(
            self::TENANT_A,
            'google_drive',
            'gdrive:conn-doc-1',
            'gdrive:conn-doc-1',
            'Google Drive — Academic Policies',
            ['external_ref' => '_src_key', 'subject_ref' => 'name', 'category' => 'mime_type', 'owner' => 'owner_name', 'state' => 'status', 'evidence_timestamp' => 'modified_time'],
            [
                ['_src_key' => 'gd:f1', '_src_connection' => 'conn-doc-1', 'name' => 'Attendance Escalation SOP', 'mime_type' => 'Policy Doc', 'owner_name' => 'Asha Rao', 'status' => 'approved', 'modified_time' => '2026-09-10T10:00:00Z'],
                ['_src_key' => 'gd:f2', '_src_connection' => 'conn-doc-1', 'name' => 'Fee Waiver Guidelines', 'mime_type' => 'Policy Doc', 'owner_name' => 'Asha Rao', 'status' => 'approved', 'modified_time' => '2026-10-12T10:00:00Z'],
                ['_src_key' => 'gd:f3', '_src_connection' => 'conn-doc-1', 'name' => 'Q4 Operations Handbook', 'mime_type' => 'Policy Doc', 'owner_name' => 'B. Nair', 'status' => 'approved', 'modified_time' => '2026-11-05T10:00:00Z'],
                ['_src_key' => 'gd:f4', '_src_connection' => 'conn-doc-1', 'name' => 'Data Retention Charter', 'mime_type' => 'Policy Doc', 'owner_name' => 'Asha Rao', 'status' => 'approved', 'modified_time' => '2026-12-02T10:00:00Z'],
                ['_src_key' => 'gd:f5', '_src_connection' => 'conn-doc-1', 'name' => 'Onboarding Checklist', 'mime_type' => 'Playbook', 'owner_name' => 'B. Nair', 'status' => 'draft', 'modified_time' => '2026-10-20T10:00:00Z'],
                ['_src_key' => 'gd:f6', '_src_connection' => 'conn-doc-1', 'name' => 'Incident Triage Runbook', 'mime_type' => 'Playbook', 'owner_name' => 'B. Nair', 'status' => 'approved', 'modified_time' => '2026-11-21T10:00:00Z'],
            ]
        );

        // 3) Organisational Emails (Gmail) referencing shared topics & owners
        $this->ingestConnectorBatch(
            self::TENANT_A,
            'gmail',
            'gmail:conn-mail-1',
            'gmail:conn-mail-1',
            'Gmail — Leadership Ops',
            ['external_ref' => '_src_key', 'subject_ref' => 'subject', 'category' => 'label', 'owner' => 'from', 'state' => 'status', 'evidence_timestamp' => 'sent_at'],
            [
                ['_src_key' => 'gm:m1', '_src_connection' => 'conn-mail-1', 'subject' => 'Attendance Escalation Follow-up', 'label' => 'Operations', 'from' => 'Asha Rao', 'status' => 'reviewed', 'sent_at' => '2026-10-15T09:00:00Z'],
                ['_src_key' => 'gm:m2', '_src_connection' => 'conn-mail-1', 'subject' => 'Fee Collection Audit Review', 'label' => 'Finance', 'from' => 'B. Nair', 'status' => 'reviewed', 'sent_at' => '2026-11-18T11:30:00Z'],
            ]
        );

        // Run real OrganizationDataProfiler & IntelligenceEngine
        $profile = app(OrganizationDataProfiler::class)->profile(self::TENANT_A);
        $intel = app(IntelligenceEngine::class)->forOrganization(self::TENANT_A, true);
        $overview = app(GraphProjection::class)->overview(self::TENANT_A);

        $datasetNames = array_column($profile['datasets'], 'dataset');
        $this->assertContains('gdrive:conn-doc-1', $datasetNames);
        $this->assertContains('gmail:conn-mail-1', $datasetNames);
        $this->assertCount(5, $datasetNames, '3 SQL tables + Drive + Gmail datasets');
        $this->assertSame(16, $profile['totals']['operationalRecords']);

        // Intelligence Knowledge Domains reflect all 5 ingested datasets with explicit provenance
        $domainKeys = array_column($intel['knowledge']['domains'], 'key');
        $this->assertContains('dataset:gdrive:conn-doc-1', $domainKeys);
        $this->assertContains('dataset:gmail:conn-mail-1', $domainKeys);

        $gdriveDomain = collect($intel['knowledge']['domains'])->firstWhere('key', 'dataset:gdrive:conn-doc-1');
        $this->assertNotNull($gdriveDomain);
        $this->assertSame(1, $gdriveDomain['patterns'], '3 monthly Policy Doc records establish 1 recurring pattern');
        $this->assertSame('Policy Doc', $gdriveDomain['topPattern']);
        $prov = $gdriveDomain['provenance']->jsonSerialize();
        $this->assertSame('hpbrain_operational_records', $prov['sources'][0]['table']);
        $this->assertSame('gdrive:conn-doc-1', $prov['sources'][0]['filter']['dataset']);
        $this->assertSame(6, $prov['sources'][0]['rows']);

        // GraphProjection exposes all 5 Dataset nodes without corrupting org/tenant boundaries
        $graphDatasets = array_values(array_filter($overview['nodes'], fn (array $n): bool => $n['label'] === 'Dataset'));
        $this->assertCount(5, $graphDatasets);

        // GraphOutbox received idempotent Dataset + ran_job -> ImportJob entries for connector batches
        $outboxDatasetNodes = DB::table('hpbrain_kg_graph_outbox')
            ->where('tenant_id', self::TENANT_A)
            ->where('kind', 'node')
            ->where('label', 'Dataset')
            ->pluck('entity_id')
            ->all();
        $this->assertContains('gdrive:conn-doc-1', $outboxDatasetNodes);
        $this->assertContains('gmail:conn-mail-1', $outboxDatasetNodes);

        $ranJobs = DB::table('hpbrain_kg_graph_outbox')
            ->where('tenant_id', self::TENANT_A)
            ->where('kind', 'relationship')
            ->where('rel_type', 'ran_job')
            ->count();
        $this->assertGreaterThanOrEqual(5, $ranJobs);

        // Tenant B sees strictly 0 intelligence/datasets/outbox
        $tenantBProfile = app(OrganizationDataProfiler::class)->profile(self::TENANT_B);
        $this->assertSame(0, $tenantBProfile['totals']['operationalRecords']);
        $this->assertSame(0, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', self::TENANT_B)->count());
    }

    public function test_scenario_2_employee_intelligence_combines_hr_identity_and_org_documents(): void
    {
        // HR (Workday) + Identity (Okta) + Org Docs (Confluence)
        $this->ingestConnectorBatch(
            self::TENANT_A,
            'workday',
            'workday:hr1',
            'hri_workday_hr1',
            'Workday Workforce',
            ['external_ref' => '_src_key', 'subject_ref' => 'display_name', 'category' => 'record_type', 'sub_category' => 'department', 'owner' => 'job_title', 'state' => 'status', 'evidence_timestamp' => 'occurred_at'],
            [
                ['_src_key' => 'workday:emp:E101', '_src_connection' => 'hr1', 'display_name' => 'Asha Rao', 'record_type' => 'worker', 'department' => 'Academic Operations', 'job_title' => 'Operations Lead', 'status' => 'active', 'occurred_at' => '2026-10-01T00:00:00Z'],
                ['_src_key' => 'workday:emp:E102', '_src_connection' => 'hr1', 'display_name' => 'B. Nair', 'record_type' => 'worker', 'department' => 'Finance', 'job_title' => 'Controller', 'status' => 'active', 'occurred_at' => '2026-10-01T00:00:00Z'],
            ]
        );

        $this->ingestConnectorBatch(
            self::TENANT_A,
            'okta',
            'okta:id1',
            'hri_okta_id1',
            'Okta Directory',
            ['external_ref' => '_src_key', 'subject_ref' => 'display_name', 'category' => 'record_type', 'sub_category' => 'department', 'owner' => 'job_title', 'state' => 'status', 'evidence_timestamp' => 'occurred_at'],
            [
                ['_src_key' => 'okta:user:u101', '_src_connection' => 'id1', 'display_name' => 'Asha Rao', 'record_type' => 'user', 'department' => 'Academic Operations', 'job_title' => 'Operations Lead', 'status' => 'ACTIVE', 'occurred_at' => '2026-11-01T00:00:00Z'],
            ]
        );

        $this->ingestConnectorBatch(
            self::TENANT_A,
            'confluence',
            'confluence:cf1',
            'atlassian_confluence_cf1',
            'Confluence Ops Wiki',
            ['external_ref' => '_src_key', 'subject_ref' => 'title', 'category' => 'space_name', 'owner' => 'author', 'evidence_timestamp' => 'modified_at'],
            [
                ['_src_key' => 'confluence:page:900', '_src_connection' => 'cf1', 'title' => 'Academic Operations Ownership Matrix', 'space_name' => 'OPS', 'author' => 'Asha Rao', 'modified_at' => '2026-11-12T12:00:00Z'],
            ]
        );

        // Verify cross-source subject_ref matching for 'Asha Rao' across all 3 sources
        $matches = DB::table('hpbrain_operational_records')
            ->where('tenant_id', self::TENANT_A)
            ->where(function ($q) {
                $q->where('subject_ref', 'Asha Rao')->orWhere('owner_name', 'Asha Rao');
            })
            ->orderBy('dataset')
            ->get(['dataset', 'natural_key', 'subject_ref', 'owner_name', 'sub_category']);

        $this->assertCount(3, $matches, 'Asha Rao is traceable across Workday, Okta, and Confluence');
        $this->assertEqualsCanonicalizing(
            ['atlassian_confluence_cf1', 'hri_okta_id1', 'hri_workday_hr1'],
            $matches->pluck('dataset')->all()
        );

        // DataCoverageService reports 100% clean quality and all 3 configured sources
        $coverage = app(DataCoverageService::class)->forTenant(self::TENANT_A, true);
        $this->assertSame(3, $coverage['sourceDiscovery']['activeSourceCount']);
        $this->assertSame(100.0, $coverage['dataQuality']['cleanRatePct']);
    }

    public function test_scenario_3_and_4_business_intelligence_and_full_evidence_traceability(): void
    {
        // Business Intelligence: Salesforce CRM + Jira Projects + S3 Enterprise Documents
        $crmJobId = $this->ingestConnectorBatch(
            self::TENANT_A,
            'salesforce',
            'salesforce:sf1',
            'crm_salesforce_sf1',
            'Salesforce Enterprise CRM',
            ['external_ref' => '_src_key', 'subject_ref' => 'name_or_title', 'category' => 'object_type', 'owner' => 'owner', 'state' => 'stage_or_status', 'evidence_timestamp' => 'occurred_at'],
            [
                ['_src_key' => 'salesforce:Opportunity:006A1', '_src_connection' => 'sf1', 'name_or_title' => 'Enterprise Renewal Q4', 'object_type' => 'Opportunity', 'owner' => 'Alice Rep', 'stage_or_status' => 'Negotiation', 'occurred_at' => '2026-10-05T09:00:00Z'],
                ['_src_key' => 'salesforce:Opportunity:006A2', '_src_connection' => 'sf1', 'name_or_title' => 'District Analytics Expansion', 'object_type' => 'Opportunity', 'owner' => 'Alice Rep', 'stage_or_status' => 'Closed Won', 'occurred_at' => '2026-11-10T09:00:00Z'],
                ['_src_key' => 'salesforce:Opportunity:006A3', '_src_connection' => 'sf1', 'name_or_title' => 'Multi-Campus License', 'object_type' => 'Opportunity', 'owner' => 'Alice Rep', 'stage_or_status' => 'Proposal', 'occurred_at' => '2026-12-01T09:00:00Z'],
            ]
        );

        $jiraJobId = $this->ingestConnectorBatch(
            self::TENANT_A,
            'jira',
            'jira:j1',
            'atlassian_jira_j1',
            'Jira Delivery Board',
            ['external_ref' => '_src_key', 'subject_ref' => 'summary', 'category' => 'issue_type', 'owner' => 'assignee', 'state' => 'status', 'evidence_timestamp' => 'updated_at'],
            [
                ['_src_key' => 'jira:DEV-101', '_src_connection' => 'j1', 'summary' => 'SSO Onboarding for Enterprise Renewal Q4', 'issue_type' => 'Deliverable', 'assignee' => 'Bob Eng', 'status' => 'In Progress', 'updated_at' => '2026-11-14T16:00:00Z'],
            ]
        );

        $s3JobId = $this->ingestConnectorBatch(
            self::TENANT_A,
            's3',
            's3:s1',
            'storage_s3_s1',
            'Amazon S3 Executive Contracts',
            ['external_ref' => '_src_key', 'subject_ref' => 'name', 'category' => 'extension', 'evidence_timestamp' => 'last_modified'],
            [
                ['_src_key' => 's3:contracts/enterprise-renewal-q4.pdf', '_src_connection' => 's1', 'name' => 'enterprise-renewal-q4.pdf', 'extension' => 'pdf', 'last_modified' => '2026-11-15T12:00:00Z'],
            ]
        );

        $intel = app(IntelligenceEngine::class)->forOrganization(self::TENANT_A, true);
        $this->assertGreaterThanOrEqual(3, count($intel['knowledge']['domains']));

        // Evidence traceability: every operational record links deterministically to ImportJob, source_ref, payload, and row_hash
        $crmRow = DB::table('hpbrain_operational_records')
            ->where('tenant_id', self::TENANT_A)
            ->where('dataset', 'crm_salesforce_sf1')
            ->where('natural_key', 'salesforce:Opportunity:006A1')
            ->first();

        $this->assertNotNull($crmRow);
        $this->assertSame($crmJobId, $crmRow->import_job_id);
        $this->assertSame(64, strlen((string) $crmRow->row_hash));
        $payload = json_decode((string) $crmRow->payload, true);
        $this->assertSame('sf1', $payload['_src_connection']);
        $this->assertSame('salesforce:Opportunity:006A1', $payload['_src_key']);

        $job = DB::table('hpbrain_import_jobs')->where('tenant_id', self::TENANT_A)->where('id', $crmJobId)->first();
        $this->assertNotNull($job);
        $this->assertSame('salesforce', $job->import_type);
        $this->assertSame('salesforce:sf1', $job->source_id);
        $this->assertSame('completed', $job->status);

        // GraphOutbox links Dataset -> ImportJob for all 3 business sources cleanly
        foreach ([['crm_salesforce_sf1', $crmJobId], ['atlassian_jira_j1', $jiraJobId], ['storage_s3_s1', $s3JobId]] as [$ds, $jid]) {
            $rel = DB::table('hpbrain_kg_graph_outbox')
                ->where('tenant_id', self::TENANT_A)
                ->where('kind', 'relationship')
                ->where('rel_type', 'ran_job')
                ->where('from_id', $ds)
                ->where('to_id', $jid)
                ->first();
            $this->assertNotNull($rel, "Missing ran_job GraphOutbox edge for {$ds}");
        }
    }
}
