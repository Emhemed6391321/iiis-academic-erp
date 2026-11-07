<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An approval cannot take effect (for example a duplicate identity found at execution). Thrown inside the decision
 * transaction, so the decision, its number and the request status roll back together (the request stays pending).
 */
class DecisionBlockedException extends RuntimeException
{
    /** @param array<string,mixed> $details */
    public function __construct(public readonly string $errorCode, string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
