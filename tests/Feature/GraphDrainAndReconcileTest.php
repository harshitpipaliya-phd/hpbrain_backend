<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Phase 1 KG/CG — graph:drain and graph:reconcile against the default
 * installation (graph.driver=mysql, graph.sync.writes_enabled=false, per
 * config/graph.php and this suite's own phpunit.xml env). Proves the
 * specific claim the whole sync pipeline's safety rests on: both commands
 * are no-ops against real Neo4j today, and that is a deliberate, observable
 * behaviour — not merely "nothing crashed".
 */
final class GraphDrainAndReconcileTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-drain';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
    }

    private function seedPendingNode(): string
    {
        $id = Uuid::uuid4()->toString();

        DB::table('hpbrain_kg_graph_outbox')->insert([
            'id'              => Uuid::uuid4()->toString(),
            'tenant_id'       => self::TENANT,
            'kind'            => 'node',
            'label'           => 'Signal',
            'entity_id'       => $id,
            'properties'      => json_encode(['status' => 'new']),
            'idempotency_key' => md5('node:'.self::TENANT.':Signal:'.$id),
            'status'          => 'PENDING',
            'attempts'        => 0,
            'created_date'    => now()->format('Y-m-d H:i:s'),
            'updated_date'    => now()->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    public function test_drain_is_a_documented_noop_with_neo4j_inactive(): void
    {
        $this->seedPendingNode();

        $this->artisan('graph:drain', ['--once' => true])
            ->expectsOutputToContain('skipped (disabled)')
            ->assertExitCode(0);

        self::assertSame(
            'PENDING',
            DB::table('hpbrain_kg_graph_outbox')->where('tenant_id', self::TENANT)->value('status'),
            'a no-op drain must never touch an outbox row',
        );
    }

    public function test_reconcile_reports_the_backlog_and_skips_the_neo4j_diff(): void
    {
        $this->seedPendingNode();
        $this->seedPendingNode();

        $this->artisan('graph:reconcile')
            ->expectsOutputToContain('graph.driver is not neo4j')
            ->assertExitCode(0);
    }

    public function test_reconcile_runs_cleanly_with_an_empty_outbox(): void
    {
        $this->artisan('graph:reconcile')
            ->expectsOutputToContain('hpbrain_kg_graph_outbox is empty')
            ->assertExitCode(0);
    }

    /**
     * Reproduces, as a committed test, the exact failure mode
     * storage/logs/drain_full.out and drain_full2.out recorded live: a claim
     * (status=SENDING) abandoned by a process that never got to resolve it.
     * releaseStaleClaims() is the fix — it must reset a claim stale beyond
     * its threshold back to PENDING, on the very next enabled drain(), with
     * no operator intervention and no separate script.
     */
    public function test_a_stale_sending_claim_is_released_but_a_fresh_one_is_left_alone(): void
    {
        config(['graph.driver' => 'neo4j', 'graph.sync.writes_enabled' => true]);

        $stale = Uuid::uuid4()->toString();
        $fresh = Uuid::uuid4()->toString();

        DB::table('hpbrain_kg_graph_outbox')->insert([
            [
                'id' => $stale, 'tenant_id' => self::TENANT, 'kind' => 'node', 'label' => 'Signal',
                'entity_id' => Uuid::uuid4()->toString(), 'properties' => json_encode([]),
                'idempotency_key' => md5('stale-'.$stale), 'status' => 'SENDING', 'attempts' => 0,
                'created_date' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
                'updated_date' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
            ],
            [
                'id' => $fresh, 'tenant_id' => self::TENANT, 'kind' => 'node', 'label' => 'Signal',
                'entity_id' => Uuid::uuid4()->toString(), 'properties' => json_encode([]),
                'idempotency_key' => md5('fresh-'.$fresh), 'status' => 'SENDING', 'attempts' => 0,
                'created_date' => now()->format('Y-m-d H:i:s'),
                'updated_date' => now()->format('Y-m-d H:i:s'),
            ],
        ]);

        $result = app(\App\Domain\Graph\Sync\GraphDrain::class)->drain();

        self::assertSame(
            'PENDING',
            DB::table('hpbrain_kg_graph_outbox')->where('id', $stale)->value('status'),
            'a claim abandoned for longer than the stale threshold must self-heal back to PENDING',
        );
        self::assertSame(
            'SENDING',
            DB::table('hpbrain_kg_graph_outbox')->where('id', $fresh)->value('status'),
            'a claim still within the stale threshold is presumed in-flight, not abandoned',
        );
        // phpunit.xml blanks NEO4J_URI, so the freed stale row is picked up
        // in this SAME drain() call, attempted, and hits GraphUnavailableException
        // — which is exactly why it ends up back at PENDING above rather than
        // staying SENDING or advancing to SENT.
        self::assertSame('graph_unavailable', $result['skipped'] ?? null);
    }
}
