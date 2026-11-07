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
    ) {
        if ($levelOrder < 1) {
            throw new InvalidArgumentException('رقم المستوى يجب أن يكون موجباً.');
        }
        if (! in_array($round, self::ROUNDS, true)) {
            throw new InvalidArgumentException("دورة غير صالحة: {$round}");
        }
    }
}
