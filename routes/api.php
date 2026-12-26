<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AiController;
use App\Http\Controllers\Api\AiIntelligence\AiIntelligenceAskController;
use App\Http\Controllers\Api\AiIntelligence\AiIntelligenceCapabilityController;
use App\Http\Controllers\Api\AiIntelligence\AiIntelligenceConfigurationController;
use App\Http\Controllers\Api\AiIntelligence\AiIntelligenceEvaluationController;
use App\Http\Controllers\Api\AiIntelligence\AiIntelligencePolicyController;
use App\Http\Controllers\Api\AiIntelligence\AiIntelligenceRecommendationController;
use App\Http\Controllers\Api\AiIntelligence\AiIntelligenceTemplateController;
use App\Http\Controllers\Api\AiIntelligence\AiIntelligenceUsageController;
use App\Http\Controllers\Api\AiIntelligence\AiStackModelController;
use App\Http\Controllers\Api\AiIntelligence\AiStackModuleController;
use App\Http\Controllers\Api\AiIntelligence\AiStackReportController;
use App\Http\Controllers\Api\AiIntelligence\AiStackToolAgentController;
use App\Http\Controllers\Api\AiEvaluationController;
use App\Http\Controllers\Api\AiFeedbackController;
use App\Http\Controllers\Api\AiPromptTemplateController;
use App\Http\Controllers\Api\AiProviderController;
use App\Http\Controllers\Api\AiQuotaController;
use App\Http\Controllers\Api\AiWorkspaceController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BrandingController;
use App\Http\Controllers\Api\CapabilityController;
use App\Http\Controllers\Api\CaseController;
use App\Http\Controllers\Api\CaseSignalEvidenceController;
use App\Http\Controllers\Api\CompetencyController;
use App\Http\Controllers\Api\ConfigVersionController;
use App\Http\Controllers\Api\ContextController;
use App\Http\Controllers\Api\SharedContextController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DashboardWidgetController;
use App\Http\Controllers\Api\DataCoverageController;
use App\Http\Controllers\Api\DecisionController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\EntityIntelligenceController;
use App\Http\Controllers\Api\EntityMappingController;
use App\Http\Controllers\Api\EsoExecutionController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\EvidenceController;
use App\Http\Controllers\Api\ExecutorController;
use App\Http\Controllers\Api\FeatureFlagController;
use App\Http\Controllers\Api\FormController;
use App\Http\Controllers\Api\GraphAnalyticsController;
use App\Http\Controllers\Api\GraphHealthController;
use App\Http\Controllers\Api\GraphController;
use App\Http\Controllers\Api\GraphIngestController;
use App\Http\Controllers\Api\RelationshipRecommendationController;
use App\Http\Controllers\Api\GraphIntelligenceController;
use App\Http\Controllers\Api\GraphQuarantineController;
use App\Http\Controllers\Api\HypothesisController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\IndustryController;
use App\Http\Controllers\Api\IndustryTemplateController;
use App\Http\Controllers\Api\AnalyticsConnectorController;
use App\Http\Controllers\Api\AtlassianController;
use App\Http\Controllers\Api\CatalogLineageGithubController;
use App\Http\Controllers\Api\CrmController;
use App\Http\Controllers\Api\DatabaseConnectorController;
use App\Http\Controllers\Api\EnterpriseSystemController;
use App\Http\Controllers\Api\ExternalIntelligenceController;
use App\Http\Controllers\Api\GoogleDriveController;
use App\Http\Controllers\Api\GoogleWorkspaceController;
use App\Http\Controllers\Api\HrIdentityController;
use App\Http\Controllers\Api\MicrosoftController;
use App\Http\Controllers\Api\NotionController;
use App\Http\Controllers\Api\SlackController;
use App\Http\Controllers\Api\StorageConnectorController;
use App\Http\Controllers\Api\IngestionController;
use App\Http\Controllers\Api\IntelligenceOverviewController;
use App\Http\Controllers\Api\KasbaController;
use App\Http\Controllers\Api\KnowledgeLibraryController;
use App\Http\Controllers\Api\LearningController;
use App\Http\Controllers\Api\LocationController;
use App\Http\Controllers\Api\LocationTypeController;
use App\Http\Controllers\Api\MeasurementPlanController;
use App\Http\Controllers\Api\MentalModelController;
use App\Http\Controllers\Api\ModuleController;
use App\Http\Controllers\Api\NavigationController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ObservabilityController;
use App\Http\Controllers\Api\OnboardingController;
use App\Http\Controllers\Api\OperationalIntelligenceController;
use App\Http\Controllers\Api\OrganizationalMemoryController;
use App\Http\Controllers\Api\OrganizationConfigController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\OrganizationDeletionController;
use App\Http\Controllers\Api\OrganizationIntelligenceController;
use App\Http\Controllers\Api\OrganizationModuleController;
use App\Http\Controllers\Api\OrganizationTypeController;
use App\Http\Controllers\Api\OrganizationUnitController;
use App\Http\Controllers\Api\OutcomeController;
use App\Http\Controllers\Api\PersonCompetencyController;
use App\Http\Controllers\Api\PersonController;
use App\Http\Controllers\Api\PersonRoleController;
use App\Http\Controllers\Api\PersonSkillController;
use App\Http\Controllers\Api\PolicyController;
use App\Http\Controllers\Api\PositionController;
use App\Http\Controllers\Api\ReadinessCheckController;
use App\Http\Controllers\Api\RestConnectorController;
use App\Http\Controllers\Api\ReasoningController;
use App\Http\Controllers\Api\ReasoningEngineController;
use App\Http\Controllers\Api\RecommendationCaseContextController;
use App\Http\Controllers\Api\RecommendationController;
use App\Http\Controllers\Api\ReportingStructureController;
use App\Http\Controllers\Api\RiskController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\SignalController;
use App\Http\Controllers\Api\SkillController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TemplateOverrideController;
use App\Http\Controllers\Api\TerminologyController;
use App\Http\Controllers\Api\ThemeController;
use App\Http\Controllers\Api\WorkspaceController;
use Illuminate\Support\Facades\Route;

/**
 * REST contract. These paths and shapes are load-bearing: web/src/api/*.ts
 * calls them literally, so a rename here breaks the SPA. They reproduce the
 * Express router mounts from api/src/app.ts exactly (ADR-007).
 *
 * Convention inherited from the Node build: collection reads are
 * /{resource}/{tenantId}, item reads are /{resource}/{tenantId}/{id}.
 * Express route-ordering bugs (a literal segment registered after a wildcard
 * being swallowed) do not apply to Laravel's router, but the literal-before-
 * wildcard ordering is kept anyway so the two files stay diffable.
 *
 * AUTHORIZATION CONVENTION — read this before adding a route.
 *
 * The enclosing group requires `permission:read`, which every role including
 * Viewer holds. `permission:read` is therefore an authentication floor, NOT an
 * authorization decision: a route that only carries the group default is
 * readable AND writable by a Viewer. Every mutating route must state its own
 * verb explicitly:
 *
 *   POST that creates a resource      -> permission:create
 *   PATCH/PUT that modifies one       -> permission:update
 *   DELETE                            -> permission:delete
 *   governance acts                   -> decision.approve / eso.execute /
 *                                        settings.manage / events.manage /
 *                                        tenant.manage
 *
 * Middleware composes additively, so a route carrying `permission:create` is
 * checked for read AND create. Per Role.php, Viewer holds only `read`, which
 * is what makes the explicit verb the thing that actually excludes Viewer.
 *
 * Two deliberate exceptions, both POSTs that write nothing (see notes at the
 * routes themselves): policy evaluation and evidence summarisation. They are
 * POST only because they take a request body.
 */
Route::prefix('v1')->group(function () {

    // ---- Public -----------------------------------------------------------
    // Throttled: credential stuffing against an unlimited login endpoint is
    // the cheapest attack available against a token-based API.
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('auth/login', [AuthController::class, 'login']);
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::post('auth/refresh', [AuthController::class, 'refresh'])->middleware('throttle:20,1');
    });

    // Google Drive OAuth callback: reached by Google's browser redirect, so it
    // carries no Authorization header. It trusts only the signed, expiring state.
    Route::get('google-drive/callback', [GoogleDriveController::class, 'callback'])->middleware('throttle:30,1');

    // Microsoft 365 OAuth callback: same reasoning — only the encrypted, expiring state is trusted.
    Route::get('microsoft/callback', [MicrosoftController::class, 'callback'])->middleware('throttle:30,1');

    // REST connector inbound webhook (no token): authenticated ONLY by the HMAC signature in X-EB-Signature
    // (see WebhookReceiver). Unknown / disabled / badly signed deliveries all get the same 401.
    Route::post('webhooks/rest/{connectionId}', [RestConnectorController::class, 'webhook'])->middleware('throttle:120,1');

    // Slack OAuth callback: only the encrypted, expiring state is trusted.
    Route::get('slack/callback', [SlackController::class, 'callback'])->middleware('throttle:30,1');

    // Gmail / Google Calendar OAuth callback: only the encrypted, expiring state is trusted.
    Route::get('google-workspace/callback', [GoogleWorkspaceController::class, 'callback'])->middleware('throttle:30,1');

    // Atlassian Cloud (Confluence & Jira) OAuth callback: encrypted expiring state only.
    Route::get('atlassian/callback', [AtlassianController::class, 'callback'])->middleware('throttle:30,1');

    // CRM (Salesforce, HubSpot, Zoho CRM) OAuth callback: encrypted expiring state only.
    Route::get('crm/callback', [CrmController::class, 'callback'])->middleware('throttle:30,1');

    // Microsoft Entra ID (HR & Identity) OAuth callback: encrypted expiring state only.
    Route::get('hr-identity/entra/callback', [HrIdentityController::class, 'entraCallback'])->middleware('throttle:30,1');

    // Power BI (Analytics) OAuth callback: encrypted expiring state only.
    Route::get('analytics-connectors/powerbi/callback', [AnalyticsConnectorController::class, 'powerbiCallback'])->middleware('throttle:30,1');

    // OpenLineage inbound webhook (no token): authenticated ONLY by HMAC signature in X-EB-Signature.
    Route::post('webhooks/openlineage/{connectionId}', [CatalogLineageGithubController::class, 'webhook'])->middleware('throttle:120,1');

    // Self-service organization signup. Creates a TENANT, so it is throttled
    // harder than login: a login attempt costs one row read, while this one
    // writes across six ERP tables plus 39 mapping rows and mints an identity.
    // Five per ten minutes is generous for a human filling in a form once and
    // hostile to anything creating tenants in bulk.
    //
    // REGISTERED OUTSIDE THE GROUP ABOVE, NOT INSIDE IT WITH ITS OWN LIMIT.
    // Two unnamed `throttle:` middlewares on one route resolve to the SAME
    // signature key — route URI plus IP — so both increment the same counter and
    // every request is charged twice. Nested inside `throttle:10,1` this limit
    // fired on the third signup rather than the sixth, which is how it was
    // found. One throttle per route, and the number means what it says.
    Route::post('auth/signup', [AuthController::class, 'signup'])->middleware('throttle:5,10');

    // ---- Authenticated ----------------------------------------------------
    Route::middleware(['jwt', 'tenant', 'permission:read'])->group(function () {

        // Self-service: changes the caller's OWN credential, identified from
        // the token rather than the body. Gating this on `create`/`update`
        // would stop a Viewer from rotating their own password, which is a
        // security regression, not a control.
        Route::post('auth/change-password', [AuthController::class, 'changePassword']);

        // Foundation — Organization/Department/Person are read from the
        // institute ERP, not owned by the Brain (see ADR-006 / README).
        Route::get('organizations/{tenantId}', [OrganizationController::class, 'index']);
        Route::post('organizations', [OrganizationController::class, 'store'])->middleware('permission:tenant.manage');
        Route::get('organizations/{tenantId}/{id}', [OrganizationController::class, 'show']);

        Route::get('departments/{tenantId}', [DepartmentController::class, 'index']);
        Route::post('departments', [DepartmentController::class, 'store'])->middleware('permission:create');
        // Literal segment BEFORE /{id} — Laravel matches in registration order,
        // and `departments/{tenantId}/{id}` would otherwise swallow "summary"
        // and look for a department whose id is the word.
        Route::get('departments/{tenantId}/summary', [DepartmentController::class, 'summary']);
        Route::get('departments/{tenantId}/sections', [DepartmentController::class, 'sections']);
        // Same reason as `summary` above: a literal segment must be registered
        // before `{id}` or the router hands "intelligence" to show() as an id.
        Route::get('departments/{tenantId}/intelligence', [DepartmentController::class, 'intelligence']);
        Route::get('departments/{tenantId}/{id}', [DepartmentController::class, 'show']);

        Route::get('people/{tenantId}/search', [PersonController::class, 'search']);
        Route::get('people/{tenantId}/options', [PersonController::class, 'options']);
        Route::get('people/{tenantId}', [PersonController::class, 'index']);
        Route::post('people', [PersonController::class, 'store'])->middleware('permission:create');
        Route::get('people/{tenantId}/{id}', [PersonController::class, 'show']);
        Route::get('people/{tenantId}/{id}/intelligence', [PersonController::class, 'intelligence']);

        // One entry point for "open this entity's intelligence" regardless of
        // type — dispatches to DepartmentVerdict/PersonIntelligenceService
        // where one exists, and to ContextEngine's facts-and-signals read
        // where it does not. See EntityIntelligenceController.
        Route::get('entity-intelligence/{tenantId}/{entityType}/{entityId}', [EntityIntelligenceController::class, 'show']);

        // Phase 5 GraphRAG: entity intelligence narrated from the GRAPH's own
        // vocabulary (GraphVocabulary::LABEL_FAMILY, 14 labels) — a
        // deliberately separate {label} namespace from {entityType} above,
        // which is EntityResolver::ENTITIES. Calls AiGateway and is billed,
        // so `create`, same rule graph/explain and knowledge/ask below state
        // for the same reason. See EntityIntelligenceController::graphNarrative().
        Route::get('entity-intelligence/{tenantId}/{label}/{id}/narrative', [EntityIntelligenceController::class, 'graphNarrative'])
            ->middleware('permission:create');

        /*
          EVERY LITERAL SEGMENT BEFORE /{id}. Laravel matches in registration
          order, so with `students/{tenantId}/{id}` registered first the literal
          /search, /summary, /structure and /intelligence were all swallowed by
          it — each one arrived at show() as an id, found no student, and
          answered 404. This is the same ordering rule the capabilities block
          below documents, and it was broken here in exactly the way that comment
          warns about.
        */
        Route::get('students/{tenantId}', [StudentController::class, 'index']);
        Route::get('students/{tenantId}/summary', [StudentController::class, 'summary']);
        Route::get('students/{tenantId}/search', [StudentController::class, 'search']);
        Route::get('students/{tenantId}/structure', [StudentController::class, 'structure']);
        Route::get('students/{tenantId}/intelligence', [StudentController::class, 'intelligence']);
        Route::get('students/{tenantId}/by-ref/{studentRef}', [StudentController::class, 'byRef']);
        Route::get('students/{tenantId}/{id}', [StudentController::class, 'show']);
        Route::get('students/{tenantId}/{id}/academic-records', [StudentController::class, 'academicRecords']);
        Route::get('students/{tenantId}/{id}/fee-records', [StudentController::class, 'feeRecords']);

        // NOTE ON ORDERING: `capabilities/{tenantId}/search` MUST stay above
        // `capabilities/{tenantId}/{id}`. Laravel matches in registration
        // order, so with /{id} first the literal /search was swallowed by
        // show() with id='search' and the search endpoint answered
        // 404 capability_not_found on every call. The file header claims this
        // Express hazard does not apply to Laravel — it does, and this was it.
        Route::get('capabilities/{tenantId}', [CapabilityController::class, 'index']);
        Route::get('capabilities/{tenantId}/search', [CapabilityController::class, 'search']);
        Route::post('capabilities', [CapabilityController::class, 'store'])->middleware('permission:create');
        Route::get('capabilities/{tenantId}/{id}', [CapabilityController::class, 'show']);

        // Phase 5 GraphRAG: "what capabilities does this org/person have,
        // and how are they distributed" — same shared-trait pattern as
        // entity-intelligence/.../narrative above, scoped to the two
        // subjects the question is about. {label} is Organization or
        // Person, never a capability id, so this does not collide with
        // capabilities/{tenantId}/{id} above (five segments, not three).
        // See CapabilityController::graphNarrative(). Calls AiGateway and
        // is billed, so `create`, same rule every other graph narrative
        // route in this file states.
        Route::get('capabilities/{tenantId}/graph-narrative/{label}/{id}', [CapabilityController::class, 'graphNarrative'])
            ->middleware('permission:create');

        /*
          CURRENT CONTEXT — what the caller is looking at, right now.

          One route, GET only, no {id}: the resolved context IS the resource,
          and `screen` plus `objectId` narrow it. It sits under the group's
          plain `permission:read` floor because it reads nothing a Viewer could
          not already open on the screen the request names — the object's
          identity columns, the caller's own identity, the organization's name,
          and the signals already served by GET signals/{tenantId}.

          NOT A SCREEN OF ITS OWN. Nothing in the SPA navigates here; the AI
          Assistant calls it when it opens over an object.
        */
        Route::get('context/{tenantId}', [ContextController::class, 'show']);

        /*
          SHARED CONTEXT GRAPH — the versioned Context Object (identity,
          role/permissions, selected entity's knowledge refs, decision
          context), per `app/Domain/SharedContext`. A separate endpoint from
          `context/{tenantId}` above rather than an extension of it: that one
          is a stable, already-tested five-layer screen-facts shape, and
          changing its response shape to carry this too would risk every
          existing consumer. Same `permission:read` floor, same reasoning —
          nothing here a Viewer could not already read elsewhere.
        */
        Route::get('shared-context/{tenantId}', [SharedContextController::class, 'show']);

        // The Organizational Intelligence Loop, in stage order.
        Route::get('signals/{tenantId}', [SignalController::class, 'index']);
        Route::post('signals', [SignalController::class, 'store'])->middleware('permission:create');

        Route::get('evidence/{tenantId}', [EvidenceController::class, 'index']);
        Route::post('evidence', [EvidenceController::class, 'store'])->middleware('permission:create');

        Route::get('cases/{tenantId}', [CaseController::class, 'index']);
        Route::post('cases', [CaseController::class, 'store'])->middleware('permission:create');
        Route::patch('cases/{tenantId}/{id}/transition', [CaseController::class, 'transition'])->middleware('permission:update');
        Route::post('cases/{tenantId}/{id}/evidence', [CaseController::class, 'attachEvidence'])->middleware('permission:update');

        Route::get('hypotheses/{tenantId}/case/{caseId}', [HypothesisController::class, 'forCase']);
        Route::post('hypotheses', [HypothesisController::class, 'store'])->middleware('permission:create');
        Route::post('hypotheses/{tenantId}/{id}/status', [HypothesisController::class, 'setStatus'])->middleware('permission:update');
        Route::get('reasoning/{tenantId}/signal/{signalId}', [ReasoningController::class, 'forSignal']);
        Route::post('reasoning', [ReasoningController::class, 'store'])->middleware('permission:create');

        Route::get('recommendations/{tenantId}', [RecommendationController::class, 'index']);
        Route::post('recommendations', [RecommendationController::class, 'store'])->middleware('permission:create');

        Route::get('decisions/{tenantId}', [DecisionController::class, 'index']);
        Route::post('decisions', [DecisionController::class, 'store'])->middleware('permission:create');
        Route::post('decisions/{tenantId}/{id}/approve', [DecisionController::class, 'approve'])->middleware('permission:decision.approve');
        Route::post('decisions/{tenantId}/{id}/reject', [DecisionController::class, 'reject'])->middleware('permission:decision.approve');

        // The catalogue behind the ESO Library screen. Must precede
        // `eso-executions/{tenantId}` only in spirit — it is a distinct path — but is
        // registered first so the two stay adjacent and legible.
        Route::get('eso-definitions/{tenantId}', [EsoExecutionController::class, 'definitions']);
        // BEFORE `{id}`, or Laravel resolves an ESO whose id is the literal
        // string "runnable-decisions".
        Route::get('eso-definitions/{tenantId}/runnable-decisions', [EsoExecutionController::class, 'runnableDecisions']);
        Route::get('eso-definitions/{tenantId}/{id}', [EsoExecutionController::class, 'definition']);

        Route::get('eso-executions/{tenantId}', [EsoExecutionController::class, 'index']);
        Route::post('eso-executions', [EsoExecutionController::class, 'store'])->middleware('permission:eso.execute');
        Route::patch('eso-executions/{tenantId}/{id}/transition', [EsoExecutionController::class, 'complete'])->middleware('permission:eso.execute');
        Route::post('eso-executions/{tenantId}/{id}/rollback', [EsoExecutionController::class, 'rollback'])->middleware('permission:eso.execute');
        Route::get('eso-executions/{tenantId}/eso/{esoId}', [EsoExecutionController::class, 'history']);

        Route::post('measurement-plans', [MeasurementPlanController::class, 'store'])->middleware('permission:create');

        Route::get('outcomes/{tenantId}', [OutcomeController::class, 'index']);
        Route::post('outcomes', [OutcomeController::class, 'store'])->middleware('permission:create');

        Route::get('learnings/{tenantId}/reusable', [LearningController::class, 'reusable']);
        // GraphRAG (Phase 6.5): "what have we learned about X" — see
        // LearningController::ask(). POST, matching knowledge/{tenantId}/ask's
        // own convention for a query-bearing ask endpoint. Billed, so
        // `create`, same rule every other completeWithRag() endpoint in this
        // file states.
        Route::post('learnings/{tenantId}/ask', [LearningController::class, 'ask'])->middleware('permission:create');
        Route::get('learnings/{tenantId}', [LearningController::class, 'index']);
        Route::post('learnings', [LearningController::class, 'store'])->middleware('permission:create');

        // Supporting surfaces
        Route::get('kasba/assessment/{tenantId}/assignment/{assignmentId}/{capabilityId}', [KasbaController::class, 'assessment']);
        Route::post('kasba/proficiency', [KasbaController::class, 'recordProficiency'])->middleware('permission:create');

        Route::get('executors/{tenantId}', [ExecutorController::class, 'index']);
        Route::post('executors', [ExecutorController::class, 'store'])->middleware('permission:create');

        Route::get('policies/{tenantId}', [PolicyController::class, 'index']);
        // NOTE: `POST policies` was registered twice — here and again in the
        // policies block below. Laravel keeps the LAST registration for an
        // identical method+URI, so the earlier one was dead and a permission
        // added to it would have been silently discarded. Deduplicated: the
        // single surviving definition lives in the policies block.

        // ---- Observability, audit, analytics --------------------------------
        Route::get('audit', [AuditController::class, 'index']);
        Route::get('audit/activity', [AuditController::class, 'activity']);
        Route::get('audit/stats', [AuditController::class, 'stats']);

        Route::get('observability/health', [ObservabilityController::class, 'health']);
        Route::get('observability/health/database', [ObservabilityController::class, 'database']);
        Route::get('observability/health/neo4j', [ObservabilityController::class, 'neo4j']);
        Route::get('observability/health/events', [ObservabilityController::class, 'events']);
        Route::get('observability/health/system', [ObservabilityController::class, 'system']);
        Route::get('observability/metrics/system', [ObservabilityController::class, 'systemMetrics']);
        Route::get('observability/metrics/{tenantId}', [ObservabilityController::class, 'metrics']);

        Route::get('analytics/{tenantId}', [AnalyticsController::class, 'index']);
        Route::get('analytics/{tenantId}/signals', [AnalyticsController::class, 'signals']);
        Route::get('analytics/{tenantId}/executive-summary', [AnalyticsController::class, 'executiveSummary']);
        Route::get('analytics/{tenantId}/executive-summary/narrative', [AnalyticsController::class, 'executiveNarrative'])->middleware('permission:create');
        // Phase 5 GraphRAG: a second executive narrative grounded on
        // GraphQueryPort::summary()/overview() rather than statistics() —
        // see AnalyticsController::executiveGraphBriefing(). Billed, so
        // `create`, same rule the line above already states.
        Route::get('analytics/{tenantId}/executive-summary/graph-briefing', [AnalyticsController::class, 'executiveGraphBriefing'])->middleware('permission:create');
        Route::get('analytics/{tenantId}/decision-intelligence', [AnalyticsController::class, 'decisionIntelligence']);
        Route::get('analytics/{tenantId}/trend', [AnalyticsController::class, 'trend']);
        // The Export CSV button on the Decision Intelligence screen has always
        // pointed here; the route did not exist, so it downloaded a 404.
        Route::get('analytics/{tenantId}/decisions/export.csv', [AnalyticsController::class, 'decisionsCsv']);
        Route::get('analytics/{tenantId}/reports/organization', [AnalyticsController::class, 'organizationReport']);
        Route::get('analytics/{tenantId}/reports/people', [AnalyticsController::class, 'peopleReport']);
        Route::get('analytics/{tenantId}/reports/intelligence', [AnalyticsController::class, 'intelligenceReport']);
        Route::get('analytics/{tenantId}/deliberation-overview', [IntelligenceOverviewController::class, 'deliberationOverview']);
        Route::get('analytics/{tenantId}/enterprise-overview', [IntelligenceOverviewController::class, 'enterpriseOverview']);
        Route::get('analytics/{tenantId}/execution-overview', [IntelligenceOverviewController::class, 'executionOverview']);

        // ---- Notifications and settings -------------------------------------
        // read-all / read are self-service: they flip read_date on the caller's
        // OWN notifications and create no domain state, so `read` is the right
        // floor and a Viewer must keep the ability to clear their own bell.
        // The self-scoping that makes this true is enforced in the controller
        // (WHERE user_id = caller); without it these would be tenant-wide
        // writes over other people's rows and `read` would be far too weak.
        Route::get('notifications/{tenantId}', [NotificationController::class, 'index']);
        Route::get('notifications/{tenantId}/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('notifications/{tenantId}/read-all', [NotificationController::class, 'markAllRead']);
        Route::patch('notifications/{tenantId}/{id}/read', [NotificationController::class, 'markRead']);

        Route::get('settings/{tenantId}', [SettingsController::class, 'index']);
        Route::put('settings/{tenantId}', [SettingsController::class, 'set'])->middleware('permission:settings.manage');

        // ---- Event backbone (ADR-002) ---------------------------------------
        // The collection read the Event Store screen calls. It was never
        // registered, so that screen could only ever 404. Must stay above
        // `events/{id}` for the same registration-order reason as capabilities.
        Route::get('events', [EventController::class, 'index']);
        Route::get('events/stats/summary', [EventController::class, 'stats']);
        Route::get('events/dlq', [EventController::class, 'dlq']);
        Route::get('events/consumers', [EventController::class, 'consumers']);
        Route::post('events/retry/failed', [EventController::class, 'retryFailed'])->middleware('permission:events.manage');
        Route::post('events/dlq/{id}/retry', [EventController::class, 'retryDlq'])->middleware('permission:events.manage');
        Route::delete('events/dlq/{id}', [EventController::class, 'deleteDlq'])->middleware('permission:events.manage');
        Route::post('events/{id}/replay', [EventController::class, 'replay'])->middleware('permission:events.manage');
        Route::get('events/{id}', [EventController::class, 'show']);

        // ---- Risks, mental models, knowledge library -------------------------
        Route::get('risks/{tenantId}', [RiskController::class, 'index']);
        Route::post('risks', [RiskController::class, 'assess'])->middleware('permission:create');
        Route::post('risks/{tenantId}/{id}/mitigate', [RiskController::class, 'mitigate'])->middleware('permission:update');
        // Phase 5 GraphRAG: "risk factors traversed from the org graph" —
        // see RiskController::graphNarrative(). Retrieval walks
        // GraphQueryPort::reasoningTrail() from the risk's linked
        // Decision/Recommendation (Risk itself is not a graph label);
        // generation calls AiGateway and is billed, so `create`, same rule
        // signals/.../reasoning and recommendations/.../reasoning-trail
        // state for the same reason.
        Route::get('risks/{tenantId}/{id}/graph-narrative', [RiskController::class, 'graphNarrative'])->middleware('permission:create');

        Route::get('mental-models/{tenantId}', [MentalModelController::class, 'index']);
        // Before `/domain/{domain}` only in the sense that both are named
        // sub-routes of mental-models/{tenantId}; order between the two does
        // not matter since neither pattern can capture the other's literal.
        // GraphRAG (Phase 6.5): "ask about our mental models and ESO
        // library" — see MentalModelController::ask(). POST, matching
        // knowledge/{tenantId}/ask's own convention for a query-bearing ask
        // endpoint below. Billed, so `create`, same rule knowledge/ask and
        // every other completeWithRag() endpoint in this file states.
        Route::post('mental-models/{tenantId}/ask', [MentalModelController::class, 'ask'])->middleware('permission:create');
        Route::get('mental-models/{tenantId}/domain/{domain}', [MentalModelController::class, 'byDomain']);

        // ---- Organization intelligence ---------------------------------------
        // Derived on read from the organization's own rows. Registered under the
        // plain `read` floor of this group: every one of these is a computed
        // aggregate and none of them writes.
        //
        // ORDER MATTERS. The named sub-routes must precede
        // `organization-intelligence/{tenantId}`, or that pattern captures
        // 'state', 'knowledge' and the rest as tenant ids — and because
        // EnsureTenantScope compares a route tenant against the token's, the
        // failure would surface as a 403 tenant_mismatch on a valid request
        // rather than as a routing mistake.
        Route::get('organization-intelligence/{tenantId}/state', [OrganizationIntelligenceController::class, 'state']);
        Route::get('organization-intelligence/{tenantId}/knowledge', [OrganizationIntelligenceController::class, 'knowledge']);
        Route::get('organization-intelligence/{tenantId}/decisions', [OrganizationIntelligenceController::class, 'decisions']);
        Route::get('organization-intelligence/{tenantId}/risks', [OrganizationIntelligenceController::class, 'risks']);
        Route::get('organization-intelligence/{tenantId}/capability', [OrganizationIntelligenceController::class, 'capability']);
        Route::get('organization-intelligence/{tenantId}/gaps', [OrganizationIntelligenceController::class, 'gaps']);
        Route::get('organization-intelligence/{tenantId}/recommendations', [OrganizationIntelligenceController::class, 'recommendations']);
        Route::get('organization-intelligence/{tenantId}/stories', [OrganizationIntelligenceController::class, 'stories']);
        Route::get('organization-intelligence/{tenantId}/library/{screen}', [OrganizationIntelligenceController::class, 'library']);
        Route::get('organization-intelligence/{tenantId}/profile', [OrganizationIntelligenceController::class, 'profile']);
        // The ONLY route that can spend a model call on the interpretation. Reads above are
        // cache-only; generating needs `create`, so a Viewer cannot cause provider spend.
        Route::post('organization-intelligence/{tenantId}/interpretation', [OrganizationIntelligenceController::class, 'interpret'])->middleware('permission:create');
        // Phase 5 GraphRAG: "org health from graph traversal" — see
        // OrganizationIntelligenceController::graphBriefing(). Billed, so
        // `create`, same rule analytics/.../graph-briefing above states.
        // BEFORE the bare `{tenantId}` route below, for the same ordering
        // reason every named sub-route in this block already precedes it.
        Route::get('organization-intelligence/{tenantId}/graph-briefing', [OrganizationIntelligenceController::class, 'graphBriefing'])->middleware('permission:create');
        Route::get('organization-intelligence/{tenantId}', [OrganizationIntelligenceController::class, 'index']);

        // ---- Derived operational intelligence --------------------------------
        // Aggregates over hpbrain_operational_records — the largest and least-read
        // thing this product holds. Every endpoint is a computed aggregate and
        // none of them writes, so they sit under the group's plain `read` floor
        // alongside the block above.
        //
        // ORDER MATTERS, for the same reason it does above: a bare
        // `operations/{tenantId}` pattern registered first would capture
        // 'overview' and 'datasets' as tenant ids, and EnsureTenantScope would
        // reject the request as a tenant mismatch rather than as a routing
        // mistake. There is deliberately no bare pattern here at all.
        Route::get('operations/{tenantId}/overview', [OperationalIntelligenceController::class, 'overview']);
        Route::get('operations/{tenantId}/scorecard', [OperationalIntelligenceController::class, 'scorecard']);
        Route::get('operations/{tenantId}/datasets', [OperationalIntelligenceController::class, 'datasets']);
        Route::get('operations/{tenantId}/departments', [OperationalIntelligenceController::class, 'departments']);
        Route::get('operations/{tenantId}/trends', [OperationalIntelligenceController::class, 'trends']);
        Route::get('operations/{tenantId}/loop', [OperationalIntelligenceController::class, 'loop']);
        Route::get('operations/{tenantId}/coverage', [DataCoverageController::class, 'show']);
        // Phase 5 GraphRAG: "operational patterns from the org graph" — see
        // OperationalIntelligenceController::graphBriefing(). Billed, so
        // `create`, not this block's plain `read` — same rule
        // analytics/.../graph-briefing above states for the same reason.
        Route::get('operations/{tenantId}/graph-briefing', [OperationalIntelligenceController::class, 'graphBriefing'])->middleware('permission:create');

        /*
         * Knowledge Library — the RETRIEVE surface.
         *
         * ORDER MATTERS. `/summary` and `/search` are declared before the
         * `{id}` route, or Laravel matches them as an asset whose id is the
         * literal string "summary".
         */
        Route::get('knowledge-library/{tenantId}/search', [KnowledgeLibraryController::class, 'search']);
        Route::get('knowledge-library/{tenantId}/summary', [KnowledgeLibraryController::class, 'summary']);
        Route::get('knowledge-library/{tenantId}', [KnowledgeLibraryController::class, 'index']);
        Route::get('knowledge-library/{tenantId}/{id}', [KnowledgeLibraryController::class, 'show']);
        Route::post('knowledge-library', [KnowledgeLibraryController::class, 'store'])->middleware('permission:create');
        Route::post('knowledge-library/{tenantId}/{id}/reuse', [KnowledgeLibraryController::class, 'markReused'])->middleware('permission:update');

        // ---- Organizational Memory — the LEARN surface -----------------------
        Route::get('organizational-memory/{tenantId}/summary', [OrganizationalMemoryController::class, 'summary']);
        // BEFORE `/{id}` — 'decision' would otherwise resolve as a learning id,
        // the same ordering reason eso-definitions/runnable-decisions precedes
        // its own `{id}` above. GraphRAG: "Decisions→outcomes→learnings→mental
        // models" (ADR-005) — see OrganizationalMemoryController::decisionLineage().
        // Billed, so `create`, same rule every other completeWithRag() endpoint
        // in this file states.
        Route::get('organizational-memory/{tenantId}/decision/{decisionId}/lineage', [OrganizationalMemoryController::class, 'decisionLineage'])
            ->middleware('permission:create');
        Route::get('organizational-memory/{tenantId}', [OrganizationalMemoryController::class, 'index']);
        Route::get('organizational-memory/{tenantId}/{id}', [OrganizationalMemoryController::class, 'show']);

        // ---- Conversations ---------------------------------------------------
        Route::get('conversations/sessions/{tenantId}/search', [ConversationController::class, 'search']);
        Route::get('conversations/sessions/{tenantId}', [ConversationController::class, 'index']);
        Route::post('conversations/sessions', [ConversationController::class, 'store'])->middleware('permission:create');
        Route::get('conversations/sessions/{tenantId}/{id}/messages', [ConversationController::class, 'messages']);
        // sendMessage INSERTs a durable message row and bumps the session's
        // updated_date. It is content creation, not self-service: the session
        // is shared tenant state, and nothing ties it to the caller. Viewer
        // must not be able to write into a thread -> create.
        Route::post('conversations/sessions/{tenantId}/{id}/messages', [ConversationController::class, 'sendMessage'])->middleware('permission:create');
        Route::patch('conversations/sessions/{tenantId}/{id}/pin', [ConversationController::class, 'setPinned'])->middleware('permission:update');
        Route::patch('conversations/sessions/{tenantId}/{id}/rename', [ConversationController::class, 'rename'])->middleware('permission:update');
        Route::get('conversations/sessions/{tenantId}/{id}', [ConversationController::class, 'show']);
        Route::delete('conversations/sessions/{tenantId}/{id}', [ConversationController::class, 'destroy'])->middleware('permission:delete');
        Route::get('conversations/prompt-templates/{tenantId}', [ConversationController::class, 'promptTemplates']);
        Route::post('conversations/prompt-templates', [ConversationController::class, 'storePromptTemplate'])->middleware('permission:create');

        // ---- KASBA ----------------------------------------------------------
        Route::get('kasba/heatmap/{tenantId}', [KasbaController::class, 'heatmap']);
        Route::get('kasba/tasks/{tenantId}/capability/{capabilityId}', [KasbaController::class, 'tasksForCapability']);
        Route::post('kasba/tasks', [KasbaController::class, 'storeTask'])->middleware('permission:create');
        Route::get('kasba/proficiency/{tenantId}/assignment/{assignmentId}/history', [KasbaController::class, 'proficiencyHistory']);
        Route::get('kasba/proficiency/{tenantId}/assignment/{assignmentId}/trend', [KasbaController::class, 'proficiencyTrend']);

        // ---- Capabilities ----------------------------------------------------
        // `search` is registered in the Foundation block above, ahead of the
        // /{id} wildcard that was shadowing it.
        Route::patch('capabilities/{tenantId}/{id}', [CapabilityController::class, 'update'])->middleware('permission:update');
        Route::post('capabilities/{tenantId}/{id}/version', [CapabilityController::class, 'createVersion'])->middleware('permission:create');
        Route::get('capabilities/{tenantId}/{id}/versions', [CapabilityController::class, 'versions']);
        Route::post('capabilities/{tenantId}/{id}/archive', [CapabilityController::class, 'archive'])->middleware('permission:update');
        Route::post('capabilities/{tenantId}/{id}/assign', [CapabilityController::class, 'assign'])->middleware('permission:update');
        Route::get('capabilities/{tenantId}/{id}/assignments', [CapabilityController::class, 'assignments']);
        Route::get('capabilities/{tenantId}/{id}/audit', [CapabilityController::class, 'audit']);

        // ---- Search, chain, proactive reasoning, tasks ------------------------
        Route::get('search/{tenantId}', [SearchController::class, 'search']);
        Route::get('workspace/{tenantId}/signal/{signalId}/chain', [SearchController::class, 'signalChain']);

        Route::get('reasoning-engine/{tenantId}/missing-evidence', [ReasoningEngineController::class, 'missingEvidence']);
        Route::get('reasoning-engine/{tenantId}/duplicate-signals', [ReasoningEngineController::class, 'duplicateSignals']);
        Route::get('reasoning-engine/{tenantId}/early-warnings', [ReasoningEngineController::class, 'earlyWarnings']);

        // The verb pipeline (ADR-004). A THIRD deliberate exception to the
        // "POST that writes needs a write permission" rule, alongside policy
        // evaluation and evidence summarisation: these ask a question. They
        // write only LearningGrounded traceability events, never domain state,
        // and requiring `update` would forbid a Viewer from asking why — see
        // the note on ReasoningEngineController::explain(). The writes are
        // bounded by the event store's idempotency key.
        // COACH, SIMULATE, RECOMMEND and EVALUATE are not wired; EXECUTE ships
        // dark and VerbPipeline refuses it outright.
        Route::post('reasoning-engine/{tenantId}/explain', [ReasoningEngineController::class, 'explain']);
        Route::post('reasoning-engine/{tenantId}/assess', [ReasoningEngineController::class, 'assess']);
        Route::get('reasoning-engine/{tenantId}/memory-stats', [ReasoningEngineController::class, 'memoryStats']);
        // RECOMMEND and EVALUATE are NOT exceptions to the write rule: they
        // create rows (recommendations, reasoning steps) and they spend money
        // on a provider call, so they carry `create` explicitly. EXECUTE is
        // still absent and stays that way — no AI path may trigger an ESO run.
        Route::post('reasoning-engine/{tenantId}/recommend', [ReasoningEngineController::class, 'recommend'])->middleware('permission:create');
        Route::post('reasoning-engine/{tenantId}/evaluate', [ReasoningEngineController::class, 'evaluate'])->middleware('permission:create');

        Route::get('tasks/registry', [TaskController::class, 'registry']);
        // The cron schedule is read-only, but it describes the whole install
        // rather than one tenant, so it sits behind settings.manage.
        Route::get('tasks/schedule', [TaskController::class, 'schedule'])->middleware('permission:settings.manage');
        // tasks/run is NOT read-adjacent. `expire-stale-evidence` issues a bulk
        // UPDATE rewriting evidence status across the whole tenant, and the
        // registry marks two of three tasks `mutates: true`. It needs write
        // authority -> update. It stops short of a governance permission
        // because it neither approves a decision nor executes an ESO; if the
        // registry ever gains a task that does, gate that task specifically.
        Route::post('tasks/run', [TaskController::class, 'run'])->middleware('permission:update');

        // ---- Signals, cases, hypotheses, policies -----------------------------
        Route::get('signals/{tenantId}/{id}', [SignalController::class, 'show']);
        Route::patch('signals/{tenantId}/{id}/status', [SignalController::class, 'changeStatus'])->middleware('permission:update');
        // Phase 5 GraphRAG: "why was this signal raised?" (roadmap doc 5.4).
        // Retrieval is GraphQueryPort::reasoningTrail() (pure, no model
        // call); generation calls AiGateway::completeWithRag() and is
        // billed, so `create`, same rule graph/explain and knowledge/ask
        // below state for the same reason.
        Route::get('signals/{tenantId}/{id}/reasoning', [SignalController::class, 'explainReasoning'])->middleware('permission:create');

        Route::get('cases/{tenantId}/{id}', [CaseController::class, 'show']);
        Route::get('cases/{tenantId}/{id}/evidence', [CaseController::class, 'evidence']);
        // A DIFFERENT body of fact from the line above, which is why it is a
        // different path and a different controller: `/evidence` returns
        // hpbrain_case_evidence — what a person attached to the case — while
        // this returns the detector-produced evidence under every signal linked
        // to the case, primary and related. Read-only, and not consulted by
        // EXPLAIN or RECOMMEND.
        Route::get('cases/{tenantId}/{id}/signal-evidence', [CaseSignalEvidenceController::class, 'show']);
        // What a recommendation actually cited, kept separate from what its
        // case knows besides. Read-only, and consulted by no verb — see
        // RecommendationCaseContext for why the path to the case runs through
        // the cited evidence rather than through reasoning_step_id.
        Route::get('recommendations/{tenantId}/{id}/case-context', [RecommendationCaseContextController::class, 'show']);
        // Phase 5 GraphRAG: "show me the reasoning trail" (roadmap doc 5.5).
        // Same shape as signals/{tenantId}/{id}/reasoning above.
        Route::get('recommendations/{tenantId}/{id}/reasoning-trail', [RecommendationController::class, 'reasoningTrail'])->middleware('permission:create');

        Route::post('hypotheses/{tenantId}/case/{caseId}/{id}/reject', [HypothesisController::class, 'reject'])->middleware('permission:update');
        Route::post('hypotheses/{tenantId}/case/{caseId}/{id}/support', [HypothesisController::class, 'support'])->middleware('permission:update');
        Route::post('hypotheses/{tenantId}/case/{caseId}/{id}/confirm', [HypothesisController::class, 'confirm'])->middleware('permission:update');

        Route::get('policies/{tenantId}/{id}/history', [PolicyController::class, 'history']);
        Route::post('policies/{tenantId}/{id}/version', [PolicyController::class, 'createVersion'])->middleware('permission:create');
        // evaluate() is a pure function of (stored policy, request body): it
        // loads the policy, runs the rules against the supplied context and
        // returns the verdict. No INSERT, no UPDATE, nothing persisted. POST
        // only because the context arrives as a body. Read is sufficient and
        // correct — gating it would stop a Viewer from asking "would this be
        // allowed?", which is a read question.
        Route::post('policies/{tenantId}/{id}/evaluate', [PolicyController::class, 'evaluate']);
        Route::get('policies/{tenantId}/{id}', [PolicyController::class, 'show']);
        Route::post('policies', [PolicyController::class, 'store'])->middleware('permission:create');

        Route::get('evidence/{tenantId}/signal/{signalId}', [EvidenceController::class, 'forSignal']);

        // ---- ERP-entity lifecycle --------------------------------------------
        Route::patch('organizations/{tenantId}/{id}', [OrganizationController::class, 'update'])->middleware('permission:update');
        Route::post('organizations/{tenantId}/{id}/archive', [OrganizationController::class, 'archive'])->middleware('permission:update');
        Route::get('organizations/{tenantId}/{id}/audit', [OrganizationController::class, 'audit']);
        Route::get('organizations/{tenantId}/{id}/structure', [OrganizationController::class, 'structure']);
        Route::get('organizations/{tenantId}/{id}/data-quality', [OrganizationController::class, 'dataQuality']);

        // ---- Permanent organization deletion ---------------------------------
        // A SEPARATE OPERATION FROM THE ARCHIVE ABOVE, which stays exactly as it
        // was. Archive sets deleted_at on one row and needs permission:update;
        // this destroys the tenant and everything it owns, is irreversible, and
        // needs BOTH delete and tenant.manage — permissions only ADMIN and
        // TENANT_ADMIN hold, so a manager, analyst or viewer is refused by
        // RequirePermission before the controller runs. EnsureTenantScope has
        // already refused any caller addressing a tenant that is not their own.
        Route::get('organizations/{tenantId}/{id}/deletion-preview', [OrganizationDeletionController::class, 'preview'])
            ->middleware('permission:delete,tenant.manage');
        Route::delete('organizations/{tenantId}/{id}', [OrganizationDeletionController::class, 'destroy'])
            ->middleware('permission:delete,tenant.manage');

        Route::patch('departments/{tenantId}/{id}', [DepartmentController::class, 'update'])->middleware('permission:update');
        Route::post('departments/{tenantId}/{id}/archive', [DepartmentController::class, 'archive'])->middleware('permission:update');
        Route::get('departments/{tenantId}/{id}/audit', [DepartmentController::class, 'audit']);
        Route::get('departments/{tenantId}/{id}/twin', [DepartmentController::class, 'twin']);
        // Before nothing and after `{id}` — a distinct sub-path, so it cannot
        // be swallowed by the id route the way /summary and /intelligence were.
        Route::get('departments/{tenantId}/{id}/profile', [DepartmentController::class, 'profile']);
        // The whole department intelligence screen in ONE request — verdict,
        // evidence, blind spots and a page of the roster. Distinct sub-path for
        // the same reason as /profile above.
        Route::get('departments/{tenantId}/{id}/intelligence', [DepartmentController::class, 'departmentIntelligence']);

        Route::patch('people/{tenantId}/{id}', [PersonController::class, 'update'])->middleware('permission:update');
        Route::post('people/{tenantId}/{id}/archive', [PersonController::class, 'archive'])->middleware('permission:update');
        Route::get('people/{tenantId}/{id}/audit', [PersonController::class, 'audit']);
        Route::get('people/{tenantId}/{id}/twin', [PersonController::class, 'twin']);

        // ---- AI (model-agnostic, ADR-004) and graph reads (ADR-008 seam) -----
        Route::get('ai/providers', [AiController::class, 'providers']);
        Route::get('ai/executions/{tenantId}', [AiController::class, 'executions']);
        // summarizeEvidence currently SELECTs the evidence for a signal and
        // returns UNDETERMINED — no provider is wired, and it persists nothing
        // (it does not write hpbrain_ai_executions). As implemented it is a
        // read, so read is the honest gate.
        // REVISIT when a provider is actually wired: at that point this starts
        // spending money per call and is expected to record an execution row,
        // which makes it a create. The gate must change in the same commit as
        // the provider client, not after.
        // Calls a provider and is billed: an explicit action that needs `create`, never bare `read`.
        Route::post('ai/evidence/summarize', [AiController::class, 'summarizeEvidence'])->middleware('permission:create');

        /*
          Graph Explorer's reads. Every one of them is a READ — no verb beyond
          the group's `permission:read` is stated because none of them writes a
          row, and gating a visualisation of the organization's own data behind
          `create` would stop a Viewer from looking at what they can already
          read on every other screen.

          `label` and `id` travel as QUERY PARAMETERS on expand/node, not as
          path segments. The ids here are real values out of the data — a
          subject called "Business Studies", a standard called "CBSE-12" — and
          plenty of them contain characters a path segment mangles.
        */
        Route::get('graph/{tenantId}/overview', [GraphController::class, 'overview']);
        Route::get('graph/{tenantId}/expand', [GraphController::class, 'expand']);
        Route::get('graph/{tenantId}/node', [GraphController::class, 'node']);
        Route::get('graph/{tenantId}/summary', [GraphController::class, 'summary']);
        Route::get('graph/{tenantId}/vocabulary', [GraphController::class, 'vocabulary']);
        Route::get('graph/{tenantId}/search', [GraphController::class, 'search']);

        // The Signal->Evidence->Case->Hypothesis->Recommendation->Decision
        // trail for one intelligence-chain node — read-side plumbing for
        // Phase 5's "explain this signal" / "show the reasoning trail"
        // GraphRAG features. Pure read via GraphQueryPort, no AiGateway call,
        // so `read` like the other Graph Explorer endpoints above, not
        // `create` like graph/explain below.
        Route::get('graph/{tenantId}/trail', [GraphController::class, 'trail']);

        // Phase 3 Centralized KG — shortest path between two named entities.
        // Pure read via GraphQueryPort::path(), no AiGateway call, so `read`
        // like every other Graph Explorer endpoint above. Only genuinely
        // answers anything once graph.driver=neo4j; see GraphProjection's
        // and Neo4jGraphAdapter's own path() docblocks for why the MySQL
        // side is an honest "not supported" rather than a faked route.
        Route::get('graph/{tenantId}/path', [GraphController::class, 'path']);

        Route::get('graph/{tenantId}/entity/{label}/{id}/related', [GraphController::class, 'related']);
        Route::get('graph/{tenantId}/entity/{label}/{id}', [GraphController::class, 'entity']);

        // Phase 1 KG/CG — Context Graph: identity + recent activity + graph
        // relationships + historical outcomes for one Person or
        // Organization. Pure reads (GraphQueryPort + direct hpbrain_* reads,
        // no AiGateway call), so `read` like the Graph Explorer endpoints
        // above, not `create`.
        Route::get('context-graph/{tenantId}/{subjectType}/{subjectId}', [\App\Http\Controllers\Api\ContextGraphController::class, 'show']);

        // Graph RAG: one entity's facts/connections, narrated. Calls AiGateway
        // and is billed, so `create`, not the group's `read` — same rule
        // ai/evidence/summarize states above for the same reason.
        Route::get('graph/{tenantId}/explain/{label}/{id}', [\App\Http\Controllers\Api\GraphExplanationController::class, 'explain'])
            ->middleware('permission:create');

        // Phase 7.5 — cross-product GraphRAG: one person's record across
        // K-12, G2G and EB. profile() is pure aggregation (no AiGateway
        // call, so `read`); narrative() calls AiGateway and is billed, same
        // `create` rule as graph/explain above.
        Route::get('person/{tenantId}/{g2gUserId}/profile', [\App\Http\Controllers\Api\PersonProfileController::class, 'profile']);
        Route::get('person/{tenantId}/{g2gUserId}/narrative', [\App\Http\Controllers\Api\PersonProfileController::class, 'narrative'])
            ->middleware('permission:create');

        // Phase 6's first real RAG caller: retrieval (RetrievalService) then
        // grounding (AiGateway::completeWithRag()), both fixed earlier this
        // session with no caller until now. Billed, so `create`.
        Route::post('knowledge/{tenantId}/ask', [\App\Http\Controllers\Api\KnowledgeAskController::class, 'ask'])
            ->middleware('permission:create');

        Route::get('workspace/{tenantId}', [WorkspaceController::class, 'summary']);
        Route::get('workspace/{tenantId}/home-metrics', [WorkspaceController::class, 'homeMetrics']);
        Route::post('signals/generate', [SignalController::class, 'generate'])->middleware('permission:events.manage');

        // ---- Universal Platform Foundation ------------------------------------
        Route::get('industries/{tenantId}', [IndustryController::class, 'index']);
        Route::post('industries', [IndustryController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('industries/{tenantId}/{id}', [IndustryController::class, 'show']);
        Route::patch('industries/{tenantId}/{id}', [IndustryController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('industries/{tenantId}/{id}', [IndustryController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('organization-configs/{tenantId}', [OrganizationConfigController::class, 'index']);
        Route::post('organization-configs', [OrganizationConfigController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('organization-configs/{tenantId}/{id}', [OrganizationConfigController::class, 'show']);
        Route::patch('organization-configs/{tenantId}/{id}', [OrganizationConfigController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('organization-configs/{tenantId}/{id}', [OrganizationConfigController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('terminology/{tenantId}', [TerminologyController::class, 'index']);
        Route::post('terminology', [TerminologyController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('terminology/{tenantId}/{id}', [TerminologyController::class, 'show']);
        Route::patch('terminology/{tenantId}/{id}', [TerminologyController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('terminology/{tenantId}/{id}', [TerminologyController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('entity-mappings/{tenantId}', [EntityMappingController::class, 'index']);
        Route::post('entity-mappings', [EntityMappingController::class, 'store'])->middleware('permission:tenant.manage');
        Route::get('entity-mappings/{tenantId}/{id}', [EntityMappingController::class, 'show']);
        Route::patch('entity-mappings/{tenantId}/{id}', [EntityMappingController::class, 'update'])->middleware('permission:tenant.manage');
        Route::delete('entity-mappings/{tenantId}/{id}', [EntityMappingController::class, 'destroy'])->middleware('permission:tenant.manage');

        Route::get('feature-flags/{tenantId}', [FeatureFlagController::class, 'index']);
        Route::post('feature-flags', [FeatureFlagController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('feature-flags/{tenantId}/{id}', [FeatureFlagController::class, 'show']);
        Route::patch('feature-flags/{tenantId}/{id}', [FeatureFlagController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('feature-flags/{tenantId}/{id}', [FeatureFlagController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('modules/{tenantId}', [ModuleController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('modules', [ModuleController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('modules/{tenantId}/{id}', [ModuleController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('modules/{tenantId}/{id}', [ModuleController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('modules/{tenantId}/{id}', [ModuleController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('organization-modules/{tenantId}', [OrganizationModuleController::class, 'index']);
        Route::post('organization-modules', [OrganizationModuleController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('organization-modules/{tenantId}/{id}', [OrganizationModuleController::class, 'show']);
        Route::patch('organization-modules/{tenantId}/{id}', [OrganizationModuleController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('organization-modules/{tenantId}/{id}', [OrganizationModuleController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('navigation/{tenantId}', [NavigationController::class, 'index']);
        Route::post('navigation', [NavigationController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('navigation/{tenantId}/{id}', [NavigationController::class, 'show']);
        Route::patch('navigation/{tenantId}/{id}', [NavigationController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('navigation/{tenantId}/{id}', [NavigationController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('dashboards/{tenantId}', [DashboardController::class, 'index']);
        Route::post('dashboards', [DashboardController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('dashboards/{tenantId}/{id}', [DashboardController::class, 'show']);
        Route::patch('dashboards/{tenantId}/{id}', [DashboardController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('dashboards/{tenantId}/{id}', [DashboardController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('dashboard-widgets/{tenantId}', [DashboardWidgetController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('dashboard-widgets', [DashboardWidgetController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('dashboard-widgets/{tenantId}/{id}', [DashboardWidgetController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('dashboard-widgets/{tenantId}/{id}', [DashboardWidgetController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('dashboard-widgets/{tenantId}/{id}', [DashboardWidgetController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('branding/{tenantId}', [BrandingController::class, 'index']);
        Route::post('branding', [BrandingController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('branding/{tenantId}/{id}', [BrandingController::class, 'show']);
        Route::patch('branding/{tenantId}/{id}', [BrandingController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('branding/{tenantId}/{id}', [BrandingController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('themes/{tenantId}', [ThemeController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('themes', [ThemeController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('themes/{tenantId}/{id}', [ThemeController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('themes/{tenantId}/{id}', [ThemeController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('themes/{tenantId}/{id}', [ThemeController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('forms/{tenantId}', [FormController::class, 'index']);
        Route::post('forms', [FormController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('forms/{tenantId}/{id}', [FormController::class, 'show']);
        Route::patch('forms/{tenantId}/{id}', [FormController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('forms/{tenantId}/{id}', [FormController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('config-versions/{tenantId}', [ConfigVersionController::class, 'index']);
        Route::post('config-versions', [ConfigVersionController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('config-versions/{tenantId}/{id}', [ConfigVersionController::class, 'show']);
        Route::post('config-versions/{tenantId}/{id}/activate', [ConfigVersionController::class, 'activate'])->middleware('permission:settings.manage');
        Route::post('config-versions/{tenantId}/{id}/rollback', [ConfigVersionController::class, 'rollback'])->middleware('permission:settings.manage');

        Route::get('industry-templates/{tenantId}', [IndustryTemplateController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('industry-templates', [IndustryTemplateController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('industry-templates/{tenantId}/{id}', [IndustryTemplateController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('industry-templates/{tenantId}/{id}', [IndustryTemplateController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('industry-templates/{tenantId}/{id}', [IndustryTemplateController::class, 'destroy'])->middleware('permission:settings.manage');

        // ---- Universal Organization Engine (Prompt 3.2) -----------------------
        Route::get('organization-types/{tenantId}', [OrganizationTypeController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('organization-types', [OrganizationTypeController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('organization-types/{tenantId}/{id}', [OrganizationTypeController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('organization-types/{tenantId}/{id}', [OrganizationTypeController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('organization-types/{tenantId}/{id}', [OrganizationTypeController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('organization-units/{tenantId}', [OrganizationUnitController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('organization-units', [OrganizationUnitController::class, 'store'])->middleware('permission:settings.manage');

        /*
         | LITERAL SEGMENTS BEFORE {id}. Laravel matches first-registered-wins,
         | so while these two sat below organization-units/{tenantId}/{id} they
         | were unreachable: /organization-units/7/hierarchy resolved to show()
         | with $id = 'hierarchy' and answered 404 organization_unit_not_found.
         | hierarchy() and tree() had therefore never executed
         | (docs/API-FUNCTIONAL-AUDIT.md F3).
         |
         | Keep any future literal route in this block, above the {id} lines.
         */
        Route::get('organization-units/{tenantId}/hierarchy', [OrganizationUnitController::class, 'hierarchy'])->middleware('permission:settings.manage');
        Route::get('organization-units/{tenantId}/tree', [OrganizationUnitController::class, 'tree'])->middleware('permission:settings.manage');

        Route::get('organization-units/{tenantId}/{id}', [OrganizationUnitController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('organization-units/{tenantId}/{id}', [OrganizationUnitController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('organization-units/{tenantId}/{id}', [OrganizationUnitController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('roles/{tenantId}', [RoleController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('roles', [RoleController::class, 'store'])->middleware('permission:settings.manage');
        // Literal segment, so it is registered before roles/{tenantId}/{id}.
        Route::get('roles/{tenantId}/matrix', [RoleController::class, 'matrix'])->middleware('permission:settings.manage');
        Route::get('roles/{tenantId}/{id}', [RoleController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('roles/{tenantId}/{id}', [RoleController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('roles/{tenantId}/{id}', [RoleController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('positions/{tenantId}', [PositionController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('positions', [PositionController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('positions/{tenantId}/{id}', [PositionController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('positions/{tenantId}/{id}', [PositionController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('positions/{tenantId}/{id}', [PositionController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('skills/{tenantId}', [SkillController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('skills', [SkillController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('skills/{tenantId}/{id}', [SkillController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('skills/{tenantId}/{id}', [SkillController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('skills/{tenantId}/{id}', [SkillController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('competencies/{tenantId}', [CompetencyController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('competencies', [CompetencyController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('competencies/{tenantId}/{id}', [CompetencyController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('competencies/{tenantId}/{id}', [CompetencyController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('competencies/{tenantId}/{id}', [CompetencyController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('person-roles/{tenantId}', [PersonRoleController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('person-roles', [PersonRoleController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('person-roles/{tenantId}/{id}', [PersonRoleController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('person-roles/{tenantId}/{id}', [PersonRoleController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('person-roles/{tenantId}/{id}', [PersonRoleController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('person-skills/{tenantId}', [PersonSkillController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('person-skills', [PersonSkillController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('person-skills/{tenantId}/{id}', [PersonSkillController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('person-skills/{tenantId}/{id}', [PersonSkillController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('person-skills/{tenantId}/{id}', [PersonSkillController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('person-competencies/{tenantId}', [PersonCompetencyController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('person-competencies', [PersonCompetencyController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('person-competencies/{tenantId}/{id}', [PersonCompetencyController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('person-competencies/{tenantId}/{id}', [PersonCompetencyController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('person-competencies/{tenantId}/{id}', [PersonCompetencyController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('location-types/{tenantId}', [LocationTypeController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('location-types', [LocationTypeController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('location-types/{tenantId}/{id}', [LocationTypeController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('location-types/{tenantId}/{id}', [LocationTypeController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('location-types/{tenantId}/{id}', [LocationTypeController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('locations/{tenantId}', [LocationController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('locations', [LocationController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('locations/{tenantId}/{id}', [LocationController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('locations/{tenantId}/{id}', [LocationController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('locations/{tenantId}/{id}', [LocationController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('reporting-structures/{tenantId}', [ReportingStructureController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('reporting-structures', [ReportingStructureController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('reporting-structures/{tenantId}/{id}', [ReportingStructureController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('reporting-structures/{tenantId}/{id}', [ReportingStructureController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('reporting-structures/{tenantId}/{id}', [ReportingStructureController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('onboarding/{tenantId}', [OnboardingController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('onboarding/{tenantId}/start', [OnboardingController::class, 'start'])->middleware('permission:settings.manage');
        Route::get('onboarding/{tenantId}/{id}', [OnboardingController::class, 'show'])->middleware('permission:settings.manage');
        Route::post('onboarding/{tenantId}/{id}/complete-step', [OnboardingController::class, 'completeStep'])->middleware('permission:settings.manage');
        Route::get('onboarding/{tenantId}/{id}/next-step', [OnboardingController::class, 'getNextStep'])->middleware('permission:settings.manage');
        Route::post('onboarding/{tenantId}/{id}/validate-step', [OnboardingController::class, 'validateStep'])->middleware('permission:settings.manage');
        Route::post('onboarding/{tenantId}/{id}/activate', [OnboardingController::class, 'activate'])->middleware('permission:settings.manage');
        Route::post('onboarding/{tenantId}/{id}/abandon', [OnboardingController::class, 'abandon'])->middleware('permission:settings.manage');
        Route::get('onboarding/{tenantId}/{id}/readiness', [OnboardingController::class, 'readiness'])->middleware('permission:settings.manage');
        Route::post('onboarding/{tenantId}/{id}/readiness/run', [OnboardingController::class, 'runReadinessChecks'])->middleware('permission:settings.manage');

        Route::get('imports/{tenantId}', [ImportController::class, 'index'])->middleware('permission:settings.manage');
        Route::get('imports/{tenantId}/{id}', [ImportController::class, 'show'])->middleware('permission:settings.manage');
        Route::post('imports/validate', [ImportController::class, 'validate'])->middleware('permission:settings.manage');
        Route::post('imports/preview', [ImportController::class, 'preview'])->middleware('permission:settings.manage');
        Route::post('imports/detect-duplicates', [ImportController::class, 'detectDuplicates'])->middleware('permission:settings.manage');
        Route::post('imports', [ImportController::class, 'start'])->middleware('permission:settings.manage');
        Route::post('imports/{tenantId}/{id}/process', [ImportController::class, 'process'])->middleware('permission:settings.manage');
        Route::post('imports/{tenantId}/{id}/rollback', [ImportController::class, 'rollback'])->middleware('permission:settings.manage');
        Route::get('imports/{tenantId}/{id}/logs', [ImportController::class, 'logs'])->middleware('permission:settings.manage');

        // ---- Ingestion (external upload + internal ERP read) ------------------
        // Sits with the imports routes because it writes the same
        // hpbrain_import_jobs / hpbrain_import_logs tables and is undone by the
        // same POST /imports/{tenantId}/{id}/rollback.
        Route::get('ingestion/sources/{tenantId}', [IngestionController::class, 'sources'])->middleware('permission:settings.manage');
        Route::post('ingestion/upload', [IngestionController::class, 'upload'])->middleware('permission:settings.manage');
        Route::post('ingestion/internal', [IngestionController::class, 'internal'])->middleware('permission:settings.manage');
        Route::post('ingestion/{tenantId}/{jobId}/commit', [IngestionController::class, 'commit'])->middleware('permission:settings.manage');

        // ---- Google Drive connector -------------------------------------------
        Route::get('google-drive', [GoogleDriveController::class, 'show'])->middleware('permission:settings.manage');
        Route::put('google-drive/credentials', [GoogleDriveController::class, 'saveCredentials'])->middleware('permission:settings.manage');
        Route::delete('google-drive/credentials', [GoogleDriveController::class, 'clearCredentials'])->middleware('permission:settings.manage');
        Route::post('google-drive/connect', [GoogleDriveController::class, 'connect'])->middleware('permission:settings.manage'); // no throttle: unnamed throttles share one counter per user, and this only mints a signed state
        Route::get('google-drive/folders', [GoogleDriveController::class, 'folders'])->middleware(['permission:settings.manage', 'throttle:60,1']);
        Route::put('google-drive/folder', [GoogleDriveController::class, 'chooseFolder'])->middleware('permission:settings.manage');
        Route::post('google-drive/sync', [GoogleDriveController::class, 'sync'])->middleware('permission:settings.manage'); // overlap refused by DriveService::markQueued
        Route::delete('google-drive', [GoogleDriveController::class, 'destroy'])->middleware('permission:settings.manage');

        // ---- Microsoft 365 connectors (SharePoint, Outlook) -------------------
        // {service} is checked in MicrosoftService (anything but sharepoint|outlook|onedrive|teams is a 404 after the permission check). No throttle on
        // connect/sync: unnamed throttles share one counter per user; overlap is refused by
        // MicrosoftService::markQueued. The read-only browsing routes carry no throttle either: the shared
        // per-user counter would starve other throttled routes (SecurityMatrixTest sweeps every permissioned route).
        Route::get('microsoft', [MicrosoftController::class, 'show'])->middleware('permission:settings.manage');
        Route::put('microsoft/credentials', [MicrosoftController::class, 'saveCredentials'])->middleware('permission:settings.manage');
        Route::delete('microsoft/credentials', [MicrosoftController::class, 'clearCredentials'])->middleware('permission:settings.manage');
        Route::get('microsoft/sharepoint/sites', [MicrosoftController::class, 'sites'])->middleware('permission:settings.manage');
        Route::get('microsoft/sharepoint/sites/{siteId}/drives', [MicrosoftController::class, 'drives'])->middleware('permission:settings.manage');
        Route::get('microsoft/sharepoint/drives/{driveId}/folders', [MicrosoftController::class, 'folders'])->middleware('permission:settings.manage');
        Route::put('microsoft/sharepoint/scope', [MicrosoftController::class, 'chooseSharePointScope'])->middleware('permission:settings.manage');
        Route::get('microsoft/outlook/folders', [MicrosoftController::class, 'mailFolders'])->middleware('permission:settings.manage');
        Route::put('microsoft/outlook/scope', [MicrosoftController::class, 'chooseOutlookScope'])->middleware('permission:settings.manage');
        // ---- OneDrive + Teams (same infrastructure; {service} below also accepts onedrive|teams) ----
        Route::get('microsoft/onedrive/folders', [MicrosoftController::class, 'oneDriveFolders'])->middleware('permission:settings.manage');
        Route::put('microsoft/onedrive/scope', [MicrosoftController::class, 'chooseOneDriveScope'])->middleware('permission:settings.manage');
        Route::get('microsoft/teams/channels', [MicrosoftController::class, 'teamsChannels'])->middleware('permission:settings.manage');
        Route::put('microsoft/teams/scope', [MicrosoftController::class, 'chooseTeamsScope'])->middleware('permission:settings.manage');
        Route::post('microsoft/{service}/connect', [MicrosoftController::class, 'connect'])->middleware('permission:settings.manage');
        // ---- BEGIN Gmail + Google Calendar connectors --------------------------
        // {service} is gmail|calendar (anything else is a 404 in GoogleWorkspaceService after the permission check). No throttle on
        // connect/sync/browse routes: unnamed throttles share one counter per user; overlap is refused by markQueued. The Google app keys
        // are the Drive connector's (PUT google-drive/credentials).
        Route::get('google-workspace', [GoogleWorkspaceController::class, 'show'])->middleware('permission:settings.manage');
        Route::get('google-workspace/gmail/labels', [GoogleWorkspaceController::class, 'labels'])->middleware('permission:settings.manage');
        Route::put('google-workspace/gmail/scope', [GoogleWorkspaceController::class, 'chooseGmailScope'])->middleware('permission:settings.manage');
        Route::get('google-workspace/calendar/calendars', [GoogleWorkspaceController::class, 'calendars'])->middleware('permission:settings.manage');
        Route::put('google-workspace/calendar/scope', [GoogleWorkspaceController::class, 'chooseCalendarScope'])->middleware('permission:settings.manage');
        Route::post('google-workspace/{service}/connect', [GoogleWorkspaceController::class, 'connect'])->middleware('permission:settings.manage');
        Route::post('google-workspace/{service}/sync', [GoogleWorkspaceController::class, 'sync'])->middleware('permission:settings.manage');
        Route::delete('google-workspace/{service}', [GoogleWorkspaceController::class, 'destroy'])->middleware('permission:settings.manage');
        // ---- END Gmail + Google Calendar connectors ----------------------------
        Route::post('microsoft/{service}/sync', [MicrosoftController::class, 'sync'])->middleware('permission:settings.manage');
        Route::delete('microsoft/{service}', [MicrosoftController::class, 'destroy'])->middleware('permission:settings.manage');

        // ---- Slack connector (public channels -> messages) --------------------
        // One workspace per tenant. No throttle on connect/sync/browse: unnamed throttles share one counter per user;
        // overlap is refused by SlackService::markQueued.
        Route::get('slack', [SlackController::class, 'show'])->middleware('permission:settings.manage');
        Route::put('slack/credentials', [SlackController::class, 'saveCredentials'])->middleware('permission:settings.manage');
        Route::delete('slack/credentials', [SlackController::class, 'clearCredentials'])->middleware('permission:settings.manage');
        Route::post('slack/connect', [SlackController::class, 'connect'])->middleware('permission:settings.manage');
        Route::get('slack/channels', [SlackController::class, 'channels'])->middleware('permission:settings.manage');
        Route::put('slack/scope', [SlackController::class, 'chooseScope'])->middleware('permission:settings.manage');
        Route::post('slack/sync', [SlackController::class, 'sync'])->middleware('permission:settings.manage');
        Route::delete('slack', [SlackController::class, 'destroy'])->middleware('permission:settings.manage');


        // ---- Universal SQL Database Connector ---------------------------------
        // No route carries a tenant id: the tenant is the verified token's.
        Route::get('db-connectors/drivers', [DatabaseConnectorController::class, 'drivers'])->middleware('permission:settings.manage');
        Route::get('db-connectors/context', [DatabaseConnectorController::class, 'context'])->middleware('permission:settings.manage');
        Route::post('db-connectors/test', [DatabaseConnectorController::class, 'testUnsaved'])->middleware(['permission:settings.manage', 'throttle:20,1']);
        Route::get('db-connections', [DatabaseConnectorController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('db-connections', [DatabaseConnectorController::class, 'store'])->middleware(['permission:settings.manage', 'throttle:20,1']);
        Route::get('db-connections/{id}', [DatabaseConnectorController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('db-connections/{id}', [DatabaseConnectorController::class, 'update'])->middleware(['permission:settings.manage', 'throttle:20,1']);
        Route::delete('db-connections/{id}', [DatabaseConnectorController::class, 'destroy'])->middleware('permission:settings.manage');
        Route::post('db-connections/{id}/test', [DatabaseConnectorController::class, 'test'])->middleware(['permission:settings.manage', 'throttle:20,1']);
        Route::post('db-connections/{id}/discover', [DatabaseConnectorController::class, 'discover'])->middleware(['permission:settings.manage', 'throttle:20,1']);
        Route::get('db-connections/{id}/schema', [DatabaseConnectorController::class, 'schema'])->middleware('permission:settings.manage');
        Route::get('db-connections/{id}/organizations', [DatabaseConnectorController::class, 'organizations'])->middleware(['permission:settings.manage', 'throttle:60,1']);
        Route::get('db-connections/{id}/organizations/related', [DatabaseConnectorController::class, 'relatedRecords'])->middleware(['permission:settings.manage', 'throttle:30,1']);
        Route::get('db-connections/{id}/mapping', [DatabaseConnectorController::class, 'showMapping'])->middleware('permission:settings.manage');
        Route::put('db-connections/{id}/mapping', [DatabaseConnectorController::class, 'saveMapping'])->middleware('permission:settings.manage');
        Route::post('db-connections/{id}/mapping/validate', [DatabaseConnectorController::class, 'validateMapping'])->middleware('permission:settings.manage');
        Route::post('db-connections/{id}/preview', [DatabaseConnectorController::class, 'preview'])->middleware(['permission:settings.manage', 'throttle:30,1']);
        Route::post('db-connections/{id}/approve', [DatabaseConnectorController::class, 'approve'])->middleware('permission:settings.manage');
        Route::post('db-connections/{id}/sync', [DatabaseConnectorController::class, 'syncNow'])->middleware('permission:settings.manage'); // overlap is refused by DbSyncRunRepository::hasActive
        Route::patch('db-connections/{id}/schedule', [DatabaseConnectorController::class, 'schedule'])->middleware('permission:settings.manage');
        Route::get('db-connections/{id}/sync-runs', [DatabaseConnectorController::class, 'syncRuns'])->middleware('permission:settings.manage');

        // ---- Generic REST API connector (read-only GET) -----------------------
        // No throttle: unnamed throttles share one counter per user; overlap is refused by RestConnectionRepository::claimSync.
        Route::get('rest-connections', [RestConnectorController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('rest-connections', [RestConnectorController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('rest-connections/{id}', [RestConnectorController::class, 'show'])->middleware('permission:settings.manage');
        Route::put('rest-connections/{id}', [RestConnectorController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('rest-connections/{id}', [RestConnectorController::class, 'destroy'])->middleware('permission:settings.manage');
        Route::post('rest-connections/{id}/test', [RestConnectorController::class, 'test'])->middleware('permission:settings.manage');
        Route::post('rest-connections/{id}/sync', [RestConnectorController::class, 'sync'])->middleware('permission:settings.manage');
        Route::post('rest-connections/{id}/webhook/rotate', [RestConnectorController::class, 'rotateWebhook'])->middleware('permission:settings.manage');

        // ---- Storage connectors (Amazon S3, Local File System) -----------------
        Route::get('storage-connections', [StorageConnectorController::class, 'index'])->middleware('permission:settings.manage');
        Route::get('storage-connections/roots', [StorageConnectorController::class, 'roots'])->middleware('permission:settings.manage');
        Route::post('storage-connections', [StorageConnectorController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('storage-connections/{id}', [StorageConnectorController::class, 'show'])->middleware('permission:settings.manage');
        Route::put('storage-connections/{id}', [StorageConnectorController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('storage-connections/{id}', [StorageConnectorController::class, 'destroy'])->middleware('permission:settings.manage');
        Route::post('storage-connections/{id}/test', [StorageConnectorController::class, 'test'])->middleware('permission:settings.manage');
        Route::post('storage-connections/{id}/sync', [StorageConnectorController::class, 'sync'])->middleware('permission:settings.manage');

        // ---- Notion & Atlassian Cloud (Confluence, Jira) ---------------------
        Route::get('notion', [NotionController::class, 'show'])->middleware('permission:settings.manage');
        Route::put('notion/credentials', [NotionController::class, 'saveCredentials'])->middleware('permission:settings.manage');
        Route::delete('notion/credentials', [NotionController::class, 'clearCredentials'])->middleware('permission:settings.manage');
        Route::get('notion/pages', [NotionController::class, 'pages'])->middleware('permission:settings.manage');
        Route::put('notion/scope', [NotionController::class, 'chooseScope'])->middleware('permission:settings.manage');
        Route::post('notion/sync', [NotionController::class, 'sync'])->middleware('permission:settings.manage');
        Route::delete('notion', [NotionController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('atlassian', [AtlassianController::class, 'show'])->middleware('permission:settings.manage');
        Route::put('atlassian/credentials', [AtlassianController::class, 'saveCredentials'])->middleware('permission:settings.manage');
        Route::delete('atlassian/credentials', [AtlassianController::class, 'clearCredentials'])->middleware('permission:settings.manage');
        Route::post('atlassian/{service}/connect', [AtlassianController::class, 'connect'])->middleware('permission:settings.manage');
        Route::get('atlassian/confluence/sites', [AtlassianController::class, 'confluenceSites'])->middleware('permission:settings.manage');
        Route::get('atlassian/confluence/spaces', [AtlassianController::class, 'confluenceSpaces'])->middleware('permission:settings.manage');
        Route::put('atlassian/confluence/scope', [AtlassianController::class, 'chooseConfluenceScope'])->middleware('permission:settings.manage');
        Route::get('atlassian/jira/sites', [AtlassianController::class, 'jiraSites'])->middleware('permission:settings.manage');
        Route::get('atlassian/jira/projects', [AtlassianController::class, 'jiraProjects'])->middleware('permission:settings.manage');
        Route::put('atlassian/jira/scope', [AtlassianController::class, 'chooseJiraScope'])->middleware('permission:settings.manage');
        Route::post('atlassian/{service}/sync', [AtlassianController::class, 'sync'])->middleware('permission:settings.manage');
        Route::delete('atlassian/{service}', [AtlassianController::class, 'destroy'])->middleware('permission:settings.manage');

        // ---- CRM Connectors (Salesforce, HubSpot, Zoho CRM) ------------------
        Route::get('crm', [CrmController::class, 'show'])->middleware('permission:settings.manage');
        Route::put('crm/{service}/credentials', [CrmController::class, 'saveCredentials'])->middleware('permission:settings.manage');
        Route::delete('crm/{service}/credentials', [CrmController::class, 'clearCredentials'])->middleware('permission:settings.manage');
        Route::post('crm/{service}/connect', [CrmController::class, 'connect'])->middleware('permission:settings.manage');
        Route::put('crm/{service}/scope', [CrmController::class, 'chooseScope'])->middleware('permission:settings.manage');
        Route::post('crm/{service}/sync', [CrmController::class, 'sync'])->middleware('permission:settings.manage');
        Route::delete('crm/{service}', [CrmController::class, 'destroy'])->middleware('permission:settings.manage');

        // ---- Enterprise System Connectors (SAP, Odoo, ServiceNow) ------------
        Route::get('enterprise-systems/{service}', [EnterpriseSystemController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('enterprise-systems/{service}', [EnterpriseSystemController::class, 'store'])->middleware('permission:settings.manage');
        Route::put('enterprise-systems/{service}/{id}', [EnterpriseSystemController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('enterprise-systems/{service}/{id}', [EnterpriseSystemController::class, 'destroy'])->middleware('permission:settings.manage');
        Route::post('enterprise-systems/{service}/{id}/test', [EnterpriseSystemController::class, 'test'])->middleware('permission:settings.manage');
        Route::get('enterprise-systems/{service}/{id}/discover', [EnterpriseSystemController::class, 'discover'])->middleware('permission:settings.manage');
        Route::post('enterprise-systems/{service}/{id}/sync', [EnterpriseSystemController::class, 'sync'])->middleware('permission:settings.manage');

        // ---- HR & Identity Connectors (Workday, Darwinbox, Okta, Entra) ------
        Route::get('hr-identity', [HrIdentityController::class, 'show'])->middleware('permission:settings.manage');
        Route::post('hr-identity/entra/connect', [HrIdentityController::class, 'connectEntra'])->middleware('permission:settings.manage');
        Route::put('hr-identity/{service}', [HrIdentityController::class, 'save'])->middleware('permission:settings.manage');
        Route::delete('hr-identity/{service}', [HrIdentityController::class, 'destroy'])->middleware('permission:settings.manage');
        Route::post('hr-identity/{service}/test', [HrIdentityController::class, 'test'])->middleware('permission:settings.manage');
        Route::post('hr-identity/{service}/sync', [HrIdentityController::class, 'sync'])->middleware('permission:settings.manage');

        // ---- Analytics Connectors (Snowflake, BigQuery, Power BI, Tableau) ---
        Route::get('analytics-connectors/summary', [AnalyticsConnectorController::class, 'summary'])->middleware('permission:settings.manage');
        Route::post('analytics-connectors/powerbi/connect', [AnalyticsConnectorController::class, 'powerbiConnect'])->middleware('permission:settings.manage');
        Route::get('analytics-connectors/{service}', [AnalyticsConnectorController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('analytics-connectors/{service}', [AnalyticsConnectorController::class, 'store'])->middleware('permission:settings.manage');
        Route::put('analytics-connectors/{service}/{id}', [AnalyticsConnectorController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('analytics-connectors/{service}/{id}', [AnalyticsConnectorController::class, 'destroy'])->middleware('permission:settings.manage');
        Route::post('analytics-connectors/{service}/{id}/test', [AnalyticsConnectorController::class, 'test'])->middleware('permission:settings.manage');
        Route::get('analytics-connectors/{service}/{id}/discover', [AnalyticsConnectorController::class, 'discover'])->middleware('permission:settings.manage');
        Route::post('analytics-connectors/{service}/{id}/sync', [AnalyticsConnectorController::class, 'sync'])->middleware('permission:settings.manage');

        // ---- Catalog, Lineage & GitHub Connectors ----------------------------
        Route::get('clg-connections', [CatalogLineageGithubController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('clg-connections', [CatalogLineageGithubController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('clg-connections/{id}', [CatalogLineageGithubController::class, 'show'])->middleware('permission:settings.manage');
        Route::put('clg-connections/{id}', [CatalogLineageGithubController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('clg-connections/{id}', [CatalogLineageGithubController::class, 'destroy'])->middleware('permission:settings.manage');
        Route::post('clg-connections/{id}/test', [CatalogLineageGithubController::class, 'test'])->middleware('permission:settings.manage');
        Route::post('clg-connections/{id}/discover', [CatalogLineageGithubController::class, 'discover'])->middleware('permission:settings.manage');
        Route::get('clg-connections/{id}/repos', [CatalogLineageGithubController::class, 'repos'])->middleware('permission:settings.manage');
        Route::post('clg-connections/{id}/sync', [CatalogLineageGithubController::class, 'sync'])->middleware('permission:settings.manage');
        Route::post('clg-connections/{id}/webhook/rotate', [CatalogLineageGithubController::class, 'rotateWebhook'])->middleware('permission:settings.manage');

        // ---- External Intelligence Connectors --------------------------------
        Route::get('external-intel/worldbank/indicators', [ExternalIntelligenceController::class, 'indicators'])->middleware('permission:settings.manage');
        Route::get('external-intel/{service}', [ExternalIntelligenceController::class, 'show'])->middleware('permission:settings.manage');
        Route::put('external-intel/{service}', [ExternalIntelligenceController::class, 'upsert'])->middleware('permission:settings.manage');
        Route::delete('external-intel/{service}/credentials', [ExternalIntelligenceController::class, 'clearCredentials'])->middleware('permission:settings.manage');
        Route::post('external-intel/{service}/sync', [ExternalIntelligenceController::class, 'sync'])->middleware('permission:settings.manage');
        Route::delete('external-intel/{service}', [ExternalIntelligenceController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('readiness-checks/{tenantId}', [ReadinessCheckController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('readiness-checks', [ReadinessCheckController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('readiness-checks/{tenantId}/{id}', [ReadinessCheckController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('readiness-checks/{tenantId}/{id}', [ReadinessCheckController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('readiness-checks/{tenantId}/{id}', [ReadinessCheckController::class, 'destroy'])->middleware('permission:settings.manage');

        Route::get('template-overrides/{tenantId}', [TemplateOverrideController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('template-overrides', [TemplateOverrideController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('template-overrides/{tenantId}/{id}', [TemplateOverrideController::class, 'show'])->middleware('permission:settings.manage');
        Route::patch('template-overrides/{tenantId}/{id}', [TemplateOverrideController::class, 'update'])->middleware('permission:settings.manage');
        Route::delete('template-overrides/{tenantId}/{id}', [TemplateOverrideController::class, 'destroy'])->middleware('permission:settings.manage');

        // ---- Universal AI Brain (Prompt 3.3) ---------------------------------
        Route::prefix('ai')->group(function () {
            // TENANT-SCOPED, like every other index in this group.
            //
            // This was declared as a bare `providers`, which is the same
            // method+URI as `ai/providers` above (AiController@providers).
            // Laravel's route collection is keyed on method+URI, so the later
            // registration REPLACED the earlier one outright — the capability
            // endpoint stopped existing, and callers expecting its
            // {providers:[{name,available}]} payload silently received this
            // controller's name-keyed {name,class} map instead. That is what
            // crashed the home screen on `providers.filter`.
            //
            // The two are different resources that happened to collide on one
            // URL: AiController@providers reports which providers the
            // environment has keys for, while this lists a tenant's configured
            // provider records. Matching the {tenantId} pattern its four
            // siblings already use separates them.
            Route::get('providers/{tenantId}', [AiProviderController::class, 'index']);
            Route::post('providers', [AiProviderController::class, 'store'])->middleware('permission:settings.manage');
            Route::get('providers/{tenantId}/{id}', [AiProviderController::class, 'show']);
            Route::patch('providers/{tenantId}/{id}', [AiProviderController::class, 'update'])->middleware('permission:settings.manage');
            Route::delete('providers/{tenantId}/{id}', [AiProviderController::class, 'destroy'])->middleware('permission:settings.manage');
            Route::post('providers/{tenantId}/{id}/test', [AiProviderController::class, 'test'])->middleware('permission:settings.manage');
            Route::post('providers/{tenantId}/{id}/activate', [AiProviderController::class, 'setActive'])->middleware('permission:settings.manage');

            Route::get('prompt-templates/{tenantId}', [AiPromptTemplateController::class, 'index'])->middleware('permission:settings.manage');
            Route::post('prompt-templates', [AiPromptTemplateController::class, 'store'])->middleware('permission:settings.manage');
            Route::get('prompt-templates/{tenantId}/{id}', [AiPromptTemplateController::class, 'show'])->middleware('permission:settings.manage');
            Route::patch('prompt-templates/{tenantId}/{id}', [AiPromptTemplateController::class, 'update'])->middleware('permission:settings.manage');
            Route::delete('prompt-templates/{tenantId}/{id}', [AiPromptTemplateController::class, 'destroy'])->middleware('permission:settings.manage');
            Route::get('prompt-templates/{tenantId}/{id}/versions', [AiPromptTemplateController::class, 'versions']);
            Route::get('prompt-templates/{tenantId}/{id}/render', [AiPromptTemplateController::class, 'render']);

            Route::get('evaluations/{tenantId}', [AiEvaluationController::class, 'index'])->middleware('permission:settings.manage');
            Route::post('evaluations', [AiEvaluationController::class, 'store'])->middleware('permission:settings.manage');
            Route::get('evaluations/{tenantId}/{id}', [AiEvaluationController::class, 'show'])->middleware('permission:settings.manage');
            Route::post('evaluations/{tenantId}/{id}/run', [AiEvaluationController::class, 'run'])->middleware('permission:settings.manage');
            Route::get('evaluations/{tenantId}/{id}/results', [AiEvaluationController::class, 'results'])->middleware('permission:settings.manage');

            Route::get('feedback/{tenantId}', [AiFeedbackController::class, 'index']);
            Route::post('feedback', [AiFeedbackController::class, 'store']);
            Route::get('feedback/{tenantId}/{id}', [AiFeedbackController::class, 'show']);

            Route::get('quotas/{tenantId}', [AiQuotaController::class, 'index'])->middleware('permission:settings.manage');
            Route::post('quotas', [AiQuotaController::class, 'store'])->middleware('permission:settings.manage');
            Route::get('quotas/{tenantId}/{id}', [AiQuotaController::class, 'show'])->middleware('permission:settings.manage');
            Route::patch('quotas/{tenantId}/{id}', [AiQuotaController::class, 'update'])->middleware('permission:settings.manage');
            Route::post('quotas/{tenantId}/{id}/reset', [AiQuotaController::class, 'reset'])->middleware('permission:settings.manage');

            Route::get('workspace/sessions', [AiWorkspaceController::class, 'sessions']);
            Route::post('workspace/sessions', [AiWorkspaceController::class, 'store'])->middleware('permission:create');
            Route::get('workspace/sessions/{sessionId}/messages', [AiWorkspaceController::class, 'messages']);
            Route::post('workspace/sessions/{sessionId}/messages', [AiWorkspaceController::class, 'send'])->middleware('permission:create');
            Route::post('workspace/sessions/{sessionId}/messages/{messageId}/regenerate', [AiWorkspaceController::class, 'regenerate'])->middleware('permission:create');
            Route::post('workspace/sessions/{sessionId}/messages/{messageId}/explain', [AiWorkspaceController::class, 'explain'])->middleware('permission:create');
            Route::get('workspace/sessions/{sessionId}/messages/{messageId}/follow-up', [AiWorkspaceController::class, 'followUp']);
            Route::get('workspace/sessions/{sessionId}/history', [AiWorkspaceController::class, 'history']);

            // Phase 5 GraphRAG: "workspace intelligence from graph
            // context" — same shared-trait pattern as the seven narrative
            // endpoints already built on BuildsGraphRagNarrative. Scopes
            // to the session's own bound entity when it has one and that
            // entity still resolves, else to the organization-wide
            // briefing. See AiWorkspaceController::graphNarrative(). Calls
            // AiGateway and is billed, so `create`, same rule every other
            // graph narrative route in this file states.
            Route::get('workspace/sessions/{sessionId}/graph-narrative', [AiWorkspaceController::class, 'graphNarrative'])
                ->middleware('permission:create');
        });

        // ---- AI & Intelligence console (ported from G2G /api/ai/*) ----------
        //
        // A separate prefix from `ai/*` above: those routes and their tables
        // (hpbrain_ai_providers, _prompt_templates, _evaluations, _quotas, …)
        // serve existing screens and are untouched. This console has its own
        // hpbrain_ai_* tables and G2G's {success, message, data, errors}
        // envelope.
        //
        // NO {tenantId} SEGMENT: the tenant comes from the token (EnsureTenantScope
        // sets it), never from the URL or the body.
        //
        // settings.manage on the whole group — admin + tenant_admin only, the
        // equivalent of G2G's profile:admin — so a route added here later is
        // born gated rather than open. Literal segments (`options`, `preview`,
        // `pending`, `models`) are registered before `{id}` routes, and ids are
        // constrained to a UUID shape.
        Route::prefix('ai-intelligence')->middleware('permission:settings.manage')->group(function () {
            $uuid = '[0-9a-fA-F\-]{36}';

            Route::get('capabilities', [AiIntelligenceCapabilityController::class, 'index']);
            Route::get('capabilities/{capability}', [AiIntelligenceCapabilityController::class, 'show'])
                ->where('capability', '[a-z0-9\-]+');

            Route::get('configuration/options', [AiIntelligenceConfigurationController::class, 'options']);
            Route::get('configuration', [AiIntelligenceConfigurationController::class, 'index']);
            Route::post('configuration', [AiIntelligenceConfigurationController::class, 'store']);
            Route::put('configuration/{id}', [AiIntelligenceConfigurationController::class, 'update'])->where('id', $uuid);
            Route::delete('configuration/{id}', [AiIntelligenceConfigurationController::class, 'destroy'])->where('id', $uuid);

            Route::get('configuration-models', [AiIntelligenceConfigurationController::class, 'models']);
            Route::post('configuration-models', [AiIntelligenceConfigurationController::class, 'storeModel']);
            Route::put('configuration-models/{id}', [AiIntelligenceConfigurationController::class, 'updateModel'])->where('id', $uuid);

            Route::get('templates/options', [AiIntelligenceTemplateController::class, 'options']);
            Route::post('templates/preview', [AiIntelligenceTemplateController::class, 'preview']);
            Route::get('templates', [AiIntelligenceTemplateController::class, 'index']);
            Route::post('templates', [AiIntelligenceTemplateController::class, 'store']);
            Route::get('templates/{id}', [AiIntelligenceTemplateController::class, 'show'])->where('id', $uuid);
            Route::put('templates/{id}', [AiIntelligenceTemplateController::class, 'update'])->where('id', $uuid);
            Route::delete('templates/{id}', [AiIntelligenceTemplateController::class, 'destroy'])->where('id', $uuid);

            Route::post('ask', [AiIntelligenceAskController::class, 'ask']);
            Route::get('grounding-context', [AiIntelligenceAskController::class, 'groundingContext']);
            Route::get('conversations', [AiIntelligenceAskController::class, 'conversations']);
            Route::get('conversations/{conversation}', [AiIntelligenceAskController::class, 'conversation'])
                ->where('conversation', $uuid);

            Route::get('recommendations/pending', [AiIntelligenceRecommendationController::class, 'pending']);
            Route::get('recommendations', [AiIntelligenceRecommendationController::class, 'index']);
            Route::get('recommendations/{recommendation}', [AiIntelligenceRecommendationController::class, 'show'])
                ->where('recommendation', $uuid);
            Route::post('recommendations/{recommendation}/approve', [AiIntelligenceRecommendationController::class, 'approve'])
                ->where('recommendation', $uuid)
                ->middleware('permission:decision.approve');
            Route::post('recommendations/{recommendation}/reject', [AiIntelligenceRecommendationController::class, 'reject'])
                ->where('recommendation', $uuid)
                ->middleware('permission:decision.approve');
            Route::post('recommendations/{recommendation}/defer', [AiIntelligenceRecommendationController::class, 'defer'])
                ->where('recommendation', $uuid)
                ->middleware('permission:decision.approve');

            Route::get('evaluations/options', [AiIntelligenceEvaluationController::class, 'options']);
            Route::get('evaluations', [AiIntelligenceEvaluationController::class, 'index']);
            Route::post('evaluations', [AiIntelligenceEvaluationController::class, 'store']);
            Route::get('evaluations/{evaluation}', [AiIntelligenceEvaluationController::class, 'show'])->where('evaluation', $uuid);
            Route::post('evaluations/{evaluation}/run', [AiIntelligenceEvaluationController::class, 'run'])->where('evaluation', $uuid);
            Route::delete('evaluations/{evaluation}', [AiIntelligenceEvaluationController::class, 'destroy'])->where('evaluation', $uuid);

            Route::get('usage/options', [AiIntelligenceUsageController::class, 'options']);
            Route::get('usage', [AiIntelligenceUsageController::class, 'summary']);
            Route::get('usage/events', [AiIntelligenceUsageController::class, 'events']);
            Route::post('usage/quota', [AiIntelligenceUsageController::class, 'saveQuota']);

            Route::get('policies/options', [AiIntelligencePolicyController::class, 'options']);
            Route::get('policies', [AiIntelligencePolicyController::class, 'index']);
            Route::post('policies', [AiIntelligencePolicyController::class, 'store']);
            Route::put('policies/{id}', [AiIntelligencePolicyController::class, 'update'])->where('id', $uuid);
            Route::delete('policies/{id}', [AiIntelligencePolicyController::class, 'destroy'])->where('id', $uuid);

            /*
            | One area's own AI Stack — the decentralised per-module screens (Usage & Cost,
            | Guardrails, Activity, Models, Templates → report, Knowledge Base check,
            | Automations). Ported from G2G routes/ai.php; {module} is an active
            | hpbrain_ai_modules key visible to the tenant (else 404).
            */
            $moduleKey = '[a-z0-9_\-]+';

            Route::get('modules/{module}/profile', [AiStackModuleController::class, 'profile'])->where('module', $moduleKey);
            Route::get('modules/{module}/usage', [AiStackModuleController::class, 'usage'])->where('module', $moduleKey);
            Route::get('modules/{module}/guardrails', [AiStackModuleController::class, 'guardrails'])->where('module', $moduleKey);
            Route::get('modules/{module}/activity', [AiStackModuleController::class, 'activity'])->where('module', $moduleKey);
            Route::post('modules/{module}/activity', [AiStackModuleController::class, 'recordActivity'])->where('module', $moduleKey);
            Route::get('modules/{module}/models', [AiStackModelController::class, 'index'])->where('module', $moduleKey);
            Route::put('modules/{module}/models', [AiStackModelController::class, 'update'])->where('module', $moduleKey);
            Route::delete('modules/{module}/models', [AiStackModelController::class, 'destroy'])->where('module', $moduleKey);
            Route::post('modules/{module}/models/credentials', [AiStackModelController::class, 'storeCredential'])->where('module', $moduleKey);
            Route::put('modules/{module}/models/credentials/{credential}', [AiStackModelController::class, 'updateCredential'])
                ->where(['module' => $moduleKey, 'credential' => $uuid]);

            Route::post('workspace/report', [AiStackReportController::class, 'build']);
            Route::get('reports/{id}', [AiStackReportController::class, 'show'])->where('id', $uuid);
            Route::put('reports/{id}', [AiStackReportController::class, 'update'])->where('id', $uuid);
            Route::post('reports/{id}/regenerate', [AiStackReportController::class, 'regenerate'])->where('id', $uuid);
            Route::post('data-sources/{name}/run', [AiStackReportController::class, 'runSource'])->where('name', '[a-z0-9_.\-]+');

            Route::get('tool-agents', [AiStackToolAgentController::class, 'index']);
            Route::post('tool-agents', [AiStackToolAgentController::class, 'store']);
            Route::patch('tool-agents/{id}', [AiStackToolAgentController::class, 'setStatus'])->where('id', $uuid);
            Route::post('tool-agents/{id}/run', [AiStackToolAgentController::class, 'run'])->where('id', $uuid);
            Route::get('tool-agent-runs', [AiStackToolAgentController::class, 'runs']);
        });

        // Intelligent Relationship Discovery & Graph Analytics Engine
        Route::prefix('graph/analytics')->group(function (): void {
            Route::get('discover', [GraphAnalyticsController::class, 'discover']);
            Route::get('centrality', [GraphAnalyticsController::class, 'centrality']);
            Route::post('temporal/snapshot', [GraphAnalyticsController::class, 'temporalSnapshot']);
            Route::post('recommendations/evaluate', [GraphAnalyticsController::class, 'evaluateRecommendation']);
            Route::post('validate/{product}', [GraphAnalyticsController::class, 'validateProduct']);
            // Read and propose stay at the group's `permission:read` floor —
            // viewing a quality dashboard or filing an inert, not-yet-acted-on
            // proposal is no more sensitive than any other read. Approve,
            // reject, apply and rollback are governance acts (same category as
            // DecisionController's decision.approve above) and must not share
            // a permission every authenticated caller already holds.
            Route::get('health/dashboard', [GraphHealthController::class, 'dashboard']);
            Route::post('health/proposals', [GraphHealthController::class, 'propose']);
            Route::post('health/proposals/{proposalId}/approve', [GraphHealthController::class, 'approve'])
                ->middleware('permission:decision.approve');
            Route::post('health/proposals/{proposalId}/reject', [GraphHealthController::class, 'reject'])
                ->middleware('permission:decision.approve');
            Route::post('health/proposals/{proposalId}/apply', [GraphHealthController::class, 'apply'])
                ->middleware('permission:decision.approve');
            Route::post('health/proposals/{proposalId}/rollback', [GraphHealthController::class, 'rollback'])
                ->middleware('permission:decision.approve');
        });

        // Findings (Graph Reasoning Engine) — EB's own SPA door into the SAME
        // GraphIntelligenceController methods the `jwt.cross_product` group
        // below exposes to K-12/G2G. Deliberately a DIFFERENT path
        // (`graph/{tenantId}/...`, this prefix's own namespace) rather than
        // reusing `graph-intelligence/{tenantId}/findings` — Laravel matches
        // the first-registered route for a given method+URI, so registering
        // the same path here, ahead of the `jwt.cross_product` group below,
        // would silently steal every cross-product call too and reject it
        // with the strict human-only `jwt` check (the exact failure mode
        // this file's own docblock warns about a few lines down). These are
        // plain reads (permission:read, the group floor) over the Finding
        // contract (VALIDATED_FACT/HYPOTHESIS/PREDICTION via
        // SufficiencyCheck) — no new controller code, just a second,
        // browser-reachable route onto the same methods.
        Route::post('graph/{tenantId}/findings',        [GraphIntelligenceController::class, 'findings']);
        Route::post('graph/{tenantId}/patterns',         [GraphIntelligenceController::class, 'patterns']);
        Route::post('graph/{tenantId}/root-cause',       [GraphIntelligenceController::class, 'rootCause']);
        Route::post('graph/{tenantId}/risk-indicators',  [GraphIntelligenceController::class, 'riskIndicators']);
    });

    // ---- Cross-product machine callers (Unified KG Phase 1) ---------------
    //
    // K-12 and G2G review this tenant's Enrichment Engine quarantine queue
    // from their own admin UIs, server-side (never the browser — the shared
    // secret must never reach a tab). `jwt.cross_product` accepts EITHER a
    // normal human access token OR a short-lived service JWT minted by the
    // calling product; either way it sets the exact same `auth.*`
    // attributes the main `jwt` middleware does, so `tenant` and
    // `permission:*` below enforce identically regardless of which kind of
    // caller this is. Deliberately its own group (not nested inside the
    // `jwt`-gated group above, which would run the strict human-only `jwt`
    // check first and reject every service call before this middleware
    // ever got a chance to accept it) but INSIDE this `v1` prefix group —
    // every client (lms_k12's and g2gv0's graphEnrichmentClient.ts, this
    // middleware's own docblock) calls `/api/v1/graph/...`; this group had
    // drifted outside the `v1` prefix (registered at bare `/api/graph/...`)
    // since it was first added, undetected because nothing had exercised it
    // against a real HTTP call end-to-end yet — found and fixed while
    // adding the ingest routes below, which share this same group.
    Route::middleware(['jwt.cross_product', 'tenant', 'permission:read'])->group(function (): void {
        Route::get('graph/{tenantId}/quarantine', [GraphQuarantineController::class, 'index']);
        Route::get('graph/{tenantId}/quarantine/{id}', [GraphQuarantineController::class, 'show']);
        Route::post('graph/{tenantId}/quarantine/{id}/approve', [GraphQuarantineController::class, 'approve'])
            ->middleware('permission:update');
        Route::post('graph/{tenantId}/quarantine/{id}/reject', [GraphQuarantineController::class, 'reject'])
            ->middleware('permission:update');

        // Self-Evolving KG — the ingestion half of this bridge. K-12/G2G
        // push a single document/connector payload per call from a
        // scheduled artisan command (never a browser); `permission:update`
        // is reused rather than granting Role::SERVICE a new CREATE
        // permission, same reasoning as approve/reject above.
        // GraphIngestController itself re-checks that the body's declared
        // source_product matches who actually authenticated.
        Route::post('graph/{tenantId}/ingest/document', [GraphIngestController::class, 'document'])
            ->middleware('permission:update');
        Route::post('graph/{tenantId}/ingest/connector', [GraphIngestController::class, 'connector'])
            ->middleware('permission:update');
        Route::post('graph/{tenantId}/ingest/activity', [GraphIngestController::class, 'activity'])
            ->middleware('permission:update');
        // Self-Evolving KG relationship-ingest — same reasoning as
        // ingest/document above, plus the human review surface (approve/
        // reject/rollback) a real reviewer token — not a service token —
        // uses, same split as quarantine/{id}/approve above.
        Route::post('graph/{tenantId}/ingest/relationship', [GraphIngestController::class, 'relationship'])
            ->middleware('permission:update');
        Route::get('graph/{tenantId}/relationship-recommendations', [RelationshipRecommendationController::class, 'index']);
        Route::get('graph/{tenantId}/relationship-recommendations/{id}', [RelationshipRecommendationController::class, 'show']);
        Route::post('graph/{tenantId}/relationship-recommendations/{id}/approve', [RelationshipRecommendationController::class, 'approve'])
            ->middleware('permission:update');
        Route::post('graph/{tenantId}/relationship-recommendations/{id}/reject', [RelationshipRecommendationController::class, 'reject'])
            ->middleware('permission:update');
        Route::post('graph/{tenantId}/relationship-recommendations/{id}/rollback', [RelationshipRecommendationController::class, 'rollback'])
            ->middleware('permission:update');
    });

    // ---- Universal Graph Intelligence API (EB slice) -----------------------
    //
    // One contract, 5 capabilities (graph.search, graph.traverse,
    // entity.resolve, evidence.retrieve, recommend), each a thin wrapper over
    // an EXISTING engine (GraphQueryPort, the Enrichment Engine's
    // EntityResolver/ConfidenceScorer, EvidenceRepository, RecommendVerb) — no
    // new graph logic lives in GraphIntelligenceController itself. K-12's and
    // G2G's own MCP tools call these routes directly over the SAME
    // `jwt.cross_product` mechanism the quarantine/ingest bridge above
    // already authenticates with. A separate group, not nested inside the
    // one above: this slice must not be affected by, or affect, changes to
    // quarantine/ingest, and it must never touch the `graph/{tenantId}/*` GET
    // routes above (EB's own SPA, bare-JSON ADR-007 contract) or the
    // quarantine/ingest group itself. EB stays REST-only for this feature —
    // no MCP server lives in this repo.
    Route::middleware(['jwt.cross_product', 'tenant', 'permission:read'])->group(function (): void {
        Route::post('graph-intelligence/{tenantId}/search',           [GraphIntelligenceController::class, 'search']);
        Route::post('graph-intelligence/{tenantId}/traverse',         [GraphIntelligenceController::class, 'traverse']);
        Route::post('graph-intelligence/{tenantId}/entities/resolve', [GraphIntelligenceController::class, 'resolveEntity'])
            ->middleware('permission:update');
        Route::post('graph-intelligence/{tenantId}/evidence',         [GraphIntelligenceController::class, 'evidence']);
        // Matches ReasoningEngineController::recommend()'s own route gate
        // exactly (permission:create, because it writes hpbrain_recommendations
        // and spends money calling the AI gateway) — wrapping it through a
        // lighter permission would bypass that intentional gate. NOTE:
        // Role::SERVICE (every K-12/G2G cross-product service-JWT caller)
        // grants read+update only, never create (see Role::permissions()), so
        // this endpoint is unreachable over a bare service JWT today — only a
        // caller whose token resolves to a role that itself grants `create`
        // (e.g. a human access token with role manager/admin, which
        // `jwt.cross_product` also accepts) can reach it. That is this route's
        // existing, intentional behaviour carried over unchanged, not something
        // introduced here.
        Route::post('graph-intelligence/{tenantId}/recommend',        [GraphIntelligenceController::class, 'recommend'])
            ->middleware('permission:create');
        // graph.reason — the 6th capability, K-12-only until now. Read-only
        // (permission:read, same as search/traverse/evidence above): it wraps
        // EntityIntelligenceComposer/OrganizationScorecard, which write nothing.
        Route::post('graph-intelligence/{tenantId}/reason',           [GraphIntelligenceController::class, 'reason']);
        // findings.retrieve — the Finding contract (VALIDATED_FACT/HYPOTHESIS/
        // PREDICTION classification via SufficiencyCheck). Read-only, same gate
        // as search/traverse/evidence/reason above.
        Route::post('graph-intelligence/{tenantId}/findings',         [GraphIntelligenceController::class, 'findings']);
        // B2 presets — same gate, same composer, different source filter.
        Route::post('graph-intelligence/{tenantId}/patterns',         [GraphIntelligenceController::class, 'patterns']);
        Route::post('graph-intelligence/{tenantId}/root-cause',       [GraphIntelligenceController::class, 'rootCause']);
        Route::post('graph-intelligence/{tenantId}/risk-indicators',  [GraphIntelligenceController::class, 'riskIndicators']);
    });
});
