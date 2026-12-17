<?php

declare(strict_types=1);

namespace App\Domain\RestConnector;

/** Raised inside the HTTP transport callbacks to abort an oversized download. */
final class ResponseTooLarge extends \RuntimeException
{
}
