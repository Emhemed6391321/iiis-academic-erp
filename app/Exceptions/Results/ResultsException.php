<?php

namespace App\Exceptions\Results;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Typed 005 errors with the same envelope as 004: {success:false, status:'error', code, message, errors?}.
 * Codes follow contracts/results-api.md (state_conflict 409; validation, gate_denied, incomplete_results, ... 422).
 */
class ResultsException extends RuntimeException
{
    /** @param array<string, mixed> $errors */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $httpStatus = 422,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    public static function yearClosed(): self
    {
        return new self('العام الدراسي مغلق؛ لا تُحتسب نتائج جديدة ولا تُنشأ عمليات إعادة احتساب عليه.', 'year_closed');
    }

    public static function stateConflict(string $message): self
    {
        return new self($message, 'state_conflict', 409);
    }

    public static function notApproved(): self
    {
        return new self('نتيجة هذا القيد لم تُعتمد مركزياً بعد؛ لا تُسلَّم لوثيقة أو تقرير.', 'result_not_approved');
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
