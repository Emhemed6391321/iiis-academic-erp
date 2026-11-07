<?php

namespace App\Exceptions\Marks;

/** 422: a malformed or out-of-range request. code = validation | limit_exceeded | derived_field_rejected. */
class InvalidMarkInput extends MarksException
{
    public const VALIDATION = 'validation';
    public const LIMIT_EXCEEDED = 'limit_exceeded';
    public const DERIVED = 'derived_field_rejected';

    /** @param array<string, mixed> $errors */
    public function __construct(string $message, string $errorCode = self::VALIDATION, array $errors = [])
    {
        parent::__construct($message, $errorCode, 422, $errors);
    }
}
