<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Domain\Graph\Sync\GraphOutbox;
use Illuminate\Support\Facades\DB;

/**
 * DecisionRepository — Brain-owned data.
 *
 * Table is hpbrain_-prefixed because the Brain shares a database with the
 * institute ERP and must never collide with it. Every read is tenant-scoped
 * through BaseRepository::scoped().
 */
final class DecisionRepository extends BaseRepository
{
    public function __construct(private readonly GraphOutbox $outbox)
    {
    }

    protected function table(): string
    {
        return 'hpbrain_decisions';
    }

    /** @return array<int, string> */
    protected function jsonColumns(): array
    {
        return ['alternatives_considered', 'trace'];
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

        // Phase 1 KG/CG: node plus the 'decided_by' edge GraphVocabulary
        // declares for hpbrain_decisions.recommendation_id — present on
        // every real caller (DecisionController::store() requires it).
        $this->outbox->node((string) $row['tenant_id'], 'Decision', (string) $row['id'], [
            'status'        => $row['status'] ?? null,
            'executor_type' => $row['executor_type'] ?? null,
        ]);

        if (! empty($row['recommendation_id'])) {
            $this->outbox->relationship(
                (string) $row['tenant_id'],
                'decided_by',
                'Recommendation',
                (string) $row['recommendation_id'],
                'Decision',
                (string) $row['id'],
            );
        }

        return $row;
    }

    public function updateFields(string $tenantId, string $id, array $fields): ?array
    {
        $this->scoped($tenantId)->where('id', $id)->update($fields);

        // Phase 1 KG/CG: keep the synced node's status current rather than
        // frozen at creation time. NOTE: DecisionController::approve()/
        // reject() update hpbrain_decisions directly, not through this
        // method — they enqueue their own re-sync for the same reason.
        if (array_key_exists('status', $fields)) {
            $this->outbox->node($tenantId, 'Decision', $id, ['status' => $fields['status']]);
        }

        return $this->findById($tenantId, $id);
    }
}
