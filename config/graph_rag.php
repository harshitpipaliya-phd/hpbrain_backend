<?php

declare(strict_types=1);

/**
 * Shared Evidence Contract (App\Domain\GraphRag) — retrieval/token/wall-clock
 * budgets and the lightweight role-category evidence gate.
 *
 * Budgets are "trim and still answer," never "reject outright": when a limit
 * is exceeded, EvidenceBudgetEnforcer trims the evidence set and flags the
 * truncation on the response and audit log, rather than failing the request.
 *
 * `access.min_role_category` maps a RagEvidenceItem::sourceType, OR an
 * originating graph vocabulary label (provenanceMetadata['originalType']),
 * to the minimum roleCategory (viewer|staff|admin) allowed to see it. A key
 * with no entry here is never denied. hpbrain_knowledge_assets and the
 * memory tables carry no sensitivity column today, so only the one rule
 * below — grounded in Permission::ESO_EXECUTE's own role boundary — ships
 * live; this is a scaffold for future rules, not a general ACL.
 *
 * BOTH keys for the ESO rule are required, not redundant: GraphVocabulary
 * puts EsoDefinition in FAMILY_INTELLIGENCE, so the same row is legitimately
 * retrieved two ways — via memory search (sourceType
 * hpbrain_eso_definitions) AND via graph traversal (originalType
 * EsoDefinition, sourceType GraphQueryPort::reasoningTrail). A floor on only
 * one key would leave the other path's copy of the same row unrestricted.
 */
return [

    'budgets' => [
        'max_evidence_items' => env('GRAPH_RAG_MAX_EVIDENCE_ITEMS', 20),

        'max_evidence_tokens' => env('GRAPH_RAG_MAX_EVIDENCE_TOKENS', 4000),

        'max_retrieval_wall_clock_ms' => env('GRAPH_RAG_MAX_RETRIEVAL_MS', 4000),

        'max_round_trip_wall_clock_ms' => env('GRAPH_RAG_MAX_ROUND_TRIP_MS', 15000),

        // The smaller item cap applied once a wall-clock budget above is
        // already exceeded — degrade to a fast, partial answer rather than a
        // slow, complete one.
        'degraded_evidence_items' => env('GRAPH_RAG_DEGRADED_EVIDENCE_ITEMS', 8),
    ],

    'access' => [
        'min_role_category' => [
            // ESO definitions describe the exact operational-intervention
            // procedures Permission::ESO_EXECUTE gates (manager/admin/
            // tenant_admin only) — a coarser, honest approximation at this
            // gate's 3-bucket granularity, not a precise permission
            // re-implementation. Both keys guard the SAME underlying rows —
            // see EvidenceAccessGate's own docblock for why.
            'hpbrain_eso_definitions' => 'staff',
            'EsoDefinition' => 'staff',
        ],
    ],

    'cache' => [
        // Scope-aware evidence retrieval cache. Authorization (roleCategory /
        // EvidenceAccessGate) is ALWAYS evaluated fresh after cache lookup.
        'enabled' => env('GRAPH_RAG_CACHE_ENABLED', false),
        'store' => env('GRAPH_RAG_CACHE_STORE', 'file'),
        'ttl_seconds' => env('GRAPH_RAG_CACHE_TTL_SECONDS', 300),
    ],

    'retries' => [
        'max_attempts' => env('GRAPH_RAG_RETRY_MAX_ATTEMPTS', 2),
        'backoff_ms' => env('GRAPH_RAG_RETRY_BACKOFF_MS', 150),
    ],

];
