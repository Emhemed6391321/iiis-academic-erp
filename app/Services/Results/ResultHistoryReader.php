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

    /** @return array<int, array{academic_year_id: int, round: string, outcome: string}> oldest first */
    public function previousResults(StudentEnrollment $enrollment): array
    {
        $thisStart = \App\Models\AcademicYear::withoutGlobalScopes()->whereKey($enrollment->academic_year_id)->value('start_date');
        $earlier = StudentEnrollment::withoutGlobalScopes()->importVisible()->whereNull('student_enrollments.voided_at')
            ->join('academic_years as ay', 'ay.id', '=', 'student_enrollments.academic_year_id')
            ->where(fn ($q) => $q->where('student_enrollments.student_id', $enrollment->student_id)
                ->when($enrollment->previous_enrollment_id !== null, fn ($q2) => $q2->orWhere('student_enrollments.id', $enrollment->previous_enrollment_id)))
            ->where('student_enrollments.id', '!=', $enrollment->id)
            ->where('student_enrollments.academic_year_id', '!=', $enrollment->academic_year_id)
            ->when($thisStart !== null, fn ($q) => $q->where('ay.start_date', '<', $thisStart))
            ->orderBy('ay.start_date')->orderBy('student_enrollments.id')
            ->select('student_enrollments.*')->get();
        if ($earlier->isEmpty()) {
            return [];
        }
        $results = EnrollmentResult::withoutGlobalScopes()->importVisible()->whereIn('enrollment_id', $earlier->pluck('id'))->get()->groupBy('enrollment_id');

        // One entry per academic year: the enrollment that has a result (the later one if several do).
        $byYear = [];
        foreach ($earlier as $e) {
            $best = $this->pickBest($results->get($e->id));
            $year = (int) $e->academic_year_id;
            if ($best === null) {
                continue;
            }
            $byYear[$year] = ['academic_year_id' => $year, 'round' => $best->round, 'outcome' => $best->outcome];
        }

        return array_values($byYear);
    }

    /** True when the student has any earlier non-voided enrollment (imported or live). */
    public function hasEarlierEnrollment(StudentEnrollment $enrollment): bool
    {
        $thisStart = \App\Models\AcademicYear::withoutGlobalScopes()->whereKey($enrollment->academic_year_id)->value('start_date');

        return StudentEnrollment::withoutGlobalScopes()->importVisible()->whereNull('student_enrollments.voided_at')
            ->join('academic_years as ay', 'ay.id', '=', 'student_enrollments.academic_year_id')
            ->where('student_enrollments.student_id', $enrollment->student_id)
            ->where('student_enrollments.academic_year_id', '!=', $enrollment->academic_year_id)
            ->when($thisStart !== null, fn ($q) => $q->where('ay.start_date', '<', $thisStart))
            ->exists();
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
        return $this->pickBest(EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)->get());
    }

    private function pickBest(?\Illuminate\Support\Collection $all): ?EnrollmentResult
    {
        $rows = ($all ?? collect())->keyBy('round');
        foreach (self::ROUND_PRECEDENCE as $round) {
            if ($rows->has($round)) {
                return $rows[$round];
            }
        }

        return null;
    }
}
