<?php

namespace App\Exceptions\Academic;

use RuntimeException;

/**
 * A refused rule-set operation. $codeName is the stable machine code (PUBLISH_BLOCKED, VERSION_NOT_EDITABLE,
 * FROZEN_IMMUTABLE, REASON_REQUIRED, STALE_ROW_VERSION, ALREADY_USED ...); the message is Arabic for the user.
 * $errors carries validator findings as [{severity, path, code, message_ar}] for PUBLISH_BLOCKED.
 */
class RuleSetException extends RuntimeException
{
    /** @param array<int, array<string, string>> $errors */
    public function __construct(public readonly string $codeName, string $message, public readonly array $errors = [])
    {
        parent::__construct($message);
    }
}
