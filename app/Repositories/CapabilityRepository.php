<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Domain\Graph\Sync\GraphOutbox;
use Illuminate\Support\Facades\DB;

/**
 * CapabilityRepository — Brain-owned data.
 *
 * Table is hpbrain_-prefixed because the Brain shares a database with the
 * institute ERP and must never collide with it. Every read is tenant-scoped
 * through BaseRepository::scoped().
 */
final class CapabilityRepository extends BaseRepository
{
    public function __construct(private readonly GraphOutbox $outbox)
    {
    }

    protected function table(): string
    {
        return 'hpbrain_capabilities';
    }

    /** @return array<int, string> */
    protected function jsonColumns(): array
    {
        return ['knowledge', 'ability', 'skill', 'behaviour', 'attitude'];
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

        // Phase 1 KG/CG: node only. 'has_capability' is an assignment
        // relationship (hpbrain_capability_assignments), not something this
        // entity's own row carries — CapabilityController::assign() enqueues
        // it where the assignment is actually created.
        $this->outbox->node((string) $row['tenant_id'], 'Capability', (string) $row['id'], [
            'name'            => $row['name'] ?? null,
            'capability_code' => $row['capability_code'] ?? null,
            'category'        => $row['category'] ?? null,
            'status'          => $row['status'] ?? null,
        ]);

        return $row;
    }

    public function updateFields(string $tenantId, string $id, array $fields): ?array
    {
        $this->scoped($tenantId)->where('id', $id)->update($fields);

        // Phase 1 KG/CG: keep the synced node current rather than frozen at
        // creation time (same pattern DecisionRepository uses) — covers both
        // update() (name/category) and archive() (status).
        $tracked = array_intersect_key($fields, ['name' => true, 'category' => true, 'status' => true]);

        if ($tracked !== []) {
            $this->outbox->node($tenantId, 'Capability', $id, $tracked);
        }

        return $this->findById($tenantId, $id);
    }
}
