<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

use Closure;
use Throwable;

/**
 * Concrete AI/LLM advisor for enriching and ranking graph health recommendations.
 *
 * Accepts an optional LLM completion callback `fn(string $prompt): string`.
 * Falls back to deterministic enrichment when no LLM callback is configured or on error.
 */
final class LlmGraphRecommendationAdvisor implements GraphRecommendationAiAdvisorInterface
{
    /**
     * @param  (Closure(string): string)|null  $llmCompleter
     */
    public function __construct(
        private readonly ?Closure $llmCompleter = null,
    ) {}

    public function advise(array $recommendations, array $context = []): array
    {
        if ($recommendations === []) {
            return [];
        }

        if ($this->llmCompleter === null) {
            return array_map(static function (array $rec): array {
                $rec['ai_enhanced'] = false;
                $rec['ai_summary'] = $rec['rationale'] ?? '';

                return $rec;
            }, $recommendations);
        }

        try {
            $prompt = json_encode([
                'task' => 'Prioritize and summarize graph health recommendations',
                'context' => $context,
                'recommendations' => $recommendations,
            ], JSON_THROW_ON_ERROR);

            $raw = ($this->llmCompleter)($prompt);
            $decoded = json_decode($raw, true);

            if (is_array($decoded) && isset($decoded['recommendations']) && is_array($decoded['recommendations'])) {
                return array_map(static function (array $rec): array {
                    $rec['ai_enhanced'] = true;

                    return $rec;
                }, $decoded['recommendations']);
            }
        } catch (Throwable) {
            // Fall through to deterministic enrichment
        }

        return array_map(static function (array $rec): array {
            $rec['ai_enhanced'] = false;
            $rec['ai_summary'] = $rec['rationale'] ?? '';

            return $rec;
        }, $recommendations);
    }
}
