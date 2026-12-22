<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\Enrichment\QuarantineRepository;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

final class GraphQuarantineApiTest extends TestCase
{
    use BuildsBrainSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();

        Schema::create('hpbrain_kg_enrichment_quarantine', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 36);
            $table->string('domain_context', 32);
            $table->char('dedup_hash', 64);
            $table->string('entity_label', 64);
            $table->string('external_id', 128);
            $table->text('entity_name');
            $table->json('entity_attributes');
            $table->decimal('confidence', 5, 4)->nullable();
            $table->json('candidates');
            $table->json('provenance');
            $table->string('status', 24)->default('pending');
            $table->string('quarantine_reason', 40)->nullable()->default('ambiguous_match');
            $table->string('reviewed_by', 36)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->unique(['tenant_id', 'dedup_hash']);
        });
    }

    public function test_unauthenticated_user_is_rejected(): void
    {
        $this->getJson('/api/v1/graph/tenant-k12/quarantine')->assertStatus(401);
    }

    public function test_authenticated_tenant_user_can_list_show_approve_and_reject(): void
    {
        $mockGraph = $this->createMock(\App\Domain\Graph\GraphQueryPort::class);
        $mockGraph->method('detail')->willReturn(['id' => 'stu-1', 'domain_context' => 'K-12']);
        app()->instance(\App\Domain\Graph\GraphQueryPort::class, $mockGraph);

        $user = new GenericUser(['id' => 'admin-1', 'tenant_id' => 'tenant-k12', 'email' => 'admin@k12.test']);

        $repo = new QuarantineRepository();
        $id = $repo->recordAmbiguous([
            'tenant_id' => 'tenant-k12',
            'domain_context' => 'K-12',
            'entity' => [
                'label' => 'Student',
                'external_id' => 'stu-999',
                'name' => 'Jonathan Smith',
                'attributes' => ['grade' => '10'],
            ],
            'candidates' => [
                ['key' => 'Student:stu-1', 'score' => 0.91, 'reason' => 'fuzzy_name'],
                ['key' => 'Student:stu-2', 'score' => 0.89, 'reason' => 'fuzzy_name'],
            ],
            'provenance' => ['source_type' => 'connector', 'source_id' => 'sis-1'],
        ]);

        $this->actingAs($user)
            ->withoutMiddleware()
            ->getJson('/api/v1/graph/tenant-k12/quarantine')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($user)
            ->withoutMiddleware()
            ->getJson("/api/v1/graph/tenant-k12/quarantine/{$id}")
            ->assertOk()
            ->assertJsonPath('data.id', $id);

        // Approve ignores client-supplied reviewer_id and uses auth()->id()
        $this->actingAs($user)
            ->withoutMiddleware()
            ->postJson("/api/v1/graph/tenant-k12/quarantine/{$id}/approve", [
                'target_entity_id' => 'stu-1',
                'reviewer_id' => 'spoofed-reviewer',
                'notes' => 'Verified',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.reviewed_by', 'admin-1');

        $this->assertSame(1, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-k12')->where('entity_id', 'stu-1')->count());

        // Repeated approval is rejected (422)
        $this->actingAs($user)
            ->withoutMiddleware()
            ->postJson("/api/v1/graph/tenant-k12/quarantine/{$id}/approve", [
                'target_entity_id' => 'stu-1',
            ])
            ->assertStatus(422);
    }

    public function test_target_entity_existence_and_domain_validation_with_graph_query_port(): void
    {
        $mockGraph = $this->createMock(\App\Domain\Graph\GraphQueryPort::class);
        $mockGraph->method('detail')->willReturnMap([
            ['tenant-k12', 'Student', 'missing-id', null],
            ['tenant-k12', 'Student', 'eb-stu-1', ['id' => 'eb-stu-1', 'domain_context' => 'EB']],
            ['tenant-k12', 'Student', 'stu-1', ['id' => 'stu-1', 'domain_context' => 'K-12']],
        ]);
        app()->instance(\App\Domain\Graph\GraphQueryPort::class, $mockGraph);

        $user = new GenericUser(['id' => 'admin-1', 'tenant_id' => 'tenant-k12', 'email' => 'admin@k12.test']);
        $repo = new QuarantineRepository();
        $id = $repo->recordAmbiguous([
            'tenant_id' => 'tenant-k12',
            'domain_context' => 'K-12',
            'entity' => ['label' => 'Student', 'external_id' => 'stu-999', 'name' => 'Jonathan Smith', 'attributes' => []],
            'candidates' => [['key' => 'Student:stu-1', 'score' => 0.91, 'reason' => 'fuzzy_name']],
            'provenance' => ['source_type' => 'connector', 'source_id' => 'sis-1'],
        ]);

        // Missing target -> 422
        $this->actingAs($user)->withoutMiddleware()
            ->postJson("/api/v1/graph/tenant-k12/quarantine/{$id}/approve", ['target_entity_id' => 'missing-id'])
            ->assertStatus(422);

        // Cross-domain target -> 422
        $this->actingAs($user)->withoutMiddleware()
            ->postJson("/api/v1/graph/tenant-k12/quarantine/{$id}/approve", ['target_entity_id' => 'eb-stu-1'])
            ->assertStatus(422);

        // Valid same-tenant, same-domain target -> 200
        $this->actingAs($user)->withoutMiddleware()
            ->postJson("/api/v1/graph/tenant-k12/quarantine/{$id}/approve", ['target_entity_id' => 'stu-1'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
    }
}
