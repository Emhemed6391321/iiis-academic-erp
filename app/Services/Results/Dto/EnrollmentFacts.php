<?php

namespace App\Services\Results\Dto;

/**
 * History-dependent facts the database-free rule engine cannot know; the input of EnrollmentProgressionEvaluator
 * together with a LevelResult and the YearPolicy.
 */
final readonly class EnrollmentFacts
{
    /**
     * @param  array<int, array{academic_year_id: int, round: string, outcome: string}>  $previousResults  FINAL rows of earlier years, oldest first
     */
    public function __construct(
        public int $enrollmentId,
        public int $levelOrder,
        public string $enrollmentType,
        public string $annualStatus,
        public bool $isExceptionalYear = false,
        public array $previousResults = [],
        public AbsenceFacts $absence = new AbsenceFacts,
    ) {}
}
