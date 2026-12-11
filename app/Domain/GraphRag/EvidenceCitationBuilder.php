<?php

declare(strict_types=1);

namespace App\Domain\GraphRag;

use App\Domain\Ai\AiResponse;
use App\Domain\Ai\GroundedClaims;
use App\Domain\AiIntelligence\Support\AiAuditLogger;

/**
 * The one citation path KnowledgeAskController and AiController::summarizeEvidence()
 * both use, replacing two weaker, inconsistent mechanisms:
 * KnowledgeAskController::sources() (previously listed every retrieved
 * document, regardless of whether the model used it) and
 * AiController::summarizeEvidence()'s inline intersect-with-fallback (which
 * fell back to "cite everything" whenever the model's claimed refs didn't
 * validate — the one real bug this class removes).
 *
 * WRAPS, DOES NOT DUPLICATE, GroundedClaims::fromResponse(). The claimed ids
 * are reshaped into the one-claim JSON array GroundedClaims already
 * validates (strict JSON-or-nothing, drop any id not in the grounding set,
 * drop an empty/uncited claim) — no validation rule is re-implemented here.
 * Never falls back to treating everything supplied as cited.
 */
final class EvidenceCitationBuilder
{
    public function __construct(private readonly AiAuditLogger $auditLogger)
    {
    }

    /**
     * @param  array<int, mixed>  $claimedRefs  ids the model's own JSON claims it used, unvalidated
     * @param  array<int, string>  $groundingIds  ids actually supplied to the model
     * @return array{citedIds: array<int, string>, gaps: array<int, string>}
     */
    public function validate(array $claimedRefs, array $groundingIds): array
    {
        $synthetic = new AiResponse(
            content: (string) json_encode(['claims' => [['evidenceRefs' => array_values(array_filter($claimedRefs, 'is_string'))]]]),
            model: 'citation-validation',
        );

        $validated = GroundedClaims::fromResponse($synthetic, $groundingIds, 'claims');

        $citedIds = [];

        foreach ($validated->claims as $claim) {
            foreach ((array) ($claim['evidenceRefs'] ?? []) as $id) {
                $citedIds[(string) $id] = true;
            }
        }

        return ['citedIds' => array_keys($citedIds), 'gaps' => $validated->gaps];
    }

    /**
     * @param  array<int, mixed>  $claimedRefs
     * @return array{citations: array<int, RagEvidenceItem>, gaps: array<int, string>}
     */
    public function buildFromEvidenceResult(array $claimedRefs, RagEvidenceResult $evidence): array
    {
        $result = $this->validate($claimedRefs, $evidence->evidenceIds());

        $citations = array_values(array_filter(array_map(
            fn (string $id) => $evidence->findByEvidenceId($id),
            $result['citedIds'],
        )));

        $this->auditLogger->record('evidence.cited', null, [
            'tenant_id' => $evidence->items === [] ? '' : $evidence->items[0]->tenantId,
            'actor_type' => 'system',
            'related_type' => 'RagEvidenceResult',
            'related_id' => $evidence->retrievalTraceId,
            'payload' => [
                'claimedRefs' => array_values($claimedRefs),
                'citedIds' => $result['citedIds'],
                'droppedAsFabricatedOrUngrounded' => array_values(array_diff($claimedRefs, $result['citedIds'])),
                'gaps' => $result['gaps'],
            ],
        ]);

        return ['citations' => $citations, 'gaps' => $result['gaps']];
    }
}
