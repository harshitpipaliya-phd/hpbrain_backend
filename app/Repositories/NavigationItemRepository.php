<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Domain\Navigation\NavigationDefaults;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

final class NavigationItemRepository extends BaseRepository
{
    protected function table(): string
    {
        return 'hpbrain_navigation_items';
    }

    protected function jsonColumns(): array
    {
        return ['children'];
    }

    public function list(string $tenantId, ?string $industryCode = null, ?string $roleKey = null): array
    {
        $q = $this->scoped($tenantId)->where('is_visible', true);

        if ($industryCode !== null && $industryCode !== '') {
            $q->where('industry_code', $industryCode);
        }

        if ($roleKey !== null && $roleKey !== '') {
            $q->where('role_key', $roleKey);
        }

        return $q->orderBy('sort_order')->orderBy('label')->get()->map(fn ($r) => $this->hydrate((array) $r))->all();
    }

    public function find(string $tenantId, string $id): ?array
    {
        $row = $this->scoped($tenantId)->where('id', $id)->first();

        return $row ? $this->hydrate((array) $row) : null;
    }

    public function create(string $tenantId, array $data): array
    {
        $id = $this->newId();
        $now = $this->now();

        DB::table($this->table())->insert([
            'id'                  => $id,
            'tenant_id'           => $tenantId,
            'industry_code'       => $data['industry_code'],
            'role_key'            => $data['role_key'],
            'item_key'            => $data['item_key'],
            'label'               => $data['label'],
            'description'         => $data['description'] ?? null,
            'icon'                => $data['icon'] ?? null,
            'route'               => $data['route'] ?? null,
            'parent_id'           => $data['parent_id'] ?? null,
            'sort_order'          => (int) ($data['sort_order'] ?? 0),
            'is_visible'          => $data['is_visible'] ?? true,
            'required_permission' => $data['required_permission'] ?? null,
            'required_flag'       => $data['required_flag'] ?? null,
            'required_module'     => $data['required_module'] ?? null,
            'requires_org'        => $data['requires_org'] ?? true,
            'is_collapsible'      => $data['is_collapsible'] ?? false,
            'children'            => isset($data['children']) ? json_encode($data['children']) : null,
            'created_by'          => $data['created_by'],
            'created_date'        => $now,
            'updated_date'        => $now,
        ]);

        return $this->find($tenantId, $id);
    }

    public function update(string $tenantId, string $id, array $data): ?array
    {
        $now = $this->now();
        $fields = ['updated_date' => $now];

        $map = [
            'industry_code'       => 'industry_code',
            'role_key'            => 'role_key',
            'item_key'            => 'item_key',
            'label'               => 'label',
            'description'         => 'description',
            'icon'                => 'icon',
            'route'               => 'route',
            'parent_id'           => 'parent_id',
            'sort_order'          => 'sort_order',
            'is_visible'          => 'is_visible',
            'required_permission' => 'required_permission',
            'required_flag'       => 'required_flag',
            'required_module'     => 'required_module',
            'requires_org'        => 'requires_org',
            'is_collapsible'      => 'is_collapsible',
        ];

        foreach ($map as $key => $column) {
            if (array_key_exists($key, $data)) {
                $fields[$column] = $data[$key];
            }
        }

        if (array_key_exists('children', $data)) {
            $fields['children'] = $data['children'] !== null ? json_encode($data['children']) : null;
        }

        $this->scoped($tenantId)->where('id', $id)->update($fields);

        return $this->find($tenantId, $id);
    }

    public function delete(string $tenantId, string $id): bool
    {
        return $this->scoped($tenantId)->where('id', $id)->delete() > 0;
    }

    /**
     * Writes this tenant's menu rows from NavigationDefaults the first time
     * anyone asks for its navigation, so a tenant gets a working sidebar
     * without a provisioning step having to run for it first.
     *
     * Content never varies per tenant today, so "any row already exists for
     * this tenant+industry" is enough signal that seeding already happened —
     * there is no partial state to detect or repair.
     */
    public function ensureSeeded(string $tenantId, string $industryCode): void
    {
        $exists = $this->scoped($tenantId)->where('industry_code', $industryCode)->exists();

        if ($exists) {
            return;
        }

        $now = $this->now();
        $sections = NavigationDefaults::sections();
        $items = NavigationDefaults::items();
        $rows = [];

        foreach (NavigationDefaults::roleViews() as $roleKey => $visibleKeys) {
            $visibleKeys = array_flip($visibleKeys);
            $sectionIds = [];
            $sectionOrder = 0;

            foreach ($items as $item) {
                if (! isset($visibleKeys[$item['key']])) {
                    continue;
                }

                $sectionKey = $item['section'];

                if (! isset($sectionIds[$sectionKey])) {
                    $section = self::findSection($sections, $sectionKey);
                    $sectionIds[$sectionKey] = Uuid::uuid4()->toString();

                    $rows[] = [
                        'id'                  => $sectionIds[$sectionKey],
                        'tenant_id'           => $tenantId,
                        'industry_code'       => $industryCode,
                        'role_key'            => $roleKey,
                        'item_key'            => 'section:'.$sectionKey,
                        'label'               => $section['label'],
                        'description'         => null,
                        'icon'                => null,
                        'route'               => null,
                        'parent_id'           => null,
                        'sort_order'          => $sectionOrder++,
                        'is_visible'          => true,
                        'required_permission' => null,
                        'required_flag'       => null,
                        'required_module'     => null,
                        'requires_org'        => false,
                        'is_collapsible'      => $section['collapsible'],
                        'children'            => null,
                        'created_by'          => 'system',
                        'created_date'        => $now,
                        'updated_date'        => $now,
                    ];
                }
            }

            $itemOrder = [];

            foreach ($items as $item) {
                if (! isset($visibleKeys[$item['key']])) {
                    continue;
                }

                $sectionKey = $item['section'];
                $itemOrder[$sectionKey] = ($itemOrder[$sectionKey] ?? -1) + 1;

                $rows[] = [
                    'id'                  => Uuid::uuid4()->toString(),
                    'tenant_id'           => $tenantId,
                    'industry_code'       => $industryCode,
                    'role_key'            => $roleKey,
                    'item_key'            => $item['key'],
                    'label'               => $item['label'],
                    'description'         => $item['description'] ?? null,
                    'icon'                => $item['icon'],
                    'route'               => $item['key'],
                    'parent_id'           => $sectionIds[$sectionKey],
                    'sort_order'          => $itemOrder[$sectionKey],
                    'is_visible'          => true,
                    'required_permission' => null,
                    'required_flag'       => null,
                    'required_module'     => null,
                    'requires_org'        => true,
                    'is_collapsible'      => false,
                    'children'            => null,
                    'created_by'          => 'system',
                    'created_date'        => $now,
                    'updated_date'        => $now,
                ];
            }
        }

        try {
            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table($this->table())->insert($chunk);
            }
        } catch (QueryException $e) {
            // Another request seeded this tenant concurrently between the
            // exists() check above and this insert. Its rows are already
            // correct — there is nothing for this request to do.
            if (! str_contains($e->getMessage(), 'navigation_items_tenant_industry_role_key_unique')) {
                throw $e;
            }
        }
    }

    /** @param array<int, array{key: string, label: string, collapsible: bool}> $sections */
    private static function findSection(array $sections, string $key): array
    {
        foreach ($sections as $section) {
            if ($section['key'] === $key) {
                return $section;
            }
        }

        throw new \RuntimeException("NavigationDefaults: item references unknown section '{$key}'");
    }
}
