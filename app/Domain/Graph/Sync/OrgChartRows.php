<?php

declare(strict_types=1);

namespace App\Domain\Graph\Sync;

use App\Domain\Universal\EntityResolver;
use App\Domain\Universal\ResolvedSource;
use App\Domain\Universal\SourceSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Turns an org-chart row (Organization/Department/Person) into the same
 * {rows, properties} shape IntelligenceFamilyRows gives for its seven
 * Brain-owned tables, so BackfillGraphOutbox and ReconcileGraphOutbox can
 * walk both families with one loop.
 *
 * WHY A SEPARATE CLASS, NOT AN ADDITION TO IntelligenceFamilyRows.
 * IntelligenceFamilyRows::table() returns one static hpbrain_* table name
 * per label — these three entities have no such constant. Which table backs
 * 'Person' is a per-tenant mapping row, resolved through EntityResolver
 * exactly like every live write path already does (PersonController,
 * DepartmentController, OrganizationRepository). These are the institute's
 * own ERP tables, not Brain-owned ones — see OrganizationRepository's own
 * docblock ("Organizations are NOT owned by the Brain").
 *
 * PROPERTIES ARE UNIVERSAL FIELD NAMES, NEVER PHYSICAL COLUMN NAMES — the
 * same discipline the live write-path hooks (PersonController::store(),
 * DepartmentController::store(), OrganizationController::update()) already
 * follow, so a node's properties mean the same thing regardless of which
 * ERP table backs it for a given tenant.
 */
final class OrgChartRows
{
    /** Graph label => universal entity name EntityResolver knows it by. */
    private const UNIVERSAL_ENTITY = [
        'Organization' => 'Organization',
        'Department'   => 'OrganizationUnit',
        'Person'       => 'Person',
    ];

    /** @return array<int, string> every org-chart label */
    public static function labels(): array
    {
        return array_keys(self::UNIVERSAL_ENTITY);
    }

    public static function isOrgChartLabel(string $label): bool
    {
        return isset(self::UNIVERSAL_ENTITY[$label]);
    }

    private static function universalEntity(string $label): string
    {
        return self::UNIVERSAL_ENTITY[$label]
            ?? throw new InvalidArgumentException("OrgChartRows given non-org-chart label \"{$label}\".");
    }

    public function source(EntityResolver $resolver, string $tenantId, string $label): ResolvedSource
    {
        return $resolver->resolve($tenantId, self::universalEntity($label));
    }

    /**
     * Every row this tenant's mapped source currently has for one label.
     *
     * Organization is always exactly one row per tenant — its tenantKey IS
     * the tenant's own id, per OrganizationRepository's docblock — the other
     * two are the ordinary one-tenant-many-rows case.
     */
    public function rows(ResolvedSource $source, string $tenantId): Collection
    {
        return DB::table($source->table)->where($source->tenantKey, $tenantId)->get();
    }

    /** The row's own id — its resolved primary key's value, as a string. */
    public function idOf(ResolvedSource $source, object $row): string
    {
        return (string) $row->{$source->primaryKey};
    }

    /** @return array<int, string> the universal fields this label's node carries */
    private function fieldsFor(string $label): array
    {
        return match ($label) {
            'Organization' => ['name', 'code', 'industry'],
            'Department'   => ['name', 'description'],
            'Person'       => ['firstName', 'lastName', 'email', 'phone', 'status'],
            default        => throw new InvalidArgumentException("OrgChartRows given non-org-chart label \"{$label}\"."),
        };
    }

    /** @return array<string, mixed> universal field name => value, skipping fields this tenant's table has no column for */
    public function properties(SourceSchema $schema, ResolvedSource $source, object $row, string $label): array
    {
        $usable = $schema->usable($source, $this->fieldsFor($label));
        $properties = [];

        foreach ($usable as $universal => $column) {
            $properties[$universal] = $row->{$column} ?? null;
        }

        return $properties;
    }
}
