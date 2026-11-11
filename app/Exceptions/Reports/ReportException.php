<?php

namespace App\Exceptions\Reports;

use RuntimeException;

/**
 * Typed 008 errors with the shared envelope {success:false, status:'error', code, message, errors?}
 * (contracts/http-api.md): NOT_CENTRALLY_APPROVED, RESULTS_NOT_FINALIZED, ROW_CAP_EXCEEDED, PDF_UNAVAILABLE, validation.
 */
class ReportException extends RuntimeException
{
    /** @param array<string, mixed> $errors */
    public function __construct(string $message, public readonly string $errorCode, public readonly int $httpStatus = 422, public readonly array $errors = [])
    {
        parent::__construct($message);
    }

    public static function notCentrallyApproved(): self
    {
        return new self('لا يمكن إصدار قوائم الناجحين والراسبين قبل الاعتماد المركزي لنتائج هذا الفرع.', 'NOT_CENTRALLY_APPROVED');
    }

    public static function notFinalized(): self
    {
        return new self('لا يتاح الكشف العام للنتيجة قبل أن يعتمد الفرع نتائجه نهائياً.', 'RESULTS_NOT_FINALIZED');
    }

    public static function validation(string $field, string $message): self
    {
        return new self($message, 'validation', 422, [$field => [$message]]);
    }

    /** An expected refusal shown to the user, never a system error: it is not written to the error log. */
    public function report(): void {}

    public function render($request)
    {
        return response()->json(array_filter([
            'success' => false, 'status' => 'error', 'code' => $this->errorCode, 'message' => $this->getMessage(),
            'errors' => $this->errors === [] ? null : $this->errors,
        ], fn ($v) => $v !== null), $this->httpStatus);
    }
}
