<?php

namespace App\Contracts\Results;

/**
 * One enrollment result as read by documents (006) and reports (008). INTEGRATION 2: stat_outcome and approval_state are
 * derived once, in feature 005, so no consumer re-implements "passed" or "approved".
 */
final readonly class ResultRow
{
    public const STAT_OUTCOMES = ['PASSED', 'FAILED', 'ABSENT', 'ABSENT_EXCUSED', 'TRANSFERRED', 'PENDING'];

    /** PRELIMINARY = release BRANCH_READY; APPROVED = release CENTRAL_APPROVED or ANNOUNCED. */
    public const APPROVAL_STATES = ['PRELIMINARY', 'APPROVED'];

    public function __construct(
        public int $enrollment_id,
        public int $academic_year_id,
        public int $branch_id,
        public int $study_level_id,
        public string $round,
        public ?string $gender,
        public string $enrollment_type,
        public bool $is_blind,
        public ?float $percentage,
        public ?float $exam_total,
        public ?string $band_code,
        public string $stat_outcome,
        public string $approval_state,
        public string $source,
        public mixed $updated_at,
    ) {}
}
