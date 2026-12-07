<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Ai\AiProvider;
use App\Domain\Ai\Providers\NullAiProvider;
use App\Domain\Verbs\ExplainVerb;
use App\Domain\Verbs\RecommendVerb;
use App\Support\Jwt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Ramsey\Uuid\Uuid;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

final class ReasoningOwnershipAndGatingTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-alpha';
    private const OTHER = 'tenant-beta';
    private const USER = 'user-analyst';

    private string $signalId;
    private string $evidenceId;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->buildBrainSchema();
        config(['brain.ai.provider' => 'null']);
        (new \Database\Seeders\PromptTemplateSeeder())->run();

        $this->signalId = $this->signal(self::TENANT);
        $this->evidenceId = Uuid::uuid4()->toString();
        DB::table('hpbrain_evidence')->insert([
            'id' => $this->evidenceId, 'tenant_id' => self::TENANT, 'signal_id' => $this->signalId,
            'source' => 'x', 'content' => json_encode(['n' => 1]),
            'provenance' => json_encode(['source' => 'ERP', 'ts' => '2026-07-20T09:00:00Z', 'confidence' => 0.8]),
            'confidence' => 0.8, 'hash' => str_repeat('a', 64), 'created_by' => self::USER,
            'created_date' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    private function signal(string $tenant): string
    {
        $id = Uuid::uuid4()->toString();
        DB::table('hpbrain_signals')->insert([
            'id' => $id, 'tenant_id' => $tenant, 'org_id' => 'org-1', 'source' => 'ledger',
            'classification' => 'Finance', 'severity' => 'high', 'created_by' => self::USER,
            'created_date' => now()->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    private function caseRow(string $tenant): string
    {
        $id = Uuid::uuid4()->toString();
        DB::table('hpbrain_cases')->insert([
            'id' => $id, 'tenant_id' => $tenant, 'title' => 'c', 'status' => 'open',
            'created_by' => self::USER, 'created_date' => now()->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => self::USER, 'tenantId' => self::TENANT, 'role' => 'analyst',
        ])];
    }

    private function bind(array $claims): void
    {
        $this->app->instance(AiProvider::class, new NullAiProvider(content: json_encode(['claims' => $claims])));
        $this->app->forgetInstance(\App\Domain\Ai\AiGateway::class);
    }

    private function claim(array $extra = []): array
    {
        return $extra + [
            'title' => 'Do the thing', 'category' => 'investigate', 'priority' => 'high',
            'confidence' => 0.7, 'rationale' => 'r', 'evidenceRefs' => [$this->evidenceId],
        ];
    }

    public function test_reasoning_for_a_foreign_signal_is_404_and_writes_nothing(): void
    {
        $foreign = $this->signal(self::OTHER);

        $this->postJson('/api/v1/reasoning', ['signalId' => $foreign, 'description' => 'd'], $this->auth())
            ->assertStatus(404);
        $this->postJson('/api/v1/reasoning', ['signalId' => Uuid::uuid4()->toString(), 'description' => 'd'], $this->auth())
            ->assertStatus(404);

        self::assertSame(0, DB::table('hpbrain_reasoning_steps')->count());
    }

    public function test_reasoning_with_a_foreign_case_is_404(): void
    {
        $this->postJson('/api/v1/reasoning', [
            'signalId' => $this->signalId, 'caseId' => $this->caseRow(self::OTHER), 'description' => 'd',
        ], $this->auth())->assertStatus(404);

        self::assertSame(0, DB::table('hpbrain_reasoning_steps')->count());
    }

    public function test_reasoning_without_evidence_is_undetermined_and_writes_no_step(): void
    {
        $bare = $this->signal(self::TENANT);

        $this->postJson('/api/v1/reasoning', ['signalId' => $bare, 'description' => 'd'], $this->auth())
            ->assertStatus(422)->assertJson(['state' => 'UNDETERMINED']);

        self::assertSame(0, DB::table('hpbrain_reasoning_steps')->count());
    }

    public function test_hypothesis_for_a_foreign_case_is_404(): void
    {
        $this->postJson('/api/v1/hypotheses', [
            'caseId' => $this->caseRow(self::OTHER), 'statement' => 's', 'rootCauseFamily' => config('brain.root_cause_families')[0],
        ], $this->auth())->assertStatus(404);

        self::assertSame(0, DB::table('hpbrain_hypotheses')->count());
    }

    public function test_recommend_and_explain_http_404_for_a_phantom_signal(): void
    {
        $phantom = Uuid::uuid4()->toString();

        foreach (['recommend', 'explain'] as $verb) {
            $this->postJson('/api/v1/reasoning-engine/'.self::TENANT.'/'.$verb, ['signalId' => $phantom], $this->auth())
                ->assertStatus(404);
        }
    }

    public function test_verbs_on_a_phantom_signal_are_undetermined_with_no_writes_or_model_call(): void
    {
        $this->bind([$this->claim()]);
        $phantom = Uuid::uuid4()->toString();

        $r = app(RecommendVerb::class)->run(self::TENANT, $phantom, self::USER, 'analyst');
        $e = app(ExplainVerb::class)->run(self::TENANT, $phantom, self::USER, 'analyst');

        self::assertTrue($r->isUndetermined());
        self::assertTrue($e->isUndetermined());
        self::assertSame(0, DB::table('hpbrain_recommendations')->count());
        self::assertSame(0, DB::table('hpbrain_ai_executions')->count());
        self::assertSame(0, DB::table('hpbrain_event_store')->count());
    }

    public function test_nothing_is_written_when_the_sufficiency_gate_fails(): void
    {
        // Evidence-grounded claims exist, but no hypothesis/frame completeness is
        // faked: drop every claim and the run is UNDETERMINED with zero rows.
        $this->bind([$this->claim(['category' => 'bogus'])]);

        $r = app(RecommendVerb::class)->run(self::TENANT, $this->signalId, self::USER, 'analyst');

        self::assertTrue($r->isUndetermined());
        self::assertSame(0, DB::table('hpbrain_recommendations')->count());
        self::assertSame(0, DB::table('hpbrain_kg_graph_outbox')->count());
    }

    public function test_an_unknown_eso_id_is_rejected(): void
    {
        $this->bind([$this->claim(['category' => 'intervene', 'esoId' => Uuid::uuid4()->toString()])]);

        $r = app(RecommendVerb::class)->run(self::TENANT, $this->signalId, self::USER, 'analyst');

        self::assertTrue($r->isUndetermined());
        self::assertContains('eso_not_found', $r->gaps);
        self::assertSame(0, DB::table('hpbrain_recommendations')->count());
    }

    public function test_an_eso_of_another_tenant_is_rejected_and_a_valid_one_is_stored(): void
    {
        $foreignEso = Uuid::uuid4()->toString();
        $ownEso = Uuid::uuid4()->toString();
        foreach ([[$foreignEso, self::OTHER], [$ownEso, self::TENANT]] as [$id, $tenant]) {
            DB::table('hpbrain_eso_definitions')->insert([
                'id' => $id, 'tenant_id' => $tenant, 'eso_code' => 'E-'.substr($id, 0, 4), 'name' => 'n',
            ]);
        }

        $this->bind([$this->claim(['category' => 'intervene', 'esoId' => $foreignEso])]);
        self::assertTrue(app(RecommendVerb::class)->run(self::TENANT, $this->signalId, self::USER, 'analyst')->isUndetermined());
        self::assertSame(0, DB::table('hpbrain_recommendations')->count());

        $this->bind([$this->claim(['category' => 'intervene', 'esoId' => $ownEso])]);
        $r = app(RecommendVerb::class)->run(self::TENANT, $this->signalId, self::USER, 'analyst');

        self::assertFalse($r->isUndetermined(), 'gaps: '.implode(',', $r->gaps));
        self::assertSame($ownEso, DB::table('hpbrain_recommendations')->value('eso_id'));
    }
}
