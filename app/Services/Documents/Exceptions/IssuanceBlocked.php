<?php

namespace App\Services\Documents\Exceptions;

use RuntimeException;

/**
 * A gate that stops issuing BEFORE any serial is consumed. HTTP 422 with `gate` = the code and the Arabic reason as message.
 * Codes: RESULTS_NOT_APPROVED, SIGNATORY_MISSING, NO_TEMPLATE, WRONG_BRANCH, NOT_ENROLLED, SCOPE_FORBIDDEN, LEVEL_MISMATCH.
 */
class IssuanceBlocked extends RuntimeException
{
    public const CODES = ['RESULTS_NOT_APPROVED', 'NO_RESULT_IN_ROUND', 'SIGNATORY_MISSING', 'NO_TEMPLATE', 'WRONG_BRANCH', 'NOT_ENROLLED', 'SCOPE_FORBIDDEN', 'TERM_MARKS_NOT_APPROVED', 'TERM_STUDENT_NOT_LISTED', 'TERM_NOT_AVAILABLE', 'TERM_NOT_SUPPORTED', 'LEVEL_MISMATCH'];

    public function __construct(public readonly string $errorCode, string $messageAr, public readonly array $context = [])
    {
        parent::__construct($messageAr, 422);
    }
}
