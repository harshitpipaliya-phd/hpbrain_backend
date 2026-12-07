<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Ai\AiGateway;
use App\Domain\Ai\AiProvider;
use App\Domain\Ai\AiRequest;
use App\Domain\Ai\AiResponse;
use App\Domain\Events\LoopEvent;
use App\Domain\Learning\MemoryGrounding;
use App\Services\AiProviderRegistry;
use App\Support\Jwt;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Ramsey\Uuid\Uuid;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Audit fixes for the outcome -> learning -> memory half of the loop. SQLite
 * in-memory only (phpunit.xml).
 */
final class LearningLoopHardeningTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-hardening';
    private const USER   = 'user-admin';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
        Http::fake(fn () => Http::response('unauthorized', 401));
    }

    private function auth(string $tenant = self::TENANT): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => self::USER, 'tenantId' => $tenant, 'role' => 'admin',
        ])];
    }

    private function now(): string
    {
        return now()->format('Y-m-d H:i:s');
    }

    /** @return array{decision:string, evidence:string, signal:string} */
    private function approvedChain(string $classification = 'Finance', ?string $status = 'approved'): array
    {
        $signal = Uuid::uuid4()->toString();
        $step   = Uuid::uuid4()->toString();
        $rec    = Uuid::uuid4()->toString();
        $dec    = Uuid::uuid4()->toString();
        $ev     = Uuid::uuid4()->toString();

        DB::table('hpbrain_signals')->insert([
            'id' => $signal, 'tenant_id' => self::TENANT, 'source' => 'x',
            'classification' => $classification, 'created_by' => self::USER,
        ]);
        DB::table('hpbrain_reasoning_steps')->insert([
            'id' => $step, 'tenant_id' => self::TENANT, 'signal_id' => $signal,
            'description' => 'd', 'created_by' => self::USER,
        ]);
        DB::table('hpbrain_recommendations')->insert([
            'id' => $rec, 'tenant_id' => self::TENANT, 'reasoning_step_id' => $step,
            'title' => 't', 'created_by' => self::USER,
        ]);
        DB::table('hpbrain_decisions')->insert([
            'id' => $dec, 'tenant_id' => self::TENANT, 'recommendation_id' => $rec,
            'decided_by' => self::USER, 'rationale' => 'r', 'status' => $status,
        ]);
        DB::table('hpbrain_evidence')->insert([
            'id' => $ev, 'tenant_id' => self::TENANT, 'signal_id' => $signal, 'source' => 's',
            'content' => 'c', 'provenance' => '{}', 'hash' => 'h', 'created_by' => self::USER,
        ]);

        return ['decision' => $dec, 'evidence' => $ev, 'signal' => $signal];
    }

    private function postOutcome(array $chain, array $over = [])
    {
        return $this->postJson('/api/v1/outcomes', $over + [
            'tenantId'    => self::TENANT,
            'decisionId'  => $chain['decision'],
            'result'      => 'success',
            'metrics'     => ['k' => 1],
            'evidenceIds' => [$chain['evidence']],
            'confidence'  => 0.8,
        ], $this->auth());
    }

    private function drain(): void
    {
        Artisan::call('brain:process-events', ['--once' => true]);
    }

    // ---- 1. domain ---------------------------------------------------------

    public function test_domain_falls_back_to_the_signal_classification_and_is_retrievable(): void
    {
        $chain = $this->approvedChain('Finance');

        $id = $this->postOutcome($chain)->assertStatus(201)->json('id');

        $payload = json_decode((string) DB::table('hpbrain_event_store')
            ->where('type', LoopEvent::OUTCOME_RECORDED->value)->where('entity_id', $id)->value('payload'), true);
        self::assertSame('Finance', $payload['domain']);

        $this->drain();

        $learning = DB::table('hpbrain_learnings')->first();
        self::assertSame('Finance', $learning->domain);

        $memory = app(MemoryGrounding::class);
        self::assertCount(1, $memory->retrieveFor(self::TENANT, 'finance'));
        self::assertCount(0, $memory->retrieveFor(self::TENANT, 'Pedagogy'));
    }

    public function test_null_domain_learnings_ground_nothing_unless_explicitly_cross_domain(): void
    {
        foreach ([null, MemoryGrounding::CROSS_DOMAIN] as $domain) {
            DB::table('hpbrain_learnings')->insert([
                'id' => Uuid::uuid4()->toString(), 'tenant_id' => self::TENANT, 'pattern' => 'p',
                'domain' => $domain, 'confidence' => 0.9, 'reusable' => 1,
                'created_by' => self::USER, 'created_date' => $this->now(),
            ]);
        }

        $memory = app(MemoryGrounding::class);

        $rows = $memory->retrieveFor(self::TENANT, 'Finance');
        self::assertCount(1, $rows);
        self::assertSame('*', $rows[0]['domain']);
        self::assertCount(1, $memory->retrieveFor(self::TENANT, null));
    }

    // ---- 5. outcome guards -------------------------------------------------

    public function test_body_tenant_that_differs_from_the_token_is_rejected(): void
    {
        $chain = $this->approvedChain();

        $this->postOutcome($chain, ['tenantId' => 'someone-else'])
            ->assertStatus(400)->assertJson(['error' => 'tenant_mismatch']);

        self::assertSame(0, DB::table('hpbrain_outcomes')->count());
    }

    public function test_an_outcome_against_only_rolled_back_executions_is_rejected(): void
    {
        $chain = $this->approvedChain();

        DB::table('hpbrain_eso_executions')->insert([
            'id' => Uuid::uuid4()->toString(), 'tenant_id' => self::TENANT, 'eso_id' => Uuid::uuid4()->toString(),
            'decision_id' => $chain['decision'], 'status' => 'rolled_back', 'executed_by' => self::USER, 'input' => '{}',
        ]);

        $this->postOutcome($chain)->assertStatus(422)->assertJson(['error' => 'execution_not_completed']);
        self::assertSame(0, DB::table('hpbrain_outcomes')->count());
    }

    public function test_rollback_is_refused_from_a_terminal_state(): void
    {
        $mk = fn (string $status) => tap(Uuid::uuid4()->toString(), fn ($id) => DB::table('hpbrain_eso_executions')->insert([
            'id' => $id, 'tenant_id' => self::TENANT, 'eso_id' => Uuid::uuid4()->toString(),
            'status' => $status, 'executed_by' => self::USER, 'input' => '{}',
        ]));

        $done = $mk('completed');
        $this->postJson('/api/v1/eso-executions/'.self::TENANT."/{$done}/rollback", ['reason' => 'oops'], $this->auth())
            ->assertStatus(422)->assertJson(['error' => 'execution_already_terminal']);
        self::assertSame('completed', DB::table('hpbrain_eso_executions')->where('id', $done)->value('status'));

        $running = $mk('running');
        $this->postJson('/api/v1/eso-executions/'.self::TENANT."/{$running}/rollback", ['reason' => 'oops'], $this->auth())
            ->assertOk();
        self::assertSame('rolled_back', DB::table('hpbrain_eso_executions')->where('id', $running)->value('status'));
    }

    // ---- 2. consumer -------------------------------------------------------

    public function test_a_low_confidence_success_is_not_reusable(): void
    {
        $chain = $this->approvedChain();
        $this->postOutcome($chain, ['confidence' => 0.3])->assertStatus(201);

        $this->drain();

        self::assertSame(0, (int) DB::table('hpbrain_learnings')->value('reusable'));
    }

    public function test_events_stuck_in_processing_are_reaped_and_processed(): void
    {
        $chain = $this->approvedChain();
        $id = $this->postOutcome($chain)->assertStatus(201)->json('id');

        DB::table('hpbrain_event_store')->where('type', LoopEvent::OUTCOME_RECORDED->value)->update([
            'status' => 'processing', 'processed_at' => now()->subHour()->format('Y-m-d H:i:s'),
        ]);

        $this->drain();

        self::assertSame(1, DB::table('hpbrain_learnings')->where('outcome_id', $id)->count());
        self::assertSame('completed', DB::table('hpbrain_event_store')
            ->where('type', LoopEvent::OUTCOME_RECORDED->value)->value('status'));
    }

    public function test_a_fresh_processing_event_is_left_alone(): void
    {
        $chain = $this->approvedChain();
        $this->postOutcome($chain)->assertStatus(201);

        DB::table('hpbrain_event_store')->where('type', LoopEvent::OUTCOME_RECORDED->value)->update([
            'status' => 'processing', 'processed_at' => $this->now(),
        ]);

        $this->drain();

        self::assertSame(0, DB::table('hpbrain_learnings')->count());
    }

    public function test_replay_after_a_lost_follow_on_event_still_emits_it_once(): void
    {
        $chain = $this->approvedChain();
        $id = $this->postOutcome($chain)->assertStatus(201)->json('id');
        $this->drain();

        // Simulate the old crash: learning committed, follow-on event lost.
        DB::table('hpbrain_event_store')->where('type', LoopEvent::LEARNING_WRITTEN->value)->delete();
        DB::table('hpbrain_event_store')->where('type', LoopEvent::OUTCOME_RECORDED->value)
            ->update(['status' => 'pending']);

        $this->drain();
        $this->drain();

        self::assertSame(1, DB::table('hpbrain_learnings')->where('outcome_id', $id)->count());
        self::assertSame(1, DB::table('hpbrain_event_store')->where('type', LoopEvent::LEARNING_WRITTEN->value)->count());
    }

    // ---- 3. DLQ retry ------------------------------------------------------

    public function test_dlq_retry_carries_entity_and_actor_from_the_original(): void
    {
        $orig = Uuid::uuid4()->toString();
        $entity = Uuid::uuid4()->toString();
        DB::table('hpbrain_event_store')->insert([
            'id' => $orig, 'type' => LoopEvent::OUTCOME_RECORDED->value, 'tenant_id' => self::TENANT,
            'entity_type' => 'Outcome', 'entity_id' => $entity, 'actor_id' => 'orig-actor',
            'payload' => '{}', 'correlation_id' => 'thread-1', 'idempotency_key' => md5('o'),
            'status' => 'failed', 'created_at' => $this->now(),
        ]);
        $dlq = Uuid::uuid4()->toString();
        DB::table('hpbrain_dead_letter_queue')->insert([
            'id' => $dlq, 'event_id' => $orig, 'consumer_name' => 'loop-consumer', 'error_message' => 'x',
        ]);

        $newId = $this->postJson("/api/v1/events/dlq/{$dlq}/retry", [], $this->auth())
            ->assertStatus(202)->json('eventId');

        $new = DB::table('hpbrain_event_store')->where('id', $newId)->first();
        self::assertSame('Outcome', $new->entity_type);
        self::assertSame($entity, $new->entity_id);
        self::assertSame('orig-actor', $new->actor_id);
        self::assertSame('thread-1', $new->correlation_id);
        self::assertSame($orig, $new->causation_id);
        self::assertLessThanOrEqual(36, strlen($new->idempotency_key));
    }

    // ---- 4. learnings ------------------------------------------------------

    public function test_post_learnings_is_idempotent_per_outcome_and_emits_one_event(): void
    {
        $chain = $this->approvedChain();
        $outcomeId = $this->postOutcome($chain)->assertStatus(201)->json('id');

        $first  = $this->postJson('/api/v1/learnings', ['outcomeId' => $outcomeId, 'pattern' => 'P'], $this->auth());
        $second = $this->postJson('/api/v1/learnings', ['outcomeId' => $outcomeId, 'pattern' => 'P'], $this->auth());

        $first->assertStatus(201);
        $second->assertStatus(200);
        self::assertSame($first->json('id'), $second->json('id'));
        self::assertSame(1, DB::table('hpbrain_learnings')->count());
        self::assertSame(1, DB::table('hpbrain_event_store')->where('type', LoopEvent::LEARNING_WRITTEN->value)->count());
        self::assertSame('Finance', DB::table('hpbrain_learnings')->value('domain'));

        // The consumer converges on the same learning rather than duplicating.
        $this->drain();
        self::assertSame(1, DB::table('hpbrain_learnings')->count());
    }

    public function test_ask_with_no_retrieved_learnings_answers_null_without_calling_the_model(): void
    {
        $this->postJson('/api/v1/learnings/'.self::TENANT.'/ask', ['query' => 'anything at all'], $this->auth())
            ->assertOk()
            ->assertJson(['answer' => null, 'answerStatus' => 'no_evidence', 'documentsFound' => 0]);

        self::assertSame(0, DB::table('hpbrain_ai_executions')->count());
    }

    // ---- 6. AiGateway ------------------------------------------------------

    public function test_complete_with_rag_returns_a_no_context_result_for_empty_documents(): void
    {
        $gateway = app(AiGateway::class);

        $r = $gateway->completeWithRag(self::TENANT, self::USER, 'svc', new AiRequest(systemPrompt: 's', userPrompt: 'u'), ['documents' => []]);

        self::assertSame('no_context', $r->finishReason);
        self::assertNull($r->json()['answer']);
        self::assertSame(0, DB::table('hpbrain_ai_executions')->count());
    }

    public function test_fallback_chain_actually_uses_the_next_provider_and_ledgers_each_attempt(): void
    {
        AiProviderRegistry::register('hard_fail', HardingFailingProvider::class);
        AiProviderRegistry::register('works', HardingWorkingProvider::class);

        $r = app(AiGateway::class)->completeWithFallback(
            self::TENANT, self::USER, 'svc', new AiRequest(systemPrompt: 's', userPrompt: 'u'),
            ['hard_fail', 'works'],
        );

        self::assertSame('from-works', $r->content);

        $rows = DB::table('hpbrain_ai_executions')->orderBy('created_date')->get();
        self::assertSame(['failed', 'completed'], $rows->pluck('status')->sort()->values()->all() === ['completed', 'failed']
            ? ['failed', 'completed'] : $rows->pluck('status')->all());
        self::assertEqualsCanonicalizing(['hard_fail', 'works'], $rows->pluck('provider')->all());
    }
}

final class HardingFailingProvider implements AiProvider
{
    public function complete(AiRequest $request): AiResponse
    {
        throw new \RuntimeException('provider down');
    }
}

final class HardingWorkingProvider implements AiProvider
{
    public function complete(AiRequest $request): AiResponse
    {
        return new AiResponse(content: 'from-works', model: 'm');
    }
}
