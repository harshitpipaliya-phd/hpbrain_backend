<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Navigation\NavigationDefaults;
use App\Http\Controllers\Controller;
use App\Repositories\NavigationItemRepository;
use App\Services\NavigationBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class NavigationController extends Controller
{
    public function __construct(
        private readonly NavigationItemRepository $repository,
        private readonly NavigationBuilder $builder,
    ) {
    }

    /**
     * The menu/submenu tree for this tenant and role, seeding it from
     * NavigationDefaults on the tenant's first request if nothing exists yet.
     *
     * industry_code defaults to the product's single current bucket rather
     * than erroring, since the sidebar does not vary by industry today.
     * role_key defaults to the frontend's own lowest-privilege fallback
     * ('member') so a caller that has not yet resolved a role still gets a
     * sidebar rather than an empty one.
     */
    public function index(Request $request, string $tenantId): JsonResponse
    {
        $industryCode = $request->query('industry_code') ?: NavigationDefaults::INDUSTRY_CODE;
        $roleKey = $request->query('role_key') ?: 'member';
        $tenant = $this->tenantId($request);

        $this->repository->ensureSeeded($tenant, $industryCode);

        $tree = $this->builder->build($tenant, $industryCode, $roleKey, [], []);

        return response()->json($tree);
    }

    public function show(Request $request, string $tenantId, string $id): JsonResponse
    {
        $row = $this->repository->find($this->tenantId($request), $id);

        return $row
            ? response()->json($row)
            : response()->json(['error' => 'navigation_item_not_found'], 404);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'industry_code'       => ['required', 'string', 'max:100'],
            'role_key'            => ['required', 'string', 'max:100'],
            'item_key'            => ['required', 'string', 'max:255'],
            'label'               => ['required', 'string', 'max:255'],
            'description'         => ['nullable', 'string'],
            'icon'                => ['nullable', 'string', 'max:255'],
            'route'               => ['nullable', 'string', 'max:500'],
            'parent_id'           => ['nullable', 'string'],
            'sort_order'          => ['nullable', 'integer'],
            'is_visible'          => ['nullable', 'boolean'],
            'required_permission' => ['nullable', 'string', 'max:255'],
            'required_flag'       => ['nullable', 'string', 'max:255'],
            'required_module'     => ['nullable', 'string', 'max:255'],
            'requires_org'        => ['nullable', 'boolean'],
            'is_collapsible'      => ['nullable', 'boolean'],
            'children'            => ['nullable', 'array'],
        ]);

        $data['created_by'] = $this->actorId($request);

        return response()->json($this->repository->create($this->tenantId($request), $data), 201);
    }

    public function update(Request $request, string $tenantId, string $id): JsonResponse
    {
        $data = $request->validate([
            'industry_code'       => ['sometimes', 'string', 'max:100'],
            'role_key'            => ['sometimes', 'string', 'max:100'],
            'item_key'            => ['sometimes', 'string', 'max:255'],
            'label'               => ['sometimes', 'string', 'max:255'],
            'description'         => ['sometimes', 'nullable', 'string'],
            'icon'                => ['sometimes', 'nullable', 'string', 'max:255'],
            'route'               => ['sometimes', 'nullable', 'string', 'max:500'],
            'parent_id'           => ['sometimes', 'nullable', 'string'],
            'sort_order'          => ['sometimes', 'nullable', 'integer'],
            'is_visible'          => ['sometimes', 'nullable', 'boolean'],
            'required_permission' => ['sometimes', 'nullable', 'string', 'max:255'],
            'required_flag'       => ['sometimes', 'nullable', 'string', 'max:255'],
            'required_module'     => ['sometimes', 'nullable', 'string', 'max:255'],
            'requires_org'        => ['sometimes', 'nullable', 'boolean'],
            'is_collapsible'      => ['sometimes', 'nullable', 'boolean'],
            'children'            => ['sometimes', 'nullable', 'array'],
        ]);

        $row = $this->repository->update($this->tenantId($request), $id, $data);

        return $row
            ? response()->json($row)
            : response()->json(['error' => 'navigation_item_not_found'], 404);
    }

    public function destroy(Request $request, string $tenantId, string $id): JsonResponse
    {
        $ok = $this->repository->delete($this->tenantId($request), $id);

        return $ok ? response()->json(['ok' => true]) : response()->json(['error' => 'navigation_item_not_found'], 404);
    }
}
