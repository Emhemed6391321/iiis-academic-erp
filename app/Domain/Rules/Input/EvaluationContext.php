<?php

namespace App\Domain\Rules\Input;

use InvalidArgumentException;

/** Who and what is evaluated: level order, enrollment type, round and whether a medical report is attached. */
final readonly class EvaluationContext
{
    public const ROUNDS = ['FIRST', 'SECOND', 'SPECIAL', 'SUPPLEMENTARY'];

    public function __construct(
        public int $levelOrder,
        public string $enrollmentType,
        public string $round,
        public bool $medicalReportAttached = false,
        /** Client decision M-2: when known, the blocking absence limit is judged on attendance DAYS, not on absent subject cells. */
        public ?int $unexcusedAbsenceDays = null,
    ) {
        if ($levelOrder < 1) {
            throw new InvalidArgumentException('رقم المستوى يجب أن يكون موجباً.');
        }
        if (! in_array($round, self::ROUNDS, true)) {
            throw new InvalidArgumentException("دورة غير صالحة: {$round}");
        }
    }
}
