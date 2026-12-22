<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\Enrichment\QuarantineRepository;
use App\Domain\Graph\Enrichment\QuarantineReviewService;
use App\Domain\Graph\Sync\GraphOutbox;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

final class GraphEnrichmentQuarantineTest extends TestCase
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

    public function test_persistent_quarantine_creation_duplicate_suppression_and_tenant_isolation(): void
    {
        $repo = new QuarantineRepository();

        $record = [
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
        ];

        $repo->recordAmbiguous($record);
        $repo->recordAmbiguous($record); // Duplicate suppressed

        $pendingK12 = $repo->listPending('tenant-k12');
        $this->assertCount(1, $pendingK12);
        $this->assertCount(0, $repo->listPending('tenant-eb'));
    }

    public function test_approve_dispatches_to_outbox_and_prevents_re_approval(): void
    {
        $repo = new QuarantineRepository();
        $review = new QuarantineReviewService($repo, new GraphOutbox());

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

        $approved = $review->approve('tenant-k12', $id, 'admin-1', 'stu-1', true, 'Verified SIS ID');
        $this->assertSame('approved', $approved['status']);
        $this->assertSame('admin-1', $approved['reviewed_by']);
        $this->assertSame(1, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-k12')->where('entity_id', 'stu-1')->count());

        $this->expectException(InvalidArgumentException::class);
        $review->approve('tenant-k12', $id, 'admin-1', 'stu-1', true);
    }

    public function test_reject_and_unauthorized_review_protection(): void
    {
        $repo = new QuarantineRepository();
        $review = new QuarantineReviewService($repo, new GraphOutbox());

        $id = $repo->recordAmbiguous([
            'tenant_id' => 'tenant-g2g',
            'domain_context' => 'G2G',
            'entity' => [
                'label' => 'Person',
                'external_id' => 'off-9',
                'name' => 'A. Kumar',
                'attributes' => [],
            ],
            'candidates' => [
                ['key' => 'Person:off-1', 'score' => 0.88, 'reason' => 'fuzzy_name'],
                ['key' => 'Person:off-2', 'score' => 0.87, 'reason' => 'fuzzy_name'],
            ],
            'provenance' => ['source_type' => 'document', 'source_id' => 'doc-1'],
        ]);

        try {
            $review->reject('tenant-g2g', $id, 'user-1', false);
            $this->fail('Expected RuntimeException for unauthorized review');
        } catch (RuntimeException) {
            // expected
        }

        $rejected = $review->reject('tenant-g2g', $id, 'steward-1', true, 'False positive');
        $this->assertSame('rejected', $rejected['status']);
        $this->assertSame(0, DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', 'tenant-g2g')->count());
    }
}
