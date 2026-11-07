<?php

namespace App\Exceptions\Academic;

use RuntimeException;

/** A refused enrollment-ledger operation; $errorCode is a stable machine code, the message is Arabic for the user. */
class EnrollmentLedgerException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
