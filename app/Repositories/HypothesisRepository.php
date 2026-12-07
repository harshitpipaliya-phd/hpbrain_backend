<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Domain\Graph\Sync\GraphOutbox;
use Illuminate\Support\Facades\DB;

/**
 * HypothesisRepository — Brain-owned data.
 *
 * Table is hpbrain_-prefixed because the Brain shares a database with the
 * institute ERP and must never collide with it. Every read is tenant-scoped
 * through BaseRepository::scoped().
 */
final class HypothesisRepository extends BaseRepository
{
    public function __construct(private readonly GraphOutbox $outbox)
    {
    }

    protected function table(): string
    {
        return 'hpbrain_hypotheses';
    }

    /** @return array<int, string> */
    protected function jsonColumns(): array
    {
        return ['supporting_evidence_ids'];
    }

    public function list(string $tenantId, ?string $status = null): array
    {
        $q = $this->scoped($tenantId);

        if ($status !== null) {
            $q->where('status', $status);
        }

        return $q->orderByDesc('created_date')->get()->map(fn ($r) => $this->hydrate((array) $r))->all();
    }

    public function findById(string $tenantId, string $id): ?array
    {
        $row = $this->scoped($tenantId)->where('id', $id)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    public function insert(array $row): array
    {
        $row['id']           ??= $this->newId();
        $row['created_date'] ??= $this->now();

        // NOT scoped(): scoped() applies a WHERE clause, which is meaningless
        // on an INSERT and would silently no-op on some drivers.
        DB::table($this->table())->insert($row);

        // Phase 1 KG/CG: node plus the 'has_hypothesis' edge GraphVocabulary
        // declares for hpbrain_hypotheses.case_id — present on every real
        // caller (HypothesisController::store() requires it).
        $this->outbox->node((string) $row['tenant_id'], 'Hypothesis', (string) $row['id'], [
            'root_cause_family' => $row['root_cause_family'] ?? null,
            'status'            => $row['status'] ?? null,
            'confidence'        => $row['confidence'] ?? null,
        ]);

        if (! empty($row['case_id'])) {
            $this->outbox->relationship(
                (string) $row['tenant_id'],
                'has_hypothesis',
                'Case',
                (string) $row['case_id'],
                'Hypothesis',
                (string) $row['id'],
            );
        }

        return $row;
    }

    public function updateFields(string $tenantId, string $id, array $fields): ?array
    {
        $this->scoped($tenantId)->where('id', $id)->update($fields);

        // Phase 1 KG/CG: keep the synced node's status current rather than
        // frozen at creation time (same pattern DecisionRepository uses).
        if (array_key_exists('status', $fields)) {
            $this->outbox->node($tenantId, 'Hypothesis', $id, ['status' => $fields['status']]);
        }

        return $this->findById($tenantId, $id);
    }
}
