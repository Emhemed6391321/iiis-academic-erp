<?php

namespace App\Support\Database;

use RuntimeException;
use Throwable;

/** The database stayed busy after every replay; the client is asked to retry (HTTP 503, code retry_later). */
class RetryLaterException extends RuntimeException
{
    public function __construct(string $message = 'النظام مشغول حالياً، أعد المحاولة بعد لحظات.', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function render($request)
    {
        if ($request->expectsJson()) {
            return response()->json(['success' => false, 'status' => 'error', 'code' => 'retry_later', 'message' => $this->getMessage()], 503)
                ->header('Retry-After', '2');
        }

        return false;
    }
}
