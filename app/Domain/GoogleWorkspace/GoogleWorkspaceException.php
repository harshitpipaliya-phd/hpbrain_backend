<?php

declare(strict_types=1);

namespace App\Domain\GoogleWorkspace;

/** A Gmail / Google Calendar connector failure with a safe, user-showable message. Never carries tokens or Google's raw bodies. */
final class GoogleWorkspaceException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}
