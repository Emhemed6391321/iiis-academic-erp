<?php

namespace App\Contracts\Academic;

/**
 * One stored mark set handed over by the 005 grading feature for the impact preview (Q-003b): the raw marks of one
 * student for one level, enrollment type and round. $marks is keyed by official subject code (or subject id when the
 * subject has no code; the code wins) and holds the raw SubjectMarks array form. It never carries personal data;
 * $reference is an opaque label that 005 can map back to its own record.
 */
final readonly class MarkSet
{
    /** @param array<int|string, array<string, mixed>> $marks */
    public function __construct(
        public string $reference,
        public int $level,
        public string $enrollmentType,
        public string $round,
        public array $marks,
        public bool $medicalReport = false,
        public ?string $storedOutcome = null,
        public ?int $storedRuleSetVersionId = null,
    ) {}
}
