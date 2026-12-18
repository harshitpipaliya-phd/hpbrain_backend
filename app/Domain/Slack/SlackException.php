<?php

declare(strict_types=1);

namespace App\Domain\Slack;

/** A Slack connector failure with a safe, user-showable message. Never carries tokens or Slack's raw bodies. */
final class SlackException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}
