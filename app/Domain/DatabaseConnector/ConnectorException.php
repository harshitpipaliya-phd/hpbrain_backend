<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

/**
 * An error whose message is SAFE TO SHOW A USER.
 *
 * Driver exceptions (PDOException) can echo hosts, usernames and fragments of
 * the DSN. They are never surfaced: they are classified into one of the codes
 * below, and only the classified, hand-written message leaves the backend.
 */
final class ConnectorException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}
