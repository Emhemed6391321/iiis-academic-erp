<?php

namespace App\Services\Documents\Exceptions;

use RuntimeException;

/** A lifecycle action (reprint, reissue, revoke, approve) was refused: scope (403), wrong state (409) or failed integrity (409). */
class DocumentActionRefused extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}
