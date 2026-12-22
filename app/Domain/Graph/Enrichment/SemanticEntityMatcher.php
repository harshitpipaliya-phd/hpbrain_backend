<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

use App\Domain\Ai\Embeddings;
use App\Domain\Ai\Providers\GeminiProvider;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Genuine semantic/embedding-based entity matching — the real fix for the
 * "semantic matching" requirement `EntityResolver`'s exact/unique-attribute/
 * normalized-name/fuzzy-string (`similar_text()`) ladder never actually
 * implemented.
 *
 * Deliberately NOT injected via DI / not behind a container binding:
 * `GeminiProvider::embed()` is itself built straight from config, bypassing
 * the `AiProvider`/`AI_PROVIDER` seam entirely (per that class's own
 * docblock — chat-completion provider choice has nothing to do with which
 * model embeds). Tests use `Http::fake()` against Gemini's real URL, the
 * same seam this codebase's existing Ask-feature tests already use to avoid
 * `GeminiProvider`'s real HTTP timeout — not a mock of this class.
 *
 * Only called by `GraphEnrichmentEngine` when the cheap tiers (exact-id/
 * unique-attribute/normalized-name/fuzzy-string, all in `EntityResolver`)
 * already returned `new_entity` — one embedding call per genuinely-new
 * entity, never per cheap-tier hit, keeping API cost/latency bounded. A
 * short timeout and a blanket catch mean a slow or failing embedding call
 * degrades to "no semantic candidates found", never blocks ingestion.
 */
final class SemanticEntityMatcher
{
    /**
     * High bar deliberately: this tier only runs after exact-name and
     * fuzzy-string (85% `similar_text()`) already missed, so it exists to
     * catch real paraphrase/synonym cases ("Bob Smith" vs "Robert Smith",
     * or a domain synonym), not to second-guess a clean non-match with a
     * lower bar than the matching it's layered on top of.
     */
    private const SIMILARITY_THRESHOLD = 0.90;

    private const EMBED_TIMEOUT_SECONDS = 5;

    /**
     * @param  array<string, array<string, mixed>>  $existingEntities  same shape EntityResolver::resolve() takes, optionally carrying an 'embedding' key per row
     * @return array{vector: ?array<int, float>, candidates: array<int, array{key: string, score: float, reason: string}>}
     */
    public function match(ExtractedEntity $entity, array $existingEntities): array
    {
        $vector = $this->embed($entity->name);

        if ($vector === null) {
            return ['vector' => null, 'candidates' => []];
        }

        $candidates = [];

        foreach ($existingEntities as $key => $existing) {
            if (($existing['label'] ?? null) !== $entity->label) {
                continue;
            }

            $existingDomain = $existing['attributes']['domain_context'] ?? null;
            if ($existingDomain !== null && $existingDomain !== $entity->domainContext) {
                continue;
            }

            $existingVector = $existing['embedding'] ?? null;
            if (! is_array($existingVector) || $existingVector === []) {
                continue;
            }

            $similarity = Embeddings::cosineSimilarity($vector, $existingVector);
            if ($similarity >= self::SIMILARITY_THRESHOLD) {
                $candidates[] = ['key' => $key, 'score' => round($similarity, 4), 'reason' => 'semantic_similarity'];
            }
        }

        return ['vector' => $vector, 'candidates' => $candidates];
    }

    /**
     * @return array<int, float>|null
     */
    private function embed(string $text): ?array
    {
        try {
            $provider = new GeminiProvider(
                apiKey: (string) config('brain.ai.gemini.api_key', ''),
                timeoutSeconds: self::EMBED_TIMEOUT_SECONDS,
            );

            return $provider->embed($text);
        } catch (Throwable $e) {
            Log::warning('semantic_entity_matcher_embed_failed', [
                'text_preview' => mb_substr($text, 0, 80),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
