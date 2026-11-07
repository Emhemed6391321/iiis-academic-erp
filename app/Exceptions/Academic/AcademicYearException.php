<?php

namespace App\Exceptions\Academic;

use RuntimeException;

/** A refused academic-year operation; $code is a stable machine code, the message is Arabic for the user. */
class AcademicYearException extends RuntimeException
{
    public function __construct(public readonly string $codeName, string $message)
    {
        parent::__construct($message);
    }
}
