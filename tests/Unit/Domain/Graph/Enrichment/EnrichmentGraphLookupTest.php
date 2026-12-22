<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Graph\Enrichment;

use App\Domain\Graph\Enrichment\EnrichmentGraphLookup;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class EnrichmentGraphLookupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('hpbrain_kg_graph_outbox', function (Blueprint $table): void {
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
        });
    }

    public function test_returns_nodes_for_the_requested_tenant_and_label_only(): void
    {
        $this->insertNode('tenant-a', 'Person', 'p-1', ['name' => 'Alice', 'attributes' => ['email' => 'alice@test.example']]);
        $this->insertNode('tenant-a', 'Person', 'p-2', ['name' => 'Bob', 'attributes' => ['email' => 'bob@test.example']]);
        $this->insertNode('tenant-a', 'Organization', 'o-1', ['name' => 'Acme', 'attributes' => []]);
        $this->insertNode('tenant-b', 'Person', 'p-3', ['name' => 'Carol', 'attributes' => ['email' => 'carol@test.example']]);

        $lookup = new EnrichmentGraphLookup();
        $result = $lookup->existingEntities('tenant-a', 'Person');

        $this->assertCount(2, $result);
        $this->assertSame('Alice', $result['Person:p-1']['name']);
        $this->assertSame('alice@test.example', $result['Person:p-1']['attributes']['email']);
        $this->assertArrayNotHasKey('Person:p-3', $result, 'must not leak tenant-b rows into tenant-a');
        $this->assertArrayNotHasKey('Organization:o-1', $result, 'must filter by label too');
    }

    public function test_returns_empty_array_when_the_outbox_table_is_missing(): void
    {
        Schema::drop('hpbrain_kg_graph_outbox');

        $lookup = new EnrichmentGraphLookup();

        $this->assertSame([], $lookup->existingEntities('tenant-a', 'Person'));
    }

    public function test_returns_empty_array_when_no_rows_match(): void
    {
        $lookup = new EnrichmentGraphLookup();

        $this->assertSame([], $lookup->existingEntities('tenant-nonexistent', 'Person'));
    }

    /**
     * @param  array{name: string, attributes: array<string, mixed>}  $properties
     */
    private function insertNode(string $tenantId, string $label, string $entityId, array $properties): void
    {
        DB::table('hpbrain_kg_graph_outbox')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'tenant_id' => $tenantId,
            'kind' => 'node',
            'label' => $label,
            'entity_id' => $entityId,
            'properties' => json_encode($properties, JSON_THROW_ON_ERROR),
            'idempotency_key' => md5("node:{$tenantId}:{$label}:{$entityId}"),
            'status' => 'SENT',
            'created_date' => now(),
            'updated_date' => now(),
        ]);
    }
}
