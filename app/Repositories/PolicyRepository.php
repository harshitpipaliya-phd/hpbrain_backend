<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Domain\Graph\Sync\GraphOutbox;
use Illuminate\Support\Facades\DB;

/**
 * PolicyRepository — Brain-owned data.
 *
 * Table is hpbrain_-prefixed because the Brain shares a database with the
 * institute ERP and must never collide with it. Every read is tenant-scoped
 * through BaseRepository::scoped().
 */
final class PolicyRepository extends BaseRepository
{
    public function __construct(private readonly GraphOutbox $outbox)
    {
    }

    protected function table(): string
    {
        return 'hpbrain_policies';
    }

    /** @return array<int, string> */
    protected function jsonColumns(): array
    {
        return [
            'rules',
            'allowed_executor_classes',
            'trust_levels',
            'routing_criteria',
            'escalation_path',
            'approval_gates',
            'data_access_rules',
            'regulatory_constraints',
        ];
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

        $this->outbox->node((string) $row['tenant_id'], 'Policy', (string) $row['id'], [
            'name'       => $row['name'] ?? null,
            'policyType' => $row['policy_type'] ?? null,
            'version'    => $row['version'] ?? null,
            'status'     => $row['status'] ?? null,
        ]);

        // createVersion() cuts a new row directly via DB::table(), bypassing
        // this method — see PolicyController::createVersion() for the
        // matching enqueue of the supersedes edge on that path.
        if (! empty($row['previous_version_id'])) {
            $this->outbox->relationship(
                (string) $row['tenant_id'], 'supersedes',
                'Policy', (string) $row['id'], 'Policy', (string) $row['previous_version_id'],
            );
        }

        return $row;
    }

    public function updateFields(string $tenantId, string $id, array $fields): ?array
    {
        $this->scoped($tenantId)->where('id', $id)->update($fields);

        return $this->findById($tenantId, $id);
    }
}
