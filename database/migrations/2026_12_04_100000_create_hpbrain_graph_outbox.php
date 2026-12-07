<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 KG/CG — the transactional outbox for SQL-to-Neo4j sync.
 *
 * ADR-008 defers Neo4j; this table does not reopen that decision. It exists
 * so the intelligence-family writers (Signal, Evidence, Case, Hypothesis,
 * Recommendation, Decision, Capability) can start recording "this row needs
 * a graph write" today, inert, the same way hpbrain_event_store existed for
 * months before ProcessLoopEvents drained it. Nothing reads this table until
 * graph.driver=neo4j AND graph.sync.writes_enabled are both set (config/graph.php) —
 * until then, GraphOutbox fills it and nothing drains it, by design.
 *
 * PURELY ADDITIVE. No ALTER on any existing table, no FK onto any of the 171
 * non-hpbrain_ ERP tables this database also holds (DB_DATABASE=hp_erp_17112026,
 * a shared remote server) — this migration only ever creates one new,
 * independently-owned table.
 *
 * SAME SHAPE DISCIPLINE AS hpbrain_event_store (EventPublisher/ProcessLoopEvents):
 * a deterministic, unique idempotency_key so re-enqueuing an unchanged fact is a
 * no-op rather than a duplicate row, and a status column that IS the claim —
 * `WHERE status = 'PENDING'` updated to 'SENT'/'FAILED' is the same
 * read-then-atomic-update pattern ProcessLoopEvents::claim() uses, not a new one.
 *
 * ONE TABLE FOR BOTH NODES AND RELATIONSHIPS, not two. A relationship row
 * cannot be written before its endpoints exist, so GraphDrain must already
 * order node rows before relationship rows within one drain pass; splitting
 * them into separate tables would not remove that ordering requirement, only
 * hide it behind two queries instead of one `kind` filter.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('hpbrain_graph_outbox')) {
            return;
        }

        Schema::create('hpbrain_graph_outbox', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('tenant_id', 36);

            // 'node' | 'relationship'. Not an enum: SQLite (the test driver,
            // phpunit.xml) has no native ENUM, and this project already
            // prefers VARCHAR + application-level validation for that reason
            // (see hpbrain_decisions.status, hpbrain_signals.status above).
            $table->string('kind', 20);

            // Node rows.
            $table->string('label', 64)->nullable();
            $table->string('entity_id', 36)->nullable();

            // Relationship rows.
            $table->string('rel_type', 64)->nullable();
            $table->string('from_label', 64)->nullable();
            $table->string('from_id', 36)->nullable();
            $table->string('to_label', 64)->nullable();
            $table->string('to_id', 36)->nullable();

            // Scalar properties to MERGE onto the node/relationship. Small
            // and display-safe, same contract GraphBuilder::node() already
            // documents for its own $properties argument — never a row dump.
            $table->json('properties')->nullable();

            // md5() of a deterministic natural key (see GraphOutbox), 32
            // hex characters — same reasoning as hpbrain_event_store's own
            // idempotency_key: a raw natural key is long enough to collide
            // under truncation, md5() is not.
            $table->string('idempotency_key', 32)->unique();

            $table->string('status', 20)->default('PENDING');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();

            // created_date/updated_date, not timestamps(): this table is
            // read and written through a BaseRepository subclass
            // (GraphOutboxRepository), and every hpbrain_ table that goes
            // through BaseRepository uses this column pair, not Laravel's
            // default created_at/updated_at.
            $table->timestamp('created_date')->useCurrent();
            $table->timestamp('updated_date')->useCurrent();

            $table->index('tenant_id');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hpbrain_graph_outbox');
    }
};
