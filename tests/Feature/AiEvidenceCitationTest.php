<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Jwt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Ramsey\Uuid\Uuid;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Shared Evidence Contract follow-up — the one real bug EvidenceCitationBuilder
 * fixes in AiController::summarizeEvidence(): a model that names ONLY
 * fabricated evidence ids used to have its citations silently replaced with
 * "cite everything supplied" (array_intersect(...) === [] ? $refs : ...).
 * That is now reported UNDETERMINED instead — a confidently-wrong citation
 * no longer passes as if it had been correct. An EMPTY evidenceRefs list is
 * a different, still-honest case (PaidAiAuthorizationTest covers it): this
 * endpoint's grounding set is always exactly one signal's own evidence rows,
 * so citing nothing specific is read as "grounded in everything given".
 */
final class AiEvidenceCitationTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'tenant-citation';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();

        config([
            'brain.ai.provider' => 'anthropic',
            'brain.ai.model' => 'claude-sonnet-5',
            'brain.ai.anthropic.api_key' => 'sk-ant-test-0000000000000000',
        ]);

        Cache::store('file')->flush();
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-1', 'tenantId' => self::TENANT, 'role' => 'analyst',
        ])];
    }

    /** @return array{0: string, 1: string} signal id, evidence id */
    private function signalWithEvidence(): array
    {
        $signal = Uuid::uuid4()->toString();
        $evidence = Uuid::uuid4()->toString();

        DB::table('hpbrain_signals')->insert([
            'id' => $signal, 'tenant_id' => self::TENANT, 'source' => 'test', 'classification' => 'fee_risk',
            'severity' => 'medium', 'status' => 'new', 'created_by' => 'test',
            'created_date' => '2026-09-01 00:00:00', 'updated_date' => '2026-09-01 00:00:00',
        ]);
        DB::table('hpbrain_evidence')->insert([
            'id' => $evidence, 'tenant_id' => self::TENANT, 'signal_id' => $signal, 'source' => 'test',
            'content' => 'Arrears rose 12% in Grade 9.', 'provenance' => '{}', 'hash' => sha1('x'),
            'created_by' => 'test', 'created_date' => '2026-09-01 00:00:00',
        ]);

        return [$signal, $evidence];
    }

    private function fakeAnthropic(string $evidenceRefsJson): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'text', 'text' => '{"summary":"Evidence summary.","evidenceRefs":'.$evidenceRefsJson.'}']],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                'stop_reason' => 'end_turn',
                'model' => 'claude-sonnet-5',
            ]),
        ]);
    }

    public function test_a_citation_naming_only_fabricated_ids_is_undetermined_not_decided(): void
    {
        [$signal] = $this->signalWithEvidence();
        $this->fakeAnthropic('["fabricated-id-not-in-evidence"]');

        $this->withHeaders($this->auth())
            ->postJson('/api/v1/ai/evidence/summarize', ['signalId' => $signal])
            ->assertOk()
            ->assertJsonPath('state', 'UNDETERMINED');
    }

    public function test_a_citation_naming_the_real_evidence_id_is_decided(): void
    {
        [$signal, $evidence] = $this->signalWithEvidence();
        $this->fakeAnthropic('["'.$evidence.'"]');

        $this->withHeaders($this->auth())
            ->postJson('/api/v1/ai/evidence/summarize', ['signalId' => $signal])
            ->assertOk()
            ->assertJsonPath('state', 'DECIDED')
            ->assertJsonPath('evidenceRefs.0', $evidence);
    }

    public function test_an_empty_evidence_refs_list_still_cites_everything_supplied(): void
    {
        [$signal, $evidence] = $this->signalWithEvidence();
        $this->fakeAnthropic('[]');

        $this->withHeaders($this->auth())
            ->postJson('/api/v1/ai/evidence/summarize', ['signalId' => $signal])
            ->assertOk()
            ->assertJsonPath('state', 'DECIDED')
            ->assertJsonPath('evidenceRefs.0', $evidence);
    }

    /**
     * GroundedClaims::fromResponse() drops a claim ENTIRELY if any one of its
     * refs is fabricated — it never cherry-picks the valid ref out of a
     * mixed claim. A model that names one real id alongside one invented id
     * has shown its citation process is not reliable for that claim, so the
     * whole thing is untrusted, not partially trusted.
     */
    public function test_a_mix_of_real_and_fabricated_ids_is_undetermined_not_partially_cited(): void
    {
        [$signal, $evidence] = $this->signalWithEvidence();
        $this->fakeAnthropic('["'.$evidence.'","fabricated-id-not-in-evidence"]');

        $this->withHeaders($this->auth())
            ->postJson('/api/v1/ai/evidence/summarize', ['signalId' => $signal])
            ->assertOk()
            ->assertJsonPath('state', 'UNDETERMINED');
    }
}
