<?php

namespace App\Exceptions\Teachers;

use App\Exceptions\Results\ResultsException;

/** A refusal of the teachers department, in the same envelope the results module uses: {success:false, status:'error', code, message, errors?}. */
class TeachersException extends ResultsException
{
    /** @param array<string, mixed> $errors */
    public static function refuse(string $message, string $code = 'validation', array $errors = []): self
    {
        return new self($message, $code, 422, $errors);
    }

    public static function forbidden(string $message = 'ليس لديك صلاحية تنفيذ هذا الإجراء.'): self
    {
        return new self($message, 'forbidden', 403);
    }

    public static function conflict(string $message): self
    {
        return new self($message, 'state_conflict', 409);
    }
}
