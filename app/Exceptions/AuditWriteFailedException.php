<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when the protected audit ledger cannot record an entry. Callers run inside the business
 * transaction, so this exception rolls the action back (Constitution IV: audit failure fails the action).
 */
class AuditWriteFailedException extends RuntimeException
{
    public function __construct(string $message = 'تعذّر تسجيل الحدث في سجل التدقيق، لذلك أُلغيت العملية.', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
