<?php

namespace App\Services\Results\Dto;

/** What EnrollmentProgressionEvaluator returns: the stored outcome plus the history-dependent suggestions. */
final readonly class YearOutcome
{
    /**
     * @param  string[]  $reasons  engine reasons carried through for display
     * @param  array<int, array{round: string, reason: string}>  $roundAssignments  proposals (the service stores them as PROPOSED)
     * @param  string[]  $suggestions  INTISAB_CONVERSION | EXCEPTIONAL_YEAR (never applied automatically)
     */
    public function __construct(
        public string $outcome,
        public array $reasons = [],
        public array $roundAssignments = [],
        public int $consecutiveFails = 0,
        public array $suggestions = [],
    ) {}
}
