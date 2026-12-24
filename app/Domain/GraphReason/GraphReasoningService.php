<?php

declare(strict_types=1);

namespace App\Domain\GraphReason;

use App\Domain\Intelligence\EntityIntelligenceComposer;
use App\Domain\Intelligence\IntelligenceSummaryComposer;
use App\Domain\Operations\OrganizationScorecard;

/**
 * graph.reason — EB's own implementation of the cross-product Inference
 * Engine capability. A thin adapter over the EXISTING, already-contract-
 * validated projection chain: EntityIntelligenceComposer (Person/Department)
 * or OrganizationScorecard (Organization) produce a composer's own payload,
 * IntelligenceSummaryComposer::for*() projects it into IntelligenceOutputContract
 * (already validated there — `valid`/`errors` on every call), and this class
 * only reshapes THAT already-validated contract's findings into the shared
 * cross-product Finding shape K-12's and G2G's own `graph.reason` already use.
 * No new scoring, no new confidence computation, nothing recomputed.
 */
class GraphReasoningService
{
    public function __construct(
        private readonly EntityIntelligenceComposer $entities,
        private readonly IntelligenceSummaryComposer $summaries,
        private readonly OrganizationScorecard $organizationScorecard,
    ) {
    }

    /**
     * @param  array<string, mixed>  $params  subject: {entity, id} (required)
     * @return array{findings: array<int, array<string, mixed>>, restricted: bool, reason: string|null}
     */
    public function reason(array $params, string $tenantId): array
    {
        $subject = is_array($params['subject'] ?? null) ? $params['subject'] : [];
        $entity = isset($subject['entity']) ? strtolower(trim((string) $subject['entity'])) : '';
        $id = $subject['id'] ?? null;

        if (! in_array($entity, ['person', 'department', 'organization'], true) || $id === null || $id === '') {
            return [
                'findings' => [],
                'restricted' => true,
                'reason' => 'subject.entity must be one of: person, department, organization, with a subject.id.',
            ];
        }

        $projection = match ($entity) {
            'organization' => $this->summaries->forOrganization($this->organizationScorecard->forTenant($tenantId)),
            'department' => $this->forEntityType('OrganizationUnit', $tenantId, (string) $id),
            'person' => $this->forEntityType('Person', $tenantId, (string) $id),
        };

        if ($projection === null) {
            return [
                'findings' => [],
                'restricted' => true,
                'reason' => 'No intelligence is available for this subject (not found, or no provider exists for it).',
            ];
        }

        $contract = $projection['contract'];

        return [
            'findings' => array_values(array_map(
                fn (array $finding, int $index) => $this->shapeFinding($finding, $entity, $index, $contract),
                (array) ($contract['findings'] ?? []),
                array_keys((array) ($contract['findings'] ?? []))
            )),
            'restricted' => false,
            'reason' => null,
        ];
    }

    /** @return array{contract: array<string, mixed>, valid: bool, errors: array<int, string>}|null */
    private function forEntityType(string $canonicalType, string $tenantId, string $entityId): ?array
    {
        $payload = $this->entities->forEntity($tenantId, $canonicalType, $entityId, 1, $canonicalType === 'Person' ? 25 : 5, false);

        if ($payload === null) {
            return null;
        }

        return $canonicalType === 'OrganizationUnit'
            ? $this->summaries->forDepartment($payload)
            : $this->summaries->forPerson($payload);
    }

    /**
     * EB's own finding shape ({type, statement, evidence, confidence}) has no
     * severity at all and almost always a null per-finding confidence (the
     * three composers mostly express confidence at the CONTRACT level —
     * dataCoverage.confidencePct/band — not per finding; see
     * IntelligenceSummaryComposer's own docblock on why that is not papered
     * over). Severity here is a fixed, declared type -> band mapping — a
     * coarse UI grouping derived from IntelligenceOutputContract's own closed
     * vocabulary, not a fabricated per-instance risk score.
     *
     * @param  array<string, mixed>  $finding
     * @param  array<string, mixed>  $contract
     */
    private function shapeFinding(array $finding, string $entity, int $index, array $contract): array
    {
        $type = (string) ($finding['type'] ?? 'observed_fact');
        $statement = (string) ($finding['statement'] ?? '');
        $perFindingConfidence = $finding['confidence'] ?? null;
        $dataCoverage = (array) ($contract['dataCoverage'] ?? []);

        return [
            'signal_key' => sprintf('eb.%s.%s.%d', $entity, $type, $index),
            'domain' => $entity,
            'score' => null,
            'severity' => $this->severityFor($type),
            'confidence' => [
                'model' => 'weighted_component',
                'value' => $perFindingConfidence ?? ($dataCoverage['confidencePct'] ?? null),
                'band' => $dataCoverage['band'] ?? null,
                'basis' => $perFindingConfidence !== null ? 'finding' : 'contract_data_coverage',
            ],
            'headline' => $statement,
            'narrative' => $statement,
            'graph_path' => null,
            'evidence' => (array) ($finding['evidence'] ?? []),
            'governed' => false,
            'persisted' => false,
            // Optional, EB-only field the shared Finding schema explicitly allows:
            // IntelligenceOutputContract's own closed vocabulary (observed_fact,
            // calculated_metric, trend, anomaly, hypothesis, correlation,
            // causal_conclusion, risk, opportunity, recommendation, forecast,
            // measured_outcome) — distinguishes a verified fact from a hypothesis,
            // which is exactly what this field exists for.
            'finding_type' => $type,
        ];
    }

    private function severityFor(string $type): string
    {
        return match ($type) {
            'risk', 'causal_conclusion' => 'high',
            'anomaly' => 'attention',
            default => 'info',
        };
    }
}
