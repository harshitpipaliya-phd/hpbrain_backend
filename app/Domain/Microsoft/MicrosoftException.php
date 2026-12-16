<?php

declare(strict_types=1);

namespace App\Domain\Microsoft;

/** A Microsoft connector failure with a safe, user-showable message. Never carries tokens or Graph's raw bodies. */
final class MicrosoftException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}
