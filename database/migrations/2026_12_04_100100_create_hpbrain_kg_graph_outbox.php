<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 KG/CG — the real table, under its real name.
 *
 * 2026_12_04_100000_create_hpbrain_graph_outbox.php (this feature's first
 * migration, already run against hp_erp_17112026) found a table already
 * named `hpbrain_graph_outbox` on the live database — a different,
 * unrelated schema (event_type/source_table/source_version/payload/
 * payload_hash/available_at/claimed_at/claimed_by/processed_at), 0 rows,
 * created by no migration or code this repository's git history (any
 * branch) has ever recorded. That migration's own `Schema::hasTable()`
 * guard did exactly its job: it skipped creating anything rather than
 * colliding with whatever that table is, so nothing was overwritten.
 *
 * NOT EDITING THAT MIGRATION — same rule
 * 2026_10_10_120100_add_eb_person_to_cross_product_identity_links.php's
 * own docblock states: "the project's rule against altering an
 * already-shipped migration in place." It already ran, correctly did
 * nothing, and stays exactly as it is — accurate history of an attempt
 * that found a conflict.
 *
 * `hpbrain_kg_graph_outbox` — not `hpbrain_graph_outbox` — is this
 * feature's real table from here on. GraphOutbox, GraphDrain,
 * ReconcileGraphOutbox and BackfillGraphOutbox all reference it by this
 * name; the earlier migration's attempted name is retired, unused.
 *
 * Schema is otherwise identical to the original attempt — see that file's
 * own docblock for the column-by-column reasoning.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('hpbrain_kg_graph_outbox')) {
            return;
        }

        Schema::create('hpbrain_kg_graph_outbox', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('tenant_id', 36);
            $table->string('kind', 20);
            $table->string('label', 64)->nullable();
            $table->string('entity_id', 36)->nullable();
            $table->string('rel_type', 64)->nullable();
            $table->string('from_label', 64)->nullable();
            $table->string('from_id', 36)->nullable();
            $table->string('to_label', 64)->nullable();
            $table->string('to_id', 36)->nullable();
            $table->json('properties')->nullable();
            $table->string('idempotency_key', 32)->unique();
            $table->string('status', 20)->default('PENDING');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('created_date')->useCurrent();
            $table->timestamp('updated_date')->useCurrent();

            $table->index('tenant_id');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_kg_graph_outbox');
    }
};
