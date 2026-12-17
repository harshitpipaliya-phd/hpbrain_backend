<?php

declare(strict_types=1);

namespace App\Domain\AtlassianNotion;

/** A Notion or Atlassian connector failure with a safe, user-showable message. Never carries tokens or raw API bodies. */
final class AtlassianNotionException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}
