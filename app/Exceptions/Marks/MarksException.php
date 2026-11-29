<?php

namespace App\Exceptions\Marks;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Base of the typed 004 errors (T036). Every one renders the same envelope, carrying both `success` and `status`:
 * {success:false, status:'error', code, message, errors?}. Codes follow contracts/marks-api.md.
 */
abstract class MarksException extends RuntimeException
{
    /** @param array<string, mixed> $errors */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $httpStatus,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    /**
     * A refusal the user is shown (4xx) is a business rule, not a fault: it is answered and not recorded in the error monitor
     * (ERR-20261128-94266 logged «إصدار القواعد غير صالح لهذا العام» as HIGH). A 5xx one still goes to the normal reporting.
     */
    public function report(): bool
    {
        return $this->httpStatus < 500;
    }

    public function render($request)
    {
        if ($request->expectsJson()) {
            return $this->toResponse();
        }

        return false;
    }

    public function toResponse(): JsonResponse
    {
        return response()->json(array_filter([
            'success' => false, 'status' => 'error', 'code' => $this->errorCode, 'message' => $this->getMessage(),
            'errors' => $this->errors ?: null,
        ], fn ($v) => $v !== null), $this->httpStatus);
    }
}
