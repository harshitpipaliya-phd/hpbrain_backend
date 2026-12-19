<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relationship_recommendations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 64)->index();
            $table->string('source_label', 64);
            $table->string('source_id', 128);
            $table->string('target_label', 64);
            $table->string('target_id', 128);
            $table->string('relationship_type', 64);
            $table->string('status', 32)->default('DISCOVERED')->index();
            $table->decimal('confidence', 5, 4)->default(0);
            $table->boolean('evidence_valid')->default(false);
            $table->json('evidence_ids');
            $table->json('contradictions');
            $table->string('reviewed_by', 128)->nullable();
            $table->text('review_reason')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('promoted_at')->nullable()->index();
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'source_label', 'source_id', 'target_label', 'target_id', 'relationship_type'],
                'rel_rec_tenant_edge_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relationship_recommendations');
    }
};
