<?php

namespace App\Services\Results\Dto;

/**
 * The outcome of evaluating one enrollment for one round, ready to store but not stored yet. Preview (recompute runs)
 * reads it without writing; ResultComputationService persists the same object.
 */
final readonly class Evaluation
{
    /**
     * @param  array<string, mixed>  $enrollment  attributes of the enrollment_results row
     * @param  array<int, array<string, mixed>>  $subjects  subject id => attributes of the subject_results row
     * @param  string[]  $suggestions
     */
    public function __construct(
        public int $enrollmentId,
        public int $branchId,
        public int $academicYearId,
        public string $round,
        public int $ruleSetVersionId,
        public string $inputsHash,
        public string $outcome,
        public array $enrollment,
        public array $subjects,
        public int $consecutiveFails,
        public array $suggestions = [],
    ) {}
}
