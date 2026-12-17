<?php

declare(strict_types=1);

namespace App\Domain\HrIdentity;

/** Safe user-facing exception for HR & Identity connectors. Never carries raw credentials or upstream bodies. */
final class HrIdentityException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
    ) {
        parent::__construct($message);
    }
}
