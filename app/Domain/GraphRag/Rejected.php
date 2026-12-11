<?php

declare(strict_types=1);

namespace App\Domain\GraphRag;

/**
 * Same shape as next_lms_erp's docs/context-graph/CONTEXT_LAYER_DESIGN.md
 * ContextAssemblyContract::Rejected — a refusal carries only a reason, never
 * a partial or invented result.
 */
final class Rejected
{
    public const UNAUTHORIZED = 'unauthorized';

    public const AMBIGUOUS_SCOPE = 'ambiguous_scope';

    public const NOT_FOUND = 'not_found';

    public function __construct(public readonly string $reason)
    {
    }
}
