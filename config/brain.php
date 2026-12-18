<?php

declare(strict_types=1);

/**
 * HP Enterprise Brain — product constants.
 *
 * These are not tuning knobs. Each one encodes a rule stated in the Product
 * Bible or the Architecture Invariants, and changing one changes the
 * product's behaviour, not just its configuration.
 */
return [

    /*
     | Reasoning confidence (Product Bible — "confidence is computed, never
     | asserted"). A lone signal with no corroborating evidence is a weak
     | hypothesis, not a claim. Each piece of evidence adds up to 0.15,
     | weighted by that evidence's own confidence AND its freshness — stale
     | evidence corroborates less even at high stated confidence. The cap is
     | below 1.0 because reasoning is never fully certain; that is what
     | Outcome capture is for.
     */
    'reasoning' => [
        'base_confidence'      => 0.30,
        'evidence_weight'      => 0.15,
        'confidence_ceiling'   => 0.95,
        'low_confidence_floor' => 0.40,
    ],

    /*
     | Evidence freshness: exponential half-life decay, NOT day-banding.
     | Evidence does not expire, it attenuates — freshness = 0.5^(ageDays/H).
     | At H days old a piece of evidence corroborates exactly half as
     | strongly as when it was observed. Ported verbatim from
     | FRESHNESS_HALF_LIFE_DAYS in evidence.service.ts.
     */
    'evidence' => [
        'freshness_half_life_days' => 90,
    ],

    /*
     | KASBA. Five dimensions, assessed 0-5. An unassessed dimension is null
     | and must never be defaulted to zero — "a fact the system hasn't
     | verified is null, never defaulted to 0" (Product Bible, Principles).
     |
     | FALLBACK ONLY since Phase 4. The authoritative assessment model is
     | hpbrain_industry_templates.assessment_model, resolved per tenant by
     | AssessmentModelResolver. These five apply when a tenant's industry has
     | not declared one, which keeps every existing tenant where it was.
     |
     | KASBA models HUMAN capability. It is the right vocabulary for a nurse
     | and the wrong one for a dialysis machine, whose dimensions are closer
     | to Availability / Performance / Quality / Compliance. Scoring an
     | asset's "attitude" produces a number that looks meaningful and is not.
     */
    'kasba' => [
        'dimensions' => ['knowledge', 'ability', 'skill', 'behaviour', 'attitude'],
        'max_level'  => 5,
    ],

    /*
     | The eight root-cause families a hypothesis is classified against.
     | Source of truth: contracts/taxonomy/root-cause.schema.yaml, which in
     | turn quotes the Product Bible's Diagnostic Intelligence section.
     */
    'root_cause_families' => [
        'Capability', 'Capacity', 'Process', 'Information',
        'Motivation', 'Coordination', 'External', 'Policy',
    ],

    /*
     | Case lifecycle. A case may return to investigating when a hypothesis
     | is rejected and a new one is needed; it may only resolve with a
     | confirmed hypothesis attached.
     */
    'case_transitions' => [
        'open'         => ['investigating'],
        'investigating'=> ['hypothesized'],
        'hypothesized' => ['investigating', 'resolved'],
        'resolved'     => ['closed'],
        'closed'       => [],
    ],

    /*
     | AI (ADR-004). The provider is selected by NAME here and resolved to a
     | driver in AiServiceProvider; business logic never names a vendor.
     |
     | Default is '' — no provider. That is not a placeholder waiting to be
     | filled in: with no provider the reasoning verbs return UNDETERMINED
     | naming the gap, which is the honest answer and the one the golden
     | intelligence-flow test asserts. A missing key must degrade to "I don't
     | know", never to a 500 and never to invented text.
     |
     | The API key is read from the environment HERE, in config, so that
     | `php artisan config:cache` captures it. A provider that called env()
     | at request time would work locally and return null in production.
     | It is never committed: .env.example carries an empty value.
     */
    'ai' => [
        'provider' => env('AI_PROVIDER', ''),
        'model'    => env('AI_MODEL', 'claude-sonnet-5'),

        'anthropic' => [
            'api_key' => env('ANTHROPIC_API_KEY', ''),
            'timeout' => (int) env('AI_TIMEOUT_SECONDS', 30),
        ],
        'gemini' => [
            'api_key' => env('GEMINI_API_KEY', ''),
            'timeout' => (int) env('GEMINI_TIMEOUT_SECONDS', 30),

            // RAG v1 (Phase 6.1). Embeddings always go to Gemini via
            // GeminiProvider::fromConfig(), independent of which provider
            // `ai.provider` picks for chat completions — see that method's
            // own docblock. Bumping this requires bumping
            // App\Domain\Ai\Embeddings::CURRENT_MODEL too, or retrieval and
            // ingestion disagree about what "current" means.
            'embedding_model' => env('GEMINI_EMBEDDING_MODEL', 'text-embedding-004'),
        ],
        'deepseek' => [
            'api_key' => env('DEEPSEEK_API_KEY', ''),
            'timeout' => (int) env('DEEPSEEK_TIMEOUT_SECONDS', 30),
        ],

        /*
         | USD per MILLION tokens. Used only to estimate
         | hpbrain_ai_executions.estimated_cost_usd — a model absent from this
         | map records a NULL cost rather than zero, because "not priced" and
         | "free" are different claims.
         */
        'pricing' => [
            'claude-opus-5'   => ['input' => 15.00, 'output' => 75.00],
            'claude-sonnet-5' => ['input' => 3.00,  'output' => 15.00],
            'claude-haiku-4-5-20251001' => ['input' => 1.00, 'output' => 5.00],

            /*
             | deepseek-v4-flash, the model this installation actually runs
             | RECOMMEND on. Rates read from DeepSeek's own published table
             | (api-docs.deepseek.com/quick_start/pricing) on 2026-08-13.
             |
             | THE INPUT RATE IS THE CACHE-MISS ONE, DELIBERATELY. DeepSeek bills
             | cached input an order of magnitude cheaper ($0.014), and nothing
             | in AiResponse tells us which tokens hit the cache. Estimating at
             | the miss rate can only ever OVERSTATE spend; using the hit rate
             | would understate it, and a governance figure that reads low is
             | the more dangerous of the two errors.
             |
             | DeepSeek's page carries a notice that overall pricing will rise
             | "in the near future, with a significant increase expected", so
             | this pair is a snapshot with a date on it, not a constant.
             */
            'deepseek-v4-flash' => ['input' => 0.14, 'output' => 0.28],
        ],
    ],

    /*
     | WHERE THE SOURCE TABLES ARE DECLARED — hpbrain_entity_mappings, not here.
     |
     | This key used to hold a fixed map of the institute ERP's tables. It had no
     | readers, and since Phase 2 it would have been a second and stale answer to
     | a question the vocabulary layer now owns: every table and column the Brain
     | reads is resolved per tenant through EntityResolver. Two descriptions of
     | where Person lives is one too many, and the wrong one is the one someone
     | eventually edits.
     |
     | To point a tenant at different tables, write mapping rows — see
     | database/seeders/EntityMappingSeeder.php for the institute ERP's set.
     |
     | The Brain still does not OWN any of it. Everything it reasons WITH lives
     | in hpbrain_* tables; everything it reasons ABOUT is read from the source.
     */

    /*
     | Thresholds for signal rules over IMPORTED operational data
     | (App\Domain\Signals\OperationalSignalRules).
     |
     | Like everything else in this file these are product decisions, not tuning
     | knobs — each states what the business considers acceptable, and changing
     | one changes which conditions the Brain calls a problem. They are here
     | rather than inline so a deployment can hold a different service target
     | without a code change.
     |
     | Every default below was set against the real FY2025-26 distribution, so
     | that each rule fires on a genuine outlier rather than on ordinary
     | operation. A threshold that fires on everything trains people to ignore
     | the screen.
     */
    /*
     * Universal SQL Database Connector.
     *
     * SECURE BY DEFAULT: private/loopback/link-local/metadata destinations are
     * refused. A customer database on a private network is reached through
     * `allowed_cidrs` / `allowed_hosts` (operator-controlled, env-driven), never
     * through a request field. See docs/DATABASE-CONNECTOR.md.
     */
    // Google Drive connector. Inert until an OAuth client (Web application type)
    // is supplied — entered by an admin in the app (stored encrypted, per
    // organization), or, optionally, set here for the whole server.
    // The connector asks for READ-ONLY Drive access and nothing else.
    'google_drive' => [
        'client_id'       => env('GOOGLE_DRIVE_CLIENT_ID'),
        'client_secret'   => env('GOOGLE_DRIVE_CLIENT_SECRET'),
        // Optional override. Normally empty: the address the browser used to reach
        // this API is used, and the Drive screen shows it to be registered in Google.
        'redirect_uri'    => env('GOOGLE_DRIVE_REDIRECT_URI'),
        // Where the browser lands after Google sends the user back.
        'frontend_url'    => env('GOOGLE_DRIVE_FRONTEND_URL', env('CORS_ORIGIN', 'http://localhost:5173')),
        'scope'           => 'https://www.googleapis.com/auth/drive.readonly',
        'max_files'       => 2000,
        'max_folder_depth' => 3,
        'text_excerpt_chars' => 4000,
        'state_ttl_seconds' => 600,
    ],

    // Microsoft 365 connectors (SharePoint files, Outlook mail + calendar) via
    // Microsoft Graph, delegated READ-ONLY permissions. The Entra ID app
    // (client id / secret / directory) is normally entered in the app per
    // organization and stored encrypted; the values here are an optional
    // server-wide fallback and are blank by default.
    'microsoft' => [
        'client_id'       => env('MICROSOFT_CLIENT_ID'),
        'client_secret'   => env('MICROSOFT_CLIENT_SECRET'),
        // GUID, domain name, or common|organizations|consumers.
        'directory'       => env('MICROSOFT_DIRECTORY', 'organizations'),
        // Optional override; normally empty and url('/api/v1/microsoft/callback') is used.
        'redirect_uri'    => env('MICROSOFT_REDIRECT_URI'),
        'frontend_url'    => env('MICROSOFT_FRONTEND_URL', env('CORS_ORIGIN', 'http://localhost:5173')),
        // Incremental, read-only scopes: each service asks only for its own.
        'scopes' => [
            'sharepoint' => 'offline_access User.Read Sites.Read.All Files.Read.All',
            'outlook'    => 'offline_access User.Read Mail.Read Calendars.Read',
            // OneDrive/Teams block (added later): ChannelMessage.Read.All needs ADMIN CONSENT.
            'onedrive'   => 'offline_access User.Read Files.Read.All',
            'teams'      => 'offline_access User.Read Team.ReadBasic.All Channel.ReadBasic.All ChannelMessage.Read.All',
        ],
        'max_files'          => 2000,
        'max_messages'       => 2000,
        'max_events'         => 1000,
        'max_thread_fetches' => 100,   // Teams: replies are fetched for at most this many changed threads per sync
        'text_excerpt_chars' => 4000,
        'state_ttl_seconds'  => 600,
    ],

    // Gmail + Google Calendar connectors (read-only). They reuse the organization's Google app keys
    // (hpbrain_drive_settings, else brain.google_drive.*), so only the redirect URI below must
    // additionally be registered in that Google app.
    'google_workspace' => [
        'redirect_uri'    => env('GOOGLE_WORKSPACE_REDIRECT_URI'),   // normally empty: url('/api/v1/google-workspace/callback')
        'frontend_url'    => env('GOOGLE_WORKSPACE_FRONTEND_URL', env('CORS_ORIGIN', 'http://localhost:5173')),
        'scopes' => [
            'gmail'    => 'https://www.googleapis.com/auth/gmail.readonly',
            'calendar' => 'https://www.googleapis.com/auth/calendar.readonly',
        ],
        'max_messages'       => 2000,
        'max_events'         => 1000,
        'text_excerpt_chars' => 4000,
        'state_ttl_seconds'  => 600,
    ],

    // Slack connector (PUBLIC channels -> messages) via the Slack Web API, bot token, read-only scopes.
    // The Slack app's client id / secret are entered in the app per organization and stored encrypted;
    // nothing here is a secret. Add users:read to the Slack app AND to scopes to resolve author names.
    'slack' => [
        'scopes'             => env('SLACK_SCOPES', 'channels:read,channels:history'),
        // Optional override; normally empty and url('/api/v1/slack/callback') is used.
        'redirect_uri'       => env('SLACK_REDIRECT_URI'),
        'frontend_url'       => env('SLACK_FRONTEND_URL', env('CORS_ORIGIN', 'http://localhost:5173')),
        'max_messages'       => 5000,
        'max_threads'        => 100,
        'max_user_lookups'   => 200,
        // Each sync re-reads this many seconds before the saved cursor so recent edits are re-upserted.
        'edit_window_seconds' => 86400,
        'text_excerpt_chars' => 4000,
        'state_ttl_seconds'  => 600,
    ],

    'db_connector' => [
        // Native drivers the connector may use. A driver is only OFFERED when its
        // PDO extension is also loaded on this server.
        'drivers'            => ['mysql', 'mariadb', 'pgsql', 'sqlsrv', 'sqlite'],
        // Operator allowlists for private-network customer databases.
        'allowed_cidrs'      => array_values(array_filter(array_map('trim', explode(',', (string) env('DB_CONNECTOR_ALLOWED_CIDRS', ''))))),
        'allowed_hosts'      => array_values(array_filter(array_map('trim', explode(',', (string) env('DB_CONNECTOR_ALLOWED_HOSTS', ''))))),
        'allow_loopback'     => (bool) env('DB_CONNECTOR_ALLOW_LOOPBACK', false),
        'pin_resolved_ip'    => true,
        'blocked_ports'      => [22, 23, 25, 53, 80, 110, 111, 135, 139, 143, 445, 465, 587, 993, 995],
        // SQLite is a LOCAL FILE, so it is a file-read primitive. Disabled unless
        // the operator names a directory; only files inside it may be opened.
        'sqlite_base_path'   => env('DB_CONNECTOR_SQLITE_PATH'),
        'connect_timeout'    => 8,
        'query_timeout_ms'   => 15000,
        'discovery_max_tables'  => 2000,
        'discovery_max_columns' => 500,
        'org_discovery_limit'   => 100,
        'preview_sample_rows'   => 5,
        'page_size'             => 1000,
        'max_rows_per_table'    => 200000,
        'sync_interval_minutes' => 60,
    ],

    // --- REST API connector + inbound webhook (read-only GET; host guard is the SQL connector's NetworkGuard) ---
    'rest_connector' => [
        'timeout_seconds'      => 15,
        'max_response_bytes'   => 5 * 1024 * 1024,
        'max_pages'            => 50,
        'max_records_per_sync' => 10000,
        'max_field_map'        => 40,
        'value_max_chars'      => 4000,
        'webhook_max_bytes'    => 1024 * 1024,
        'webhook_max_records'  => 1000,
        'webhook_skew_seconds' => 300,
    ],

    // --- Storage connectors: Amazon S3 ('s3') and Local File System ('localfs') ---
    'storage' => [
        'max_objects'        => 2000,
        'max_file_bytes'     => 2 * 1024 * 1024,
        'max_list_bytes'     => 5 * 1024 * 1024,
        'text_excerpt_chars' => 4000,
        'timeout_seconds'    => 15,
    ],

    'local_fs' => [
        // Admin allow-list of root directories. Never accept arbitrary paths from requests.
        'roots'     => [storage_path('app/connectors/local')],
        'max_files' => 2000,
    ],

    // Notion (internal integration token), Confluence Cloud & Jira Cloud (shared Atlassian OAuth 2.0 3LO).
    'atlassian_notion' => [
        'notion' => [
            'max_pages'          => 500,
            'text_excerpt_chars' => 4000,
        ],
        'atlassian' => [
            'redirect_uri'      => env('ATLASSIAN_REDIRECT_URI'),
            'frontend_url'      => env('ATLASSIAN_FRONTEND_URL', env('CORS_ORIGIN', 'http://localhost:5173')),
            'state_ttl_seconds' => 600,
            'scopes' => [
                'confluence' => 'read:confluence-content.all read:confluence-space.summary offline_access',
                'jira'       => 'read:jira-work read:jira-user offline_access',
            ],
        ],
        'confluence' => [
            'max_pages'          => 1000,
            'text_excerpt_chars' => 4000,
        ],
        'jira' => [
            'max_issues'                => 1000,
            'description_excerpt_chars' => 2000,
            'comments_excerpt_chars'    => 2000,
        ],
    ],

    // CRM Connectors (Salesforce, HubSpot, Zoho CRM)
    'crm' => [
        'redirect_uri'           => env('CRM_REDIRECT_URI'),
        'frontend_url'           => env('CRM_FRONTEND_URL', env('CORS_ORIGIN', 'http://localhost:5173')),
        'salesforce_api_version' => 'v60.0',
        'max_records_per_sync'   => 10000,
        'max_pages_per_object'   => 50,
        'text_excerpt_chars'     => 2000,
        'state_ttl_seconds'      => 600,
    ],

    // Enterprise Systems (SAP OData, Odoo, ServiceNow)
    'enterprise_systems' => [
        'allow_custom_servicenow_hosts' => env('SERVICENOW_ALLOW_CUSTOM_HOSTS', false),
        'timeout_seconds'               => (int) env('ESYS_TIMEOUT_SECONDS', 15),
        'max_response_bytes'            => (int) env('ESYS_MAX_RESPONSE_BYTES', 5242880),
        'max_pages'                     => (int) env('ESYS_MAX_PAGES', 50),
        'max_records_per_sync'          => (int) env('ESYS_MAX_RECORDS_PER_SYNC', 10000),
        'page_size'                     => (int) env('ESYS_PAGE_SIZE', 200),
    ],

    // HR & Identity Connectors (Workday, Darwinbox, Okta, Microsoft Entra ID)
    'hr_identity' => [
        'timeout_seconds'      => 15,
        'max_response_bytes'   => 5 * 1024 * 1024,
        'max_pages'            => 50,
        'max_records_per_sync' => 10000,
        'state_ttl_seconds'    => 600,
        'entra_redirect_uri'   => env('HR_ENTRA_REDIRECT_URI'),
        'frontend_url'         => env('HR_FRONTEND_URL', env('CORS_ORIGIN', 'http://localhost:5173')),
    ],

    // Analytics Connectors (Snowflake, Google BigQuery, Power BI, Tableau)
    'analytics' => [
        'frontend_url'                => env('ANALYTICS_FRONTEND_URL', env('CORS_ORIGIN', 'http://localhost:5173')),
        'state_ttl_seconds'           => 600,
        'max_response_bytes'          => 5 * 1024 * 1024,
        'snowflake_timeout_seconds'   => 30,
        'snowflake_max_rows'          => 10000,
        'bigquery_max_bytes'          => 1073741824,
        'bigquery_max_rows'           => 10000,
        'bigquery_timeout_ms'         => 30000,
        'powerbi_redirect_uri'        => env('POWERBI_REDIRECT_URI'),
        'powerbi_max_workspaces'      => 20,
        'powerbi_max_refresh_lookups' => 50,
        'tableau_api_version'         => '3.22',
        'tableau_max_pages'           => 20,
    ],

    // Catalog, Lineage & GitHub connectors (Atlan, OpenMetadata, dbt Cloud, OpenLineage, GitHub)
    'clg_connectors' => [
        'timeout_seconds'      => 15,
        'max_response_bytes'   => 5 * 1024 * 1024,
        'max_pages'            => 50,
        'max_records_per_sync' => 10000,
        'max_repos'            => 20,
        'excerpt_chars'        => 4000,
        'webhook_max_bytes'    => 1024 * 1024,
        'webhook_skew_seconds' => 300,
    ],

    // External Intelligence Connectors (Google Search, Google News, World Bank, data.gov.in, MCA, RBI, SEBI)
    'external_intel' => [
        'timeout_seconds'    => 15,
        'max_response_bytes' => 5 * 1024 * 1024,
        'max_items_per_sync' => 200,
        'max_topics'         => 20,
        'summary_max_chars'  => 1500,
        'gsearch_daily_cap'  => (int) env('GSEARCH_DAILY_CAP', 100),
        'rbi_feeds' => [
            'press_releases' => ['label' => 'RBI Press Releases', 'url' => 'https://www.rbi.org.in/pressreleases_rss.xml'],
            'notifications'  => ['label' => 'RBI Notifications & Circulars', 'url' => 'https://www.rbi.org.in/notifications_rss.xml'],
            'speeches'       => ['label' => 'RBI Speeches', 'url' => 'https://www.rbi.org.in/speeches_rss.xml'],
            'publications'   => ['label' => 'RBI Publications', 'url' => 'https://www.rbi.org.in/publications_rss.xml'],
        ],
        'sebi_feeds' => [
            'all'            => ['label' => 'SEBI All Updates', 'url' => 'https://www.sebi.gov.in/sebirss.xml'],
            'press_releases' => ['label' => 'SEBI Press Releases', 'url' => 'https://www.sebi.gov.in/sebirss.xml?dept=press'],
            'circulars'      => ['label' => 'SEBI Circulars', 'url' => 'https://www.sebi.gov.in/sebirss.xml?dept=circulars'],
        ],
    ],

    'operational_signals' => [
        // Complaints: hours before a resolution counts as a breach, and the
        // minimum number of breaches worth raising a signal about.
        'complaint_sla_hours'         => 24,
        'complaint_sla_minimum'       => 25,

        // Share of closed complaints with no root cause recorded before the
        // gap is reportable. A quarter is generous; the observed figure is 68%.
        'root_cause_blank_share'      => 0.25,

        // A subscriber complaining this many times in one month is one
        // unresolved fault, not several incidents.
        'repeat_complaint_threshold'  => 4,
        'repeat_complaint_minimum'    => 5,

        // How many times an even split a single zone must carry before its
        // concentration is treated as a network hotspot.
        'zone_concentration_multiple' => 4.0,

        // Provisioning: days pending before a job order is stalled.
        'work_order_pending_days'     => 15,
        'work_order_minimum'          => 5,

        // Share of job orders cancelled before connection.
        'cancellation_share'          => 0.04,

        // Share of offered help-desk calls dropped rather than answered.
        'call_drop_rate'              => 0.20,

        // Academic: minimum students in a (standard, subject) cohort before it
        // is compared to the school average, and the point gap below that
        // average before the cohort is reportable.
        'academic_cohort_minimum'     => 5,
        'academic_cohort_gap_points'  => 15.0,

        // Attendance: minimum recorded months before a student's attendance
        // rate is trusted, the percentage below which it counts as chronic,
        // and the minimum number of students affected before it is reportable.
        'attendance_minimum_months'   => 3,
        'attendance_chronic_pct'      => 75.0,
        'attendance_chronic_minimum'  => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Universal Platform Foundation (Prompt 3.1)
    |--------------------------------------------------------------------------
    |
    | Industry codes, default terminology, feature flag keys, module keys,
    | navigation structure, default dashboard layouts, and default themes.
    |
    */
    'universal' => [
        'industries' => [
            'healthcare', 'k12_education', 'higher_education', 'corporate',
            'manufacturing', 'retail', 'government', 'bfsi', 'ngo', 'technology',
        ],

        'default_terminology' => [
            'Person'            => 'Employee',
            'OrganizationUnit'   => 'Department',
            'Role'               => 'Role',
            'Skill'              => 'Skill',
            'Competency'         => 'Competency',
            'Capability'         => 'Capability',
        ],

        'feature_flags' => [
            'ai_workspace',
            'graph_explorer',
            'advanced_analytics',
            'beta_features',
        ],

        'modules' => [
            'intelligence', 'capabilities', 'decisions', 'analytics',
            'ai_workspace', 'graph_explorer', 'learning', 'policies',
            'risks', 'notifications',
        ],

        'navigation' => [
            'dashboard',
            'intelligence',
            'capabilities',
            'decisions',
            'analytics',
            'settings',
        ],

        'default_dashboard_layouts' => [
            'default' => [
                'layout_type'  => 'grid',
                'grid_columns' => 12,
                'grid_rows'    => 12,
                'widgets'      => [],
            ],
        ],

        'default_themes' => [
            'light',
            'dark',
        ],
    ],
];
