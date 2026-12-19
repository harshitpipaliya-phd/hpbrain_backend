<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

/**
 * Optional AI/LLM advisor port for enriching and ranking graph health recommendations.
 */
interface GraphRecommendationAiAdvisorInterface
{
    /**
     * Enhance or re-rank heuristic recommendations using an AI model.
     *
     * @param  array<int, array<string, mixed>>  $recommendations
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    public function advise(array $recommendations, array $context = []): array;
}
