<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Ai\AiProvider;
use App\Domain\Ai\AiRequest;
use App\Domain\Ai\AiResponse;
use App\Domain\Signals\EvidenceProvenance;
use App\Support\Jwt;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/** Tenant-leak, provenance honesty and provider-test checks. SQLite in-memory only. */
final class HardeningBatchTest extends TestCase
{
    use BuildsBrainSchema;

    private const A = 'tenant-hb-a';
    private const B = 'tenant-hb-b';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
    }

    private function auth(string $tenant = self::A): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-hb', 'tenantId' => $tenant, 'role' => 'admin',
        ])];
    }

    private function event(string $id, string $tenant): void
    {
        DB::table('hpbrain_event_store')->insert([
            'id' => $id, 'type' => 't', 'tenant_id' => $tenant, 'entity_type' => 'x',
            'entity_id' => $id, 'actor_id' => 'a', 'payload' => '{}', 'idempotency_key' => substr($id, 0, 36),
            'created_at' => '2026-01-01 00:00:00',
        ]);
    }

    /** @test */
    public function event_health_counts_are_scoped_to_the_token_tenant(): void
    {
        $this->event('ev-a-1', self::A);
        $this->event('ev-b-1', self::B);
        $this->event('ev-b-2', self::B);
        DB::table('hpbrain_dead_letter_queue')->insert([
            'id' => 'dl-b', 'event_id' => 'ev-b-1', 'consumer_name' => 'c', 'error_message' => 'x',
        ]);

        $json = $this->withHeaders($this->auth())->getJson('/api/v1/observability/health/events')
            ->assertOk()->json();

        self::assertSame(1, $json['details']['eventCount']);
        self::assertSame(0, $json['details']['deadLetters']);
    }

    /** @test */
    public function creating_records_with_a_foreign_body_tenant_is_rejected(): void
    {
        foreach ([
            'evidence'        => ['signalId' => str_repeat('a', 36), 'source' => 'erp', 'content' => ['k' => 'v'],
                'provenance' => ['source' => 'erp', 'ts' => '2026-01-01T00:00:00Z', 'confidence' => 0.5]],
            'recommendations' => ['reasoningStepId' => str_repeat('a', 36), 'category' => 'watch',
                'title' => 'A title', 'priority' => 'low', 'confidence' => 0.5],
            'decisions'       => ['recommendationId' => str_repeat('a', 36), 'rationale' => 'long enough rationale'],
        ] as $path => $body) {
            $res = $this->withHeaders($this->auth())
                ->postJson('/api/v1/'.$path, ['tenantId' => self::B] + $body);

            self::assertContains($res->status(), [400, 422], $path);
            self::assertStringContainsString('tenant_mismatch', $res->getContent(), $path);
        }
    }

    /** @test */
    public function evidence_provenance_uses_source_time_and_completeness(): void
    {
        $full = EvidenceProvenance::build(
            ['source' => 'erp.t', 'recordId' => '1', 'name' => 'A', 'updatedAt' => '2026-03-01 10:00:00', 'issue' => 'i'],
            'erp.t',
        );
        self::assertSame('2026-03-01T10:00:00Z', $full['provenance']['ts']);
        self::assertSame('2026-03-01T10:00:00Z', $full['provenance']['observedAt']);
        self::assertNotSame($full['provenance']['ts'], $full['provenance']['ingestedAt']);
        self::assertSame(1.0, $full['confidence']);

        $sparse = EvidenceProvenance::build(['source' => 'erp.t', 'a' => null, 'b' => '', 'c' => 'x', 'd' => null], 'erp.t');
        self::assertNull($sparse['provenance']['observedAt']);
        self::assertSame($sparse['provenance']['ingestedAt'], $sparse['provenance']['ts']);
        self::assertSame(0.25, $sparse['confidence']);
    }

    private function provider(string $type): string
    {
        $id = 'prov-'.$type;
        DB::table('hpbrain_ai_providers')->insert([
            'id' => $id, 'tenant_id' => self::A, 'provider_name' => 'P', 'provider_type' => $type,
            'config' => '{}', 'is_active' => true, 'priority' => 0, 'created_by' => 't',
            'created_date' => '2026-01-01 00:00:00', 'updated_date' => '2026-01-01 00:00:00',
        ]);

        return $id;
    }

    /** @test */
    public function provider_test_makes_a_real_call_through_the_bound_driver(): void
    {
        config(['brain.ai.provider' => 'deepseek']);
        $fake = new class implements AiProvider {
            public int $calls = 0;
            public function complete(AiRequest $request): AiResponse
            {
                $this->calls++;
                throw new \RuntimeException('boom secret detail');
            }
        };
        $this->app->instance(AiProvider::class, $fake);
        $id = $this->provider('deepseek');

        $res = $this->withHeaders($this->auth())->postJson('/api/v1/ai/providers/'.self::A.'/'.$id.'/test')->assertOk();

        self::assertSame(1, $fake->calls);
        self::assertSame('failed', $res->json('status'));
        self::assertStringNotContainsString('secret', $res->getContent());
    }

    /** @test */
    public function provider_test_reports_not_tested_when_it_cannot_contact_the_provider(): void
    {
        config(['brain.ai.provider' => 'deepseek']);
        $id = $this->provider('gemini');

        $this->withHeaders($this->auth())->postJson('/api/v1/ai/providers/'.self::A.'/'.$id.'/test')
            ->assertOk()->assertJsonPath('status', 'not_tested');
    }
}
