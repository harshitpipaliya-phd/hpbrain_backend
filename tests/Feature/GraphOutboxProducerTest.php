<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Graph\Sync\GraphOutbox;
use App\Repositories\SignalRepository;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Phase 1 KG/CG — GraphOutbox, the producer half of the SQL-to-Neo4j sync
 * pipeline (hpbrain_kg_graph_outbox). Proves the two properties the whole
 * pipeline depends on: writing a real row enqueues exactly one real fact,
 * and re-enqueuing the same fact is idempotent rather than a duplicate.
 */
final class GraphOutboxProducerTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-outbox';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
    }

    public function test_writing_a_signal_enqueues_exactly_one_node_fact(): void
    {
        $row = app(SignalRepository::class)->insert([
            'tenant_id'      => self::TENANT,
            'org_id'         => 'org-1',
            'source'         => 'test',
            'classification' => 'attendance',
            'priority'       => 'normal',
            'severity'       => 'low',
            'status'         => 'new',
            'created_by'     => 'system',
        ]);

        $outbox = DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', self::TENANT)->get();

        self::assertCount(1, $outbox);
        $fact = $outbox->first();
        self::assertSame('node', $fact->kind);
        self::assertSame('Signal', $fact->label);
        self::assertSame($row['id'], $fact->entity_id);
        self::assertSame('PENDING', $fact->status);

        $properties = json_decode((string) $fact->properties, true);
        self::assertSame('attendance', $properties['classification']);
        self::assertSame('new', $properties['status']);
    }

    public function test_re_enqueuing_the_same_fact_is_idempotent_not_duplicated(): void
    {
        $outbox = app(GraphOutbox::class);
        $id = Uuid::uuid4()->toString();

        $outbox->node(self::TENANT, 'Signal', $id, ['status' => 'new']);
        $outbox->node(self::TENANT, 'Signal', $id, ['status' => 'triaged']);

        $rows = DB::table('hpbrain_kg_graph_outbox')
            ->where('tenant_id', self::TENANT)->where('entity_id', $id)->get();

        self::assertCount(1, $rows, 're-enqueuing the same node must update the one row, never insert a second');
        self::assertSame('triaged', json_decode((string) $rows->first()->properties, true)['status']);
    }

    public function test_an_unknown_label_is_refused_before_anything_is_written(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(GraphOutbox::class)->node(self::TENANT, 'NotARealLabel', Uuid::uuid4()->toString(), []);
    }

    public function test_a_relationship_between_two_known_labels_is_enqueued(): void
    {
        $signalId = Uuid::uuid4()->toString();
        $evidenceId = Uuid::uuid4()->toString();

        app(GraphOutbox::class)->relationship(self::TENANT, 'supported_by', 'Signal', $signalId, 'Evidence', $evidenceId);

        $fact = DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', self::TENANT)->first();

        self::assertSame('relationship', $fact->kind);
        self::assertSame('supported_by', $fact->rel_type);
        self::assertSame('Signal', $fact->from_label);
        self::assertSame($signalId, $fact->from_id);
        self::assertSame('Evidence', $fact->to_label);
        self::assertSame($evidenceId, $fact->to_id);
    }
}
