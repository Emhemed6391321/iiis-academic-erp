<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * US7: a core-data change of an approved student was refused.
 *  CORE_DATA_LOCKED  - a branch user tried to change a core field after approval (use a core-change request);
 *  REASON_REQUIRED   - a central user changed a core field without the reason the numbered decision needs.
 */
class CoreDataLockedException extends RuntimeException
{
    /** @param string[] $fields */
    public function __construct(public readonly string $errorCode, public readonly array $fields, string $message)
    {
        parent::__construct($message);
    }
}
