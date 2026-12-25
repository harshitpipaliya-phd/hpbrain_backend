<?php

declare(strict_types=1);

namespace App\Domain\Navigation;

/**
 * The sidebar's menu/submenu content, as a single static definition.
 *
 * This is the backfill of what used to live in two places in the frontend —
 * hp-enterprise-brain's shell/viewMeta.ts (sections, labels, icons, order) and
 * shell/roleAccess.ts (which role sees which view) — transcribed verbatim, not
 * redesigned. Every item key below is a React `View` value; renaming one here
 * without renaming it there breaks navigation for whichever role lost it.
 *
 * WHY A FIXED INDUSTRY CODE. The sidebar does not vary by organization or
 * industry today, so every row is written under INDUSTRY_CODE regardless of a
 * tenant's actual industry. That is a fact about the current product, not a
 * schema limitation — hpbrain_navigation_items already supports per-industry
 * rows if that becomes a real requirement later.
 *
 * WHY 'admin' HAS ITS OWN EXPLICIT ROW SET rather than a "sees everything"
 * special case in the query layer: a role's visible menu is meant to be a data
 * fact, editable without reading code. A hidden bypass for one specific role
 * string would be exactly the kind of undocumented behaviour this migration
 * exists to remove.
 */
final class NavigationDefaults
{
    public const INDUSTRY_CODE = 'standard';

    /** @return array<int, array{key: string, label: string, collapsible: bool}> */
    public static function sections(): array
    {
        return [
            ['key' => 'overview', 'label' => 'Overview', 'collapsible' => false],
            ['key' => 'foundation', 'label' => 'Foundation', 'collapsible' => false],
            ['key' => 'intelligence-loop', 'label' => 'Intelligence Loop', 'collapsible' => true],
            ['key' => 'analytics', 'label' => 'Analytics', 'collapsible' => true],
            ['key' => 'knowledge', 'label' => 'Knowledge', 'collapsible' => true],
            ['key' => 'automation', 'label' => 'Automation', 'collapsible' => true],
            ['key' => 'platform-services', 'label' => 'Platform Services', 'collapsible' => true],
            ['key' => 'account', 'label' => 'Account', 'collapsible' => false],
        ];
    }

    /**
     * Every visible nav item, in sidebar order. `key` is the frontend `View`
     * value; `section` must match a key from sections() above. `description`
     * is the only field of these that renders outside the sidebar itself —
     * Platform Services' page header shows it as the screen's sub-heading.
     *
     * @return array<int, array{key: string, label: string, icon: string, section: string, description: string}>
     */
    public static function items(): array
    {
        return [
            ['key' => 'home', 'label' => 'Organization', 'icon' => 'CircleGauge', 'section' => 'overview', 'description' => 'What this organization contains, and how far its data has travelled through the loop.'],

            ['key' => 'departments', 'label' => 'Departments', 'icon' => 'FolderTree', 'section' => 'foundation', 'description' => 'How the organization is structured, and who leads each unit.'],
            ['key' => 'people', 'label' => 'People', 'icon' => 'Users', 'section' => 'foundation', 'description' => 'Everyone recorded in this organization, and whose record is incomplete.'],
            ['key' => 'capabilities', 'label' => 'School Capabilities', 'icon' => 'Target', 'section' => 'foundation', 'description' => 'What people need to be able to do, and who is assigned to each.'],
            ['key' => 'coverage', 'label' => 'Data Coverage', 'icon' => 'ShieldCheck', 'section' => 'foundation', 'description' => 'How far this organization’s data has travelled through the Brain, stage by stage.'],
            ['key' => 'ingestion', 'label' => 'Ingestion', 'icon' => 'Upload', 'section' => 'foundation', 'description' => 'Bring this organization’s data in from a file.'],

            ['key' => 'signals', 'label' => 'Signals', 'icon' => 'Radio', 'section' => 'intelligence-loop', 'description' => 'What the data has flagged, and who it concerns.'],
            ['key' => 'evidence', 'label' => 'Evidence', 'icon' => 'FileSearch', 'section' => 'intelligence-loop', 'description' => 'What supports each signal, and how firmly it is held.'],
            ['key' => 'deliberation', 'label' => 'Deliberation', 'icon' => 'Scale', 'section' => 'intelligence-loop', 'description' => 'Open investigations and the decisions waiting on them.'],
            ['key' => 'workspace', 'label' => 'Intelligence Workspace', 'icon' => 'Brain', 'section' => 'intelligence-loop', 'description' => 'What this organization currently knows about itself.'],
            ['key' => 'graphreason', 'label' => 'Graph Reasoning', 'icon' => 'Lightbulb', 'section' => 'intelligence-loop', 'description' => 'Live root-cause, gap and risk findings for this organization, a department or a person — read-only and unreviewed.'],
            ['key' => 'findings', 'label' => 'Findings', 'icon' => 'ClipboardCheck', 'section' => 'intelligence-loop', 'description' => 'Every finding classified as a validated fact, a hypothesis or a prediction, each with its own evidence and limitations.'],
            ['key' => 'executions', 'label' => 'Execution Center', 'icon' => 'Workflow', 'section' => 'intelligence-loop', 'description' => 'What has been done about approved decisions, and the result.'],

            ['key' => 'executive', 'label' => 'Executive Dashboard', 'icon' => 'Gauge', 'section' => 'analytics', 'description' => 'School health at a glance.'],
            ['key' => 'analytics', 'label' => 'Decision Analytics', 'icon' => 'ChartNoAxesColumn', 'section' => 'analytics', 'description' => 'How decisions are performing over time.'],
            ['key' => 'decisionintel', 'label' => 'Decision Intelligence', 'icon' => 'TrendingUp', 'section' => 'analytics', 'description' => 'Patterns across decisions, risks and outcomes.'],
            ['key' => 'mentalmodels', 'label' => 'Organizational Knowledge', 'icon' => 'Notebook', 'section' => 'analytics', 'description' => 'The mental models the organization reasons with.'],

            ['key' => 'graph', 'label' => 'Graph Explorer', 'icon' => 'Network', 'section' => 'knowledge', 'description' => 'Entities and the relationships between them.'],
            ['key' => 'kasbaexplorer', 'label' => 'KASBA Explorer', 'icon' => 'Layers', 'section' => 'knowledge', 'description' => 'Knowledge, ability, skill, behaviour and attitude.'],
            ['key' => 'enrichmentreview', 'label' => 'Enrichment Review', 'icon' => 'ShieldAlert', 'section' => 'knowledge', 'description' => 'Entity matches the Enrichment Engine could not resolve on its own, waiting for a steward\'s decision.'],
            ['key' => 'relationshipdiscovery', 'label' => 'Relationship Discovery', 'icon' => 'Share2', 'section' => 'knowledge', 'description' => 'Indirect and missing relationships found live in the graph, and the queue of candidate relationships awaiting review.'],
            ['key' => 'graphhealth', 'label' => 'Health Monitoring', 'icon' => 'HeartPulse', 'section' => 'knowledge', 'description' => 'A quality score for this tenant\'s graph, the issues behind it, and the suggested fixes waiting on a decision.'],
            ['key' => 'knowledgelibrary', 'label' => 'Knowledge Library', 'icon' => 'Library', 'section' => 'knowledge', 'description' => 'Reusable knowledge assets.'],
            ['key' => 'memory', 'label' => 'Memory', 'icon' => 'Database', 'section' => 'knowledge', 'description' => 'What the Brain retains between sessions.'],
            ['key' => 'aiassistant', 'label' => 'AI Assistant', 'icon' => 'Sparkles', 'section' => 'knowledge', 'description' => 'Context-scoped search, conversation and AI operation history.'],
            ['key' => 'globalsearch', 'label' => 'Global Search', 'icon' => 'Search', 'section' => 'knowledge', 'description' => 'One query across departments, people, signals, evidence and cases.'],
            ['key' => 'esolibrary', 'label' => 'ESO Library', 'icon' => 'Boxes', 'section' => 'knowledge', 'description' => 'Executable strategic objectives.'],
            ['key' => 'personprofile', 'label' => 'Person Profile (Cross-Product)', 'icon' => 'Users', 'section' => 'knowledge', 'description' => 'One person\'s record across K-12, G2G and Enterprise Brain.'],

            ['key' => 'agents', 'label' => 'Agent Monitor', 'icon' => 'Activity', 'section' => 'automation', 'description' => 'What the agents are doing, and on whose authority.'],
            ['key' => 'tasks', 'label' => 'Task Orchestrator', 'icon' => 'ListChecks', 'section' => 'automation', 'description' => 'Scheduled and queued work.'],
            ['key' => 'policies', 'label' => 'Policy Management', 'icon' => 'ShieldCheck', 'section' => 'automation', 'description' => 'The rules execution must respect.'],

            ['key' => 'rbac', 'label' => 'RBAC', 'icon' => 'KeyRound', 'section' => 'platform-services', 'description' => 'The access roles the API enforces, and what each one may do.'],
            ['key' => 'workflow', 'label' => 'Workflow', 'icon' => 'Route', 'section' => 'platform-services', 'description' => 'Decisions awaiting approval, and the executions and policies that follow them.'],
            ['key' => 'notifications', 'label' => 'Notification', 'icon' => 'Bell', 'section' => 'platform-services', 'description' => 'Every notification sent to you in this organization.'],
            ['key' => 'scheduler', 'label' => 'Scheduler', 'icon' => 'CalendarClock', 'section' => 'platform-services', 'description' => 'Recurring jobs, when each next runs, and on-demand tasks.'],
            ['key' => 'documents', 'label' => 'Document', 'icon' => 'FileText', 'section' => 'platform-services', 'description' => 'Files brought in, and the knowledge assets they became.'],
            ['key' => 'integrations', 'label' => 'Integration', 'icon' => 'Plug', 'section' => 'platform-services', 'description' => 'Source systems, modules and feature flags this organization is wired to.'],
            ['key' => 'audit', 'label' => 'Audit', 'icon' => 'ClipboardCheck', 'section' => 'platform-services', 'description' => 'Every recorded change — who made it, to what, and when.'],
            ['key' => 'eventbus', 'label' => 'Event Bus', 'icon' => 'Waypoints', 'section' => 'platform-services', 'description' => 'What is queued, in flight, settled or failed on the event backbone.'],

            ['key' => 'settings', 'label' => 'Settings', 'icon' => 'Settings', 'section' => 'account', 'description' => 'Configuration for this organization.'],
        ];
    }

    /**
     * Which item keys each role may see, lifted verbatim from roleAccess.ts's
     * TENANT_ADMIN/MANAGER/ANALYST/VIEWER/MEMBER allow-lists (with the handful
     * of hidden-view entries those lists carried — 'commandcenter', 'list',
     * 'cases', 'ai' — dropped, since those are breadcrumb-only aliases that
     * never had a sidebar row to begin with). 'admin' is new: it did not have
     * its own allow-list before, it saw every declared nav item, which is what
     * "every item() key" reproduces here.
     *
     * @return array<string, array<int, string>>
     */
    public static function roleViews(): array
    {
        $allItemKeys = array_map(static fn (array $item) => $item['key'], self::items());

        return [
            'admin' => $allItemKeys,

            'tenant_admin' => [
                'home', 'departments', 'people', 'capabilities', 'ingestion', 'coverage',
                'signals', 'evidence', 'graphreason', 'findings', 'deliberation', 'memory', 'workspace', 'executions',
                'executive', 'analytics', 'decisionintel', 'mentalmodels', 'graph',
                'kasbaexplorer', 'enrichmentreview', 'relationshipdiscovery', 'graphhealth',
                'aiassistant', 'globalsearch', 'knowledgelibrary', 'esolibrary', 'tasks',
                'policies', 'settings',
                'rbac', 'workflow', 'notifications', 'scheduler', 'documents', 'integrations', 'audit', 'eventbus',
            ],

            'manager' => [
                'home', 'departments', 'people', 'capabilities',
                'signals', 'evidence', 'graphreason', 'findings', 'deliberation', 'workspace', 'executions',
                'executive', 'analytics', 'decisionintel', 'tasks', 'settings',
                'workflow', 'notifications',
                'enrichmentreview', 'relationshipdiscovery', 'graphhealth',
            ],

            'analyst' => [
                'home', 'departments', 'people', 'capabilities',
                'signals', 'evidence', 'graphreason', 'findings', 'deliberation', 'memory', 'workspace', 'analytics',
                'decisionintel', 'mentalmodels', 'graph', 'aiassistant', 'knowledgelibrary',
                'settings', 'notifications',
                'enrichmentreview', 'relationshipdiscovery', 'graphhealth',
            ],

            'viewer' => [
                'home', 'departments', 'people', 'capabilities',
                'executive', 'analytics', 'decisionintel', 'graph', 'aiassistant', 'settings',
                'notifications',
            ],

            'member' => ['home', 'settings'],
        ];
    }
}
