<?php

namespace App\Services\Marks;

use RuntimeException;

/** Raised when a write targets an assessment period that is not open for the branch (HTTP 422, code period_closed). */
class PeriodClosedException extends RuntimeException
{
    public function __construct(
        public readonly string $periodKey,
        public readonly string $reasonCode,
        public readonly ?string $until = null,
    ) {
        parent::__construct(self::messageFor($reasonCode, $until));
    }

    private static function messageFor(string $reasonCode, ?string $until): string
    {
        $end = $until !== null ? ' (انتهت أو تنتهي في ' . substr(str_replace('T', ' ', $until), 0, 16) . ')' : '';

        return match ($reasonCode) {
            'NOT_STARTED' => 'فترة الرصد لم تبدأ بعد.' . $end,
            'NOT_CONFIGURED', 'DISABLED' => 'فترة الرصد غير مفتوحة لهذا العام.',
            'LEVEL_NOT_IN_SCOPE' => 'فترة الرصد لا تشمل هذه المرحلة الدراسية.',
            default => 'فترة الرصد مغلقة لهذا الفرع.' . $end,
        };
    }

    /**
     * A refusal the user is shown (4xx) is a business rule, not a fault: it is answered and not recorded in the error monitor
     * (ERR-20261128-94266 logged «إصدار القواعد غير صالح لهذا العام» as HIGH). A 5xx one still goes to the normal reporting.
     */
    public function report(): bool
    {
        return 422 < 500;
    }

    public function render($request)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'success' => false, 'status' => 'error', 'code' => 'period_closed', 'message' => $this->getMessage(),
                'errors' => ['period_key' => $this->periodKey, 'reason_code' => $this->reasonCode, 'until' => $this->until],
            ], 422);
        }

        return false;
    }
}
