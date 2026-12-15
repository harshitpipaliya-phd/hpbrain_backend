<?php

declare(strict_types=1);

namespace App\Domain\SharedContext;

use InvalidArgumentException;

/**
 * `ContextAssembler::assemble()` could not produce a `ContextObject`.
 *
 * CARRIES A REASON AND NOTHING ELSE. Never a partial `ContextObject` —
 * returning fields alongside a rejection would let a caller read a value it
 * was never authorized to see. See `ContextAssemblyContract`.
 *
 * There is no fourth reason and no optional second field — enforced below,
 * not just by convention, matching the contract's frozen vocabulary.
 */
final class Rejected
{
    public const UNAUTHORIZED = 'unauthorized';

    public const AMBIGUOUS_SCOPE = 'ambiguous_scope';

    public const NOT_FOUND = 'not_found';

    private const REASONS = [self::UNAUTHORIZED, self::AMBIGUOUS_SCOPE, self::NOT_FOUND];

    /** @param self::UNAUTHORIZED|self::AMBIGUOUS_SCOPE|self::NOT_FOUND $reason */
    public function __construct(public readonly string $reason)
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new InvalidArgumentException("Unknown Rejected reason '{$reason}'.");
        }
    }

    /** @return array{reason: string} */
    public function toArray(): array
    {
        return ['reason' => $this->reason];
    }
}
