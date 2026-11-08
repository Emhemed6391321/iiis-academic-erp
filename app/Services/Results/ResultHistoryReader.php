<?php

namespace App\Services\Results;

use App\Models\Results\EnrollmentResult;
use App\Models\StudentEnrollment;

/**
 * The earlier years of an enrollment as the evaluator needs them: one outcome per previous enrollment, oldest first,
 * read from enrollment_results only (research R-6: a year with no stored result is simply absent; 007 fills history).
 * Also the single source of the "failed two years in a row" flag shown in the lists (FR-033).
 */
class ResultHistoryReader
{
    /** Latest round first: the consolidated FINAL row wins, then the last round that was sat. */
    private const ROUND_PRECEDENCE = [
        EnrollmentResult::ROUND_FINAL,
        EnrollmentResult::ROUND_SUPPLEMENTARY,
        EnrollmentResult::ROUND_SPECIAL,
        EnrollmentResult::ROUND_SECOND,
        EnrollmentResult::ROUND_FIRST,
    ];

    /** Guards a corrupt previous_enrollment_id loop. */
    private const MAX_DEPTH = 10;

    /** @return array<int, array{academic_year_id: int, round: string, outcome: string}> oldest first */
    public function previousResults(StudentEnrollment $enrollment): array
    {
        $rows = [];
        $current = $enrollment;
        for ($i = 0; $i < self::MAX_DEPTH && $current->previous_enrollment_id !== null; $i++) {
            $current = StudentEnrollment::withoutGlobalScopes()->find($current->previous_enrollment_id);
            if ($current === null) {
                break;
            }
            $best = $this->bestResult($current->id);
            if ($best !== null) {
                $rows[] = ['academic_year_id' => (int) $current->academic_year_id, 'round' => $best->round, 'outcome' => $best->outcome];
            }
        }

        return array_reverse($rows);
    }

    /** Failed years in a row ending with this enrollment's own stored result (0 when it has none, or it passed). */
    public function consecutiveFails(StudentEnrollment $enrollment, ?string $ownOutcome): int
    {
        $evaluator = new EnrollmentProgressionEvaluator;
        $run = $evaluator->consecutiveFails($this->previousResults($enrollment));
        if ($ownOutcome === null) {
            return $run;
        }

        return match (true) {
            in_array($ownOutcome, [EnrollmentResult::OUTCOME_PROMOTED, EnrollmentResult::OUTCOME_GRADUATED], true) => 0,
            in_array($ownOutcome, [EnrollmentResult::OUTCOME_REPEAT, EnrollmentResult::OUTCOME_FAILED], true) => $run + 1,
            default => $run,
        };
    }

    /** The enrollment's own stored result of the latest round (the consolidated FINAL row first), or null. */
    public function ownResult(StudentEnrollment $enrollment): ?EnrollmentResult
    {
        return $this->bestResult((int) $enrollment->id);
    }

    private function bestResult(int $enrollmentId): ?EnrollmentResult
    {
        $rows = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)->get()->keyBy('round');
        foreach (self::ROUND_PRECEDENCE as $round) {
            if ($rows->has($round)) {
                return $rows[$round];
            }
        }

        return null;
    }
}
