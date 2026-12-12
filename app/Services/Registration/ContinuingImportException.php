<?php

namespace App\Services\Registration;

use RuntimeException;

/** A file or row the continuing-student import refuses; the message is shown to the user as is. */
class ContinuingImportException extends RuntimeException
{
}
