<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two flags the frontend used to hardcode per view/section:
 *
 * - requires_org: whether the item needs a selected organization before it is
 *   enabled (Sidebar's "Select an organization first" tooltip).
 * - is_collapsible: whether a top-level (section) row renders as a toggleable
 *   group header rather than a static heading (Sidebar's COLLAPSIBLE_SECTIONS).
 * - description: the sub-heading shown on a screen reached from the menu
 *   (Platform Services' page header is the one place this renders today).
 *
 * Moving them onto the row is what lets the menu be edited without a deploy —
 * leaving any one hardcoded in the frontend would mean a "centralized" menu
 * table that still needs a code change for part of its content.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('hpbrain_navigation_items', 'requires_org')) {
            DB::unprepared('ALTER TABLE hpbrain_navigation_items ADD COLUMN requires_org BOOLEAN NOT NULL DEFAULT TRUE AFTER required_module');
        }

        if (! Schema::hasColumn('hpbrain_navigation_items', 'is_collapsible')) {
            DB::unprepared('ALTER TABLE hpbrain_navigation_items ADD COLUMN is_collapsible BOOLEAN NOT NULL DEFAULT FALSE AFTER requires_org');
        }

        if (! Schema::hasColumn('hpbrain_navigation_items', 'description')) {
            DB::unprepared('ALTER TABLE hpbrain_navigation_items ADD COLUMN description TEXT NULL AFTER label');
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('hpbrain_navigation_items', 'description')) {
            DB::unprepared('ALTER TABLE hpbrain_navigation_items DROP COLUMN description');
        }

        if (Schema::hasColumn('hpbrain_navigation_items', 'is_collapsible')) {
            DB::unprepared('ALTER TABLE hpbrain_navigation_items DROP COLUMN is_collapsible');
        }

        if (Schema::hasColumn('hpbrain_navigation_items', 'requires_org')) {
            DB::unprepared('ALTER TABLE hpbrain_navigation_items DROP COLUMN requires_org');
        }
    }
};
