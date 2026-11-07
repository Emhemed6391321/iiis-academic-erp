<?php

namespace App\Services\Results\Dto;

/** An enrollment whose result cannot be stored yet because some approved marks are missing (never persisted as a final row). */
final readonly class Incomplete
{
    /** @param  int[]  $missingSubjects */
    public function __construct(
        public int $enrollmentId,
        public array $missingSubjects,
    ) {}

    /** @return array{enrollment_id: int, missing_subjects: int[]} */
    public function toArray(): array
    {
        return ['enrollment_id' => $this->enrollmentId, 'missing_subjects' => $this->missingSubjects];
    }
}
