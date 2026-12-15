<?php

declare(strict_types=1);

namespace App\Domain\SharedContext;

use App\Domain\AiIntelligence\Support\AiAuditLogger;
use App\Domain\AiIntelligence\Support\AiIntelligenceScope;
use App\Domain\Authorization\Role;
use App\Domain\ContextGraph\ContextGraphService;
use App\Domain\Graph\GraphQueryPort;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Enterprise Brain's `ContextAssemblyContract` implementation.
 *
 * A THIN COMPOSER, NOT A NEW SUBSYSTEM. `CONTEXT_LAYER_DESIGN.md` §7.2
 * flagged EB as needing a genuinely new component because, at the time that
 * doc was written, no existing class resolved tenant/role/knowledge/decision
 * context end to end. Since then `ContextGraphService` (identity/activity/
 * relationships/history for one Person/Organization/Department) has landed,
 * so this class's only real job is: read the already-verified identity out
 * of `$scope`, call `ContextGraphService::build()` when a subject is named,
 * read `hpbrain_decisions` directly when a task/decision id is named, and
 * assemble the result into one versioned `ContextObject`. No new query is
 * invented for anything `ContextGraphService` or `hpbrain_decisions` already
 * answers.
 *
 * TENANT/USER/ROLE ARE NEVER RE-DERIVED HERE. `$scope['tenant_id']`,
 * `$scope['user_id']` and `$scope['role']` must already be the values
 * `EnsureTenantScope`/`AuthenticateJwt` put on the request — see
 * `SharedContextController`. This class trusts its caller for exactly those
 * three fields and re-checks everything else (entity existence, decision
 * existence) itself.
 *
 * CROSS-TENANT ENTITY LOOKUPS ANSWER `not_found`, NEVER `unauthorized` — ON
 * PURPOSE. This mirrors `ContextEngine`'s own, deliberately-tested invariant
 * (`ContextTenantIsolationTest::test_a_cross_tenant_object_is_indistinguishable_from_a_nonexistent_one`):
 * a response that told a caller "that id exists, but not for you" would
 * confirm which ids are live in another tenant. The only place this product
 * ever answers `unauthorized` is at the HTTP boundary, before this class
 * runs at all (`EnsureTenantScope`'s 403) — by the time `assemble()` is
 * called, `tenant_id` is already the caller's own, so there is no second
 * tenant to compare against inside this method.
 *
 * A GRAPH LOOKUP FAILURE IS NEVER SILENTLY PRESENTED AS "NOTHING FOUND".
 * `ContextGraphService::build()` can throw (a Neo4j connection/query error,
 * or — under `GraphProjection` — a MySQL error) and neither
 * `Neo4jGraphAdapter::detail()` nor `GraphProjection::detail()` catches that
 * itself. This class does: a caught exception degrades the KNOWLEDGE layer
 * only (one `knowledgeRefs` entry tagged `graph_unavailable`) — the rest of
 * the context (identity, role, decision) still resolves normally, same "SQL
 * remains authoritative, the graph is supplementary" rule used elsewhere in
 * this codebase — and is never confused with a clean, successful lookup that
 * genuinely found nothing (`not_found`/`not_synced`).
 *
 * CACHING GUARDRAIL (Phase 5 — deferred, not implemented). If a cache is ever
 * added to this class: `authorizationScope`/`role`/`roleCategory` must NEVER
 * be cached — always resolved fresh from the current request's verified
 * identity, even if knowledge/decision lookups are cached. That is what
 * keeps a revoked permission from ever surviving in a stale, reused context.
 */
final class ContextAssembler implements ContextAssemblyContract
{
    public const SCHEMA_VERSION = 1;

    /** Native role => normalized cross-product category. */
    private const ROLE_CATEGORIES = [
        'tenant_admin' => 'admin',
        'admin' => 'admin',
        'manager' => 'staff',
        'analyst' => 'staff',
        'viewer' => 'viewer',
    ];

    /** `GraphQueryPort::source()` value => this contract's provenance vocabulary. */
    private const GRAPH_SOURCES = [
        'neo4j' => 'neo4j_live',
        'mysql' => 'sql_projection',
    ];

    public function __construct(
        private readonly ContextGraphService $contextGraph,
        private readonly GraphQueryPort $graphPort,
        private readonly AiAuditLogger $auditLogger,
    ) {
    }

    public function assemble(array $scope, array $hints = []): ContextObject|Rejected
    {
        $tenantId = (string) ($scope['tenant_id'] ?? '');
        $userId = (string) ($scope['user_id'] ?? '');
        $role = $this->nullableString($scope['role'] ?? null);
        $sessionId = $this->nullableString($scope['session_id'] ?? null);
        $module = $this->nullableString($scope['module'] ?? null);
        $taskId = $this->nullableString($scope['task_id'] ?? null);
        $entityType = $this->nullableString($scope['entity_type'] ?? null);
        $entityId = $this->nullableString($scope['entity_id'] ?? null);

        // Ambiguous intent: one of the pair named, the other left out. The
        // caller clearly meant to select an entity and gave half of what
        // identifies one.
        if (($entityType === null) !== ($entityId === null)) {
            return new Rejected(Rejected::AMBIGUOUS_SCOPE);
        }

        // Ambiguous intent: an entity type this product has no subject for.
        // ContextGraphService::SUBJECT_TYPES is the real vocabulary — not
        // EntityResolver::ENTITIES, which answers a different question
        // (what the ERP foundation models, not what the Context Graph can
        // build a four-layer view of).
        if ($entityType !== null && ! in_array($entityType, ContextGraphService::SUBJECT_TYPES, true)) {
            return new Rejected(Rejected::AMBIGUOUS_SCOPE);
        }

        $knowledgeRefs = [];

        if ($entityType !== null && $entityId !== null) {
            // Which backend actually answers — GraphQueryPort::source() is
            // the existing, purpose-built seam for exactly this ("must never
            // let a caller mistake one store's answer for the other's" —
            // its own docblock). A GraphProjection-sourced ref is ALWAYS
            // tagged 'sql_projection', never 'neo4j_live', regardless of
            // what the underlying read did — this is what carries forward
            // GraphProjection's own Organization-node synthesis risk
            // honestly, without touching GraphProjection itself.
            $liveSource = self::GRAPH_SOURCES[$this->graphPort->source()] ?? 'sql_projection';

            try {
                $graph = $this->contextGraph->build($tenantId, $entityType, $entityId);
            } catch (Throwable) {
                $graph = null;
                $knowledgeRefs[] = [
                    'entityType' => $entityType,
                    'entityId' => $entityId,
                    'tenantId' => $tenantId,
                    'source' => 'graph_unavailable',
                    'verified' => false,
                ];
            }

            if ($graph !== null) {
                if (($graph['layers']['identity'] ?? null) === null) {
                    // Not found for THIS tenant — including a real id that
                    // belongs to another tenant. See class docblock. This is
                    // a clean, successful lookup that found nothing — never
                    // confused with the caught-exception case above.
                    return new Rejected(Rejected::NOT_FOUND);
                }

                $knowledgeRefs[] = [
                    'entityType' => $entityType,
                    'entityId' => $entityId,
                    'tenantId' => $tenantId,
                    'source' => $liveSource,
                    'verified' => $liveSource === 'neo4j_live',
                ];

                foreach ($graph['layers']['relationships']['nodes'] ?? [] as $node) {
                    $nodeId = (string) ($node['id'] ?? '');
                    $nodeLabel = (string) ($node['label'] ?? $entityType);

                    if ($nodeId !== '') {
                        $knowledgeRefs[] = [
                            'entityType' => $nodeLabel,
                            'entityId' => $nodeId,
                            'tenantId' => $tenantId,
                            'source' => $liveSource,
                            'verified' => $liveSource === 'neo4j_live',
                        ];
                    }
                }
            }
        }

        $knowledgeGraphSource = $this->aggregateKnowledgeGraphSource($knowledgeRefs);

        [$decisionId, $decisionType, $confidence, $explanation, $evidenceRefs] = $this->decisionContext($tenantId, $taskId);

        $sourceRecordRefs = $decisionId === null
            ? []
            : [['entityType' => 'Decision', 'entityId' => $decisionId]];

        $intentHint = $this->nullableString($hints['intentHint'] ?? null);
        $intentHint = $intentHint === null ? null : mb_substr($intentHint, 0, 500);

        $roleCategory = $role === null ? null : (self::ROLE_CATEGORIES[$role] ?? null);
        $roleEnum = Role::tryFromName($role);
        $authorizationScope = $roleEnum?->permissions() ?? [];

        $traceId = Uuid::uuid4()->toString();

        $context = new ContextObject(
            contextSchemaVersion: self::SCHEMA_VERSION,
            tenantId: $tenantId,
            userId: $userId,
            sessionId: $sessionId,
            taskId: $taskId,
            intentHint: $intentHint,
            role: $role,
            roleCategory: $roleCategory,
            module: $module,
            authorizationScope: $authorizationScope,
            entityType: $entityType,
            entityId: $entityId,
            knowledgeRefs: $knowledgeRefs,
            knowledgeGraphSource: $knowledgeGraphSource,
            // Honestly computed from the decision just read, never
            // fabricated when there is nothing to report.
            situation: $decisionType === null ? null : sprintf('decision %s', $decisionType),
            decisionId: $decisionId,
            decisionType: $decisionType,
            evidenceRefs: $evidenceRefs,
            confidence: $confidence,
            explanation: $explanation,
            sourceRecordRefs: $sourceRecordRefs,
            assemblyTimestamp: gmdate('Y-m-d\TH:i:s\Z'),
            // The only check this installation can honestly make at this
            // layer — same wording EvidenceOrchestrator already uses for
            // the identical reason.
            accessControlResult: 'tenant_scope',
            traceId: $traceId,
        );

        $this->auditLogger->record(
            AiAuditLogger::CONTEXT_ASSEMBLED,
            $role === null ? null : new AiIntelligenceScope($tenantId, $userId, $role),
            [
                'tenant_id' => $tenantId,
                'actor_id' => $userId,
                'related_type' => 'ContextObject',
                'related_id' => $traceId,
                'payload' => [
                    'entityType' => $entityType,
                    'entityId' => $entityId,
                    'taskId' => $taskId,
                    'roleCategory' => $roleCategory,
                    'module' => $module,
                ],
            ],
        );

        return $context;
    }

    public function historyFor(string $tenantId, string $decisionId): array
    {
        return DB::table('hpbrain_outcomes')
            ->where('tenant_id', $tenantId)
            ->where('decision_id', $decisionId)
            ->orderByDesc('created_date')
            ->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: ?float, 3: ?string, 4: array<int, mixed>}
     */
    private function decisionContext(string $tenantId, ?string $taskId): array
    {
        if ($taskId === null) {
            return [null, null, null, null, []];
        }

        // A task_id that does not resolve to a decision is NOT a rejection —
        // task_id is an optional anchor, and a caller naming one for a case
        // still open simply gets no decision-context fields.
        $decision = DB::table('hpbrain_decisions')
            ->where('tenant_id', $tenantId)
            ->where('id', $taskId)
            ->first();

        if ($decision === null) {
            return [null, null, null, null, []];
        }

        $evidenceRefs = [];

        if (isset($decision->trace) && is_string($decision->trace)) {
            $decoded = json_decode($decision->trace, true);
            $evidenceRefs = json_last_error() === JSON_ERROR_NONE && is_array($decoded) ? $decoded : [];
        }

        return [
            (string) $decision->id,
            isset($decision->status) ? (string) $decision->status : null,
            isset($decision->confidence) ? (float) $decision->confidence : null,
            isset($decision->explanation) && $decision->explanation !== null ? (string) $decision->explanation : null,
            $evidenceRefs,
        ];
    }

    /**
     * The single value every `knowledgeRefs` entry shares, or `'mixed'` when
     * they don't. `'mixed'` must never be read as verified — see
     * `ContextObject::$knowledgeGraphSource`'s docblock.
     *
     * @param  array<int, array{source: string}>  $knowledgeRefs
     */
    private function aggregateKnowledgeGraphSource(array $knowledgeRefs): ?string
    {
        if ($knowledgeRefs === []) {
            return null;
        }

        $sources = array_values(array_unique(array_column($knowledgeRefs, 'source')));

        return count($sources) === 1 ? $sources[0] : 'mixed';
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }
}
