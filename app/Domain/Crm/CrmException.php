<?php

declare(strict_types=1);

namespace App\Domain\Crm;

/** Controlled CRM connector failure with a safe error code and HTTP status (never carries secrets or raw bodies). */
final class CrmException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
    ) {
        parent::__construct($message);
    }
}
