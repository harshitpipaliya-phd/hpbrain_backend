<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Graph\Enrichment;

use App\Domain\Graph\Enrichment\ExtractedEntity;
use App\Domain\Graph\Enrichment\ProvenanceRecord;
use App\Domain\Graph\Enrichment\SemanticEntityMatcher;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Not a mock of SemanticEntityMatcher — Http::fake() against Gemini's real
 * URL, the same seam this codebase's existing Ask-feature tests already use
 * (DecisionLineageNarrativeTest, LearningAskTest, MentalModelAskTest) to
 * avoid GeminiProvider's real HTTP call. GeminiProvider is a final, concrete
 * class with no interface — Http::fake() is the actual testable boundary.
 */
final class SemanticEntityMatcherTest extends TestCase
{
    private function entity(string $label, string $externalId, string $name, string $domainContext = 'K-12'): ExtractedEntity
    {
        return new ExtractedEntity(
            label: $label,
            externalId: $externalId,
            name: $name,
            attributes: [],
            domainContext: $domainContext,
            provenance: new ProvenanceRecord(
                sourceType: 'connector',
                sourceId: 'test-source',
                sourceName: 'Test Source',
                tenant: 'tenant-test',
                domainContext: $domainContext,
                extractedAt: gmdate('c'),
                extractorClass: 'Test',
                evidenceSnippet: null,
                rawReference: [],
            ),
        );
    }

    private function fakeEmbedding(array $vector): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'embedding' => ['values' => $vector],
            ], 200),
        ]);
    }

    public function test_finds_a_high_similarity_candidate_above_threshold(): void
    {
        config(['brain.ai.gemini.api_key' => 'test-key']);
        $this->fakeEmbedding([1.0, 0.0, 0.0]);

        $matcher = new SemanticEntityMatcher();
        $existing = [
            'Person:p-1' => ['label' => 'Person', 'name' => 'Existing', 'attributes' => [], 'embedding' => [0.99, 0.01, 0.0]],
        ];

        $result = $matcher->match($this->entity('Person', 'p-new', 'New Name'), $existing);

        $this->assertNotNull($result['vector']);
        $this->assertCount(1, $result['candidates']);
        $this->assertSame('Person:p-1', $result['candidates'][0]['key']);
        $this->assertSame('semantic_similarity', $result['candidates'][0]['reason']);
        $this->assertGreaterThanOrEqual(0.90, $result['candidates'][0]['score']);
    }

    public function test_no_candidate_below_threshold(): void
    {
        config(['brain.ai.gemini.api_key' => 'test-key']);
        $this->fakeEmbedding([1.0, 0.0, 0.0]);

        $matcher = new SemanticEntityMatcher();
        $existing = [
            'Person:p-1' => ['label' => 'Person', 'name' => 'Unrelated', 'attributes' => [], 'embedding' => [0.0, 1.0, 0.0]],
        ];

        $result = $matcher->match($this->entity('Person', 'p-new', 'New Name'), $existing);

        $this->assertNotNull($result['vector']);
        $this->assertSame([], $result['candidates']);
    }

    public function test_ignores_candidates_of_a_different_label(): void
    {
        config(['brain.ai.gemini.api_key' => 'test-key']);
        $this->fakeEmbedding([1.0, 0.0, 0.0]);

        $matcher = new SemanticEntityMatcher();
        $existing = [
            'Organization:o-1' => ['label' => 'Organization', 'name' => 'Same Vector', 'attributes' => [], 'embedding' => [1.0, 0.0, 0.0]],
        ];

        $result = $matcher->match($this->entity('Person', 'p-new', 'New Name'), $existing);

        $this->assertSame([], $result['candidates']);
    }

    public function test_ignores_candidates_from_a_different_domain_context(): void
    {
        config(['brain.ai.gemini.api_key' => 'test-key']);
        $this->fakeEmbedding([1.0, 0.0, 0.0]);

        $matcher = new SemanticEntityMatcher();
        $existing = [
            'Person:p-1' => ['label' => 'Person', 'name' => 'Same Vector', 'attributes' => ['domain_context' => 'G2G'], 'embedding' => [1.0, 0.0, 0.0]],
        ];

        $result = $matcher->match($this->entity('Person', 'p-new', 'New Name', 'K-12'), $existing);

        $this->assertSame([], $result['candidates']);
    }

    public function test_ignores_candidates_with_no_cached_embedding(): void
    {
        config(['brain.ai.gemini.api_key' => 'test-key']);
        $this->fakeEmbedding([1.0, 0.0, 0.0]);

        $matcher = new SemanticEntityMatcher();
        $existing = [
            'Person:p-1' => ['label' => 'Person', 'name' => 'No Embedding Yet', 'attributes' => []],
        ];

        $result = $matcher->match($this->entity('Person', 'p-new', 'New Name'), $existing);

        $this->assertSame([], $result['candidates']);
    }

    public function test_multiple_high_similarity_candidates_are_all_returned(): void
    {
        config(['brain.ai.gemini.api_key' => 'test-key']);
        $this->fakeEmbedding([1.0, 0.0, 0.0]);

        $matcher = new SemanticEntityMatcher();
        $existing = [
            'Person:p-1' => ['label' => 'Person', 'name' => 'Dup A', 'attributes' => [], 'embedding' => [1.0, 0.0, 0.0]],
            'Person:p-2' => ['label' => 'Person', 'name' => 'Dup B', 'attributes' => [], 'embedding' => [0.99, 0.01, 0.0]],
        ];

        $result = $matcher->match($this->entity('Person', 'p-new', 'New Name'), $existing);

        $this->assertCount(2, $result['candidates']);
    }

    public function test_fails_open_when_the_api_key_is_missing(): void
    {
        config(['brain.ai.gemini.api_key' => '']);

        $matcher = new SemanticEntityMatcher();
        $existing = ['Person:p-1' => ['label' => 'Person', 'name' => 'X', 'attributes' => [], 'embedding' => [1.0, 0.0]]];

        $result = $matcher->match($this->entity('Person', 'p-new', 'New Name'), $existing);

        $this->assertNull($result['vector']);
        $this->assertSame([], $result['candidates']);
    }

    public function test_fails_open_when_the_http_call_fails(): void
    {
        config(['brain.ai.gemini.api_key' => 'test-key']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response('server error', 500)]);

        $matcher = new SemanticEntityMatcher();
        $existing = ['Person:p-1' => ['label' => 'Person', 'name' => 'X', 'attributes' => [], 'embedding' => [1.0, 0.0]]];

        $result = $matcher->match($this->entity('Person', 'p-new', 'New Name'), $existing);

        $this->assertNull($result['vector']);
        $this->assertSame([], $result['candidates']);
    }

    public function test_fails_open_when_the_response_has_no_embedding_values(): void
    {
        config(['brain.ai.gemini.api_key' => 'test-key']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['unexpected' => 'shape'], 200)]);

        $matcher = new SemanticEntityMatcher();
        $existing = ['Person:p-1' => ['label' => 'Person', 'name' => 'X', 'attributes' => [], 'embedding' => [1.0, 0.0]]];

        $result = $matcher->match($this->entity('Person', 'p-new', 'New Name'), $existing);

        $this->assertNull($result['vector']);
        $this->assertSame([], $result['candidates']);
    }
}
