<?php

declare(strict_types=1);

namespace App\Domain\SharedContext;

/**
 * The Shared Context Graph's Context Object — the bounded, authorized,
 * timestamped answer to "what does the active service need to know, right
 * now, to make or explain one decision for one user in one tenant."
 *
 * Schema from `next_lms_erp/docs/context-graph/SHARED_CONTEXT_MODEL.md` §2,
 * versioned per §8: `contextSchemaVersion` is additive-only going forward —
 * a future field is added here, never renamed or removed, so a consumer
 * written against v1 never breaks when v2 adds a field.
 *
 * MOSTLY REFERENCES, NOT COPIES. `knowledgeRefs` names entities a consumer
 * re-resolves through the same tenant-scoped resolver that produced them
 * (`ContextGraphService`) — this never carries a copied subgraph.
 *
 * EVERY OPTIONAL FIELD IS NULL WHEN GENUINELY UNKNOWN, NEVER FABRICATED.
 * `situation` and `confidence` in particular: present only where this
 * product can honestly compute them, same discipline as `ContextLayer`'s
 * absent/present split.
 */
final class ContextObject
{
    public function __construct(
        public readonly int $contextSchemaVersion,
        public readonly string $tenantId,
        public readonly string $userId,
        public readonly ?string $sessionId,
        public readonly ?string $taskId,
        /** Caller-supplied, descriptive only — never used for authorization. */
        public readonly ?string $intentHint,
        /** Native EB role string (viewer|analyst|manager|admin|tenant_admin), verbatim from the token. */
        public readonly ?string $role,
        /** Normalized cross-product category: viewer|staff|admin. */
        public readonly ?string $roleCategory,
        public readonly ?string $module,
        /** @var array<int, string> server-computed permission values only */
        public readonly array $authorizationScope,
        public readonly ?string $entityType,
        public readonly ?string $entityId,
        /**
         * Entity-key + id + tenant references only — never a copied subgraph.
         * Each entry carries its OWN provenance (`source`/`verified`) because
         * a multi-entry list can legitimately mix sources (one node answered
         * from a live Neo4j read, another from a degraded fallback) — see
         * `knowledgeGraphSource` below for why the aggregate must never be
         * read in place of a reference's own field.
         *
         * @var array<int, array{entityType: string, entityId: string, tenantId: string, source: string, verified: bool}>
         */
        public readonly array $knowledgeRefs,
        /**
         * One of `neo4j_live|sql_projection|not_synced|graph_unavailable|mixed`,
         * or `null` when `knowledgeRefs` is empty.
         *
         * ADVISORY ONLY, NEVER AUTHORITATIVE. This is a convenience summary —
         * `'mixed'` when `knowledgeRefs` entries don't all share one source —
         * and `'mixed'` MUST NEVER be read as "verified". Any caller that
         * cares whether a SPECIFIC reference is Neo4j-verified must read that
         * reference's own `source`/`verified` field, never this aggregate.
         */
        public readonly ?string $knowledgeGraphSource,
        public readonly ?string $situation,
        public readonly ?string $decisionId,
        public readonly ?string $decisionType,
        /** @var array<int, mixed> */
        public readonly array $evidenceRefs,
        public readonly ?float $confidence,
        public readonly ?string $explanation,
        /** @var array<int, array{entityType: string, entityId: string}> */
        public readonly array $sourceRecordRefs,
        public readonly string $assemblyTimestamp,
        public readonly string $accessControlResult,
        public readonly string $traceId,
        public readonly int $ttlSeconds = 300,
        public readonly bool $isDurable = false,
        public readonly ?string $expiresAt = null,
    ) {
    }

    public function isExpired(?\DateTimeImmutable $now = null): bool
    {
        if ($this->isDurable || $this->expiresAt === null) {
            return false;
        }

        $current = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $expiry = new \DateTimeImmutable($this->expiresAt);

        return $current >= $expiry;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'contextSchemaVersion' => $this->contextSchemaVersion,
            'tenantId' => $this->tenantId,
            'userId' => $this->userId,
            'sessionId' => $this->sessionId,
            'taskId' => $this->taskId,
            'intentHint' => $this->intentHint,
            'role' => $this->role,
            'roleCategory' => $this->roleCategory,
            'module' => $this->module,
            'authorizationScope' => $this->authorizationScope,
            'entityType' => $this->entityType,
            'entityId' => $this->entityId,
            'knowledgeRefs' => $this->knowledgeRefs,
            'knowledgeGraphSource' => $this->knowledgeGraphSource,
            'situation' => $this->situation,
            'decisionId' => $this->decisionId,
            'decisionType' => $this->decisionType,
            'evidenceRefs' => $this->evidenceRefs,
            'confidence' => $this->confidence,
            'explanation' => $this->explanation,
            'sourceRecordRefs' => $this->sourceRecordRefs,
            'assemblyTimestamp' => $this->assemblyTimestamp,
            'accessControlResult' => $this->accessControlResult,
            'traceId' => $this->traceId,
            'ttlSeconds' => $this->ttlSeconds,
            'isDurable' => $this->isDurable,
            'expiresAt' => $this->expiresAt,
        ];
    }
}
