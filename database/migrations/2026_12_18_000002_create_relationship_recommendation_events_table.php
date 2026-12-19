<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relationship_recommendation_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('recommendation_id')->index();
            $table->string('tenant_id', 64)->index();
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->string('actor_id', 128);
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('recommendation_id')
                ->references('id')
                ->on('relationship_recommendations')
                ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relationship_recommendation_events');
    }
};
