<?php

namespace App\Services\Results;

use App\Contracts\Results\ResultRow;
use App\Contracts\Results\ResultsReadModel;
use App\Contracts\Results\ResultView;
use App\Exceptions\Results\ResultsException;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Results\SubjectResult;
use App\Models\Student;
use App\Models\StudentEnrollment;

/**
 * Binding target of ResultsReadModel (INTEGRATION 2): documents (006) and reports (008) read results ONLY here, so
 * "passed" and "approved" are derived once. The release of the (branch, year, round) decides the approval state:
 *   BRANCH_READY                 -> PRELIMINARY
 *   CENTRAL_APPROVED, ANNOUNCED  -> APPROVED
 *   NONE / no release            -> the result is not offered at all (nothing is final yet)
 * Imported official results (source IMPORTED_OFFICIAL, no rule version / hash) are read like computed ones. Rows voided by an import
 * rollback (import_voided_at) are excluded explicitly because withoutGlobalScopes() would otherwise drop the NotVoided scope. The test is done in PHP, NOT as a
 * `whereNull` in SQL: SQLite then prefers the low-selectivity import_voided_at index over the enrollment index (measured 270 ms per student).
 */
class EloquentResultsReadModel implements ResultsReadModel
{
    private const APPROVED_STATES = [ResultRelease::STATE_CENTRAL_APPROVED, ResultRelease::STATE_ANNOUNCED];

    public function centralApproved(int $enrollmentId, string $round): bool
    {
        $release = $this->releaseOf($enrollmentId, $round);

        return $release !== null && in_array($release->state, self::APPROVED_STATES, true);
    }

    public function forDocument(int $enrollmentId, string $round): ResultView
    {
        $release = $this->releaseOf($enrollmentId, $round);
        $result = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)->where('round', $round)->first();
        if ($result !== null && $result->import_voided_at !== null) {
            $result = null; // voided by an import rollback
        }
        if ($release === null || ! in_array($release->state, self::APPROVED_STATES, true) || $result === null) {
            throw ResultsException::notApproved();
        }

        $enrollment = StudentEnrollment::withoutGlobalScopes()->findOrFail($enrollmentId);

        return new ResultView(
            row: $this->row($result, $enrollment, $release),
            subjects: iterator_to_array($this->subjectRows($enrollmentId, $round), false),
            ruleSetVersionId: $result->rule_set_version_id === null ? null : (int) $result->rule_set_version_id,
            releaseId: (int) $release->id,
            outcome: $result->outcome,
            totals: array_intersect_key($result->detail ?? [], ['total_mark' => 1, 'total_max' => 1]),
        );
    }

    public function slice(int $yearId, ?int $branchId, ?int $levelId, string $round): iterable
    {
        $releases = ResultRelease::withoutGlobalScopes()->where('academic_year_id', $yearId)->where('round', $round)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->whereIn('state', [ResultRelease::STATE_BRANCH_READY, ...self::APPROVED_STATES])->get()->keyBy('branch_id');
        if ($releases->isEmpty()) {
            return;
        }

        $query = EnrollmentResult::withoutGlobalScopes()->importVisible()->where('academic_year_id', $yearId)->where('round', $round)
            ->whereIn('branch_id', $releases->keys())
            ->when($levelId !== null, fn ($q) => $q->whereIn('enrollment_id', StudentEnrollment::withoutGlobalScopes()->importVisible()->where('study_year_id', $levelId)->select('id')))
            ->orderBy('id');

        foreach ($query->cursor() as $result) {
            if ($result->import_voided_at !== null) {
                continue; // voided by an import rollback
            }
            $enrollment = StudentEnrollment::withoutGlobalScopes()->find($result->enrollment_id);
            if ($enrollment !== null && $enrollment->import_voided_at === null) {
                yield $this->row($result, $enrollment, $releases[$result->branch_id]);
            }
        }
    }

    public function subjectRows(int $enrollmentId, string $round): iterable
    {
        foreach (SubjectResult::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)->where('round', $round)->orderBy('id')->cursor() as $s) {
            if ($s->import_voided_at !== null) {
                continue; // voided by an import rollback
            }
            yield [
                'subject_id' => (int) $s->subject_id, 'outcome' => $s->outcome, 'state' => $s->state, 'source' => $s->source,
                'detail' => $s->detail ?? [], 'first_round_exam' => ($s->detail ?? [])['first_round_exam'] ?? null, // M-13: excluded from the total, shown by documents
                'rule_set_version_id' => $s->rule_set_version_id === null ? null : (int) $s->rule_set_version_id,
            ];
        }
    }

    public function totalsOf(int $enrollmentId, string $round): array
    {
        $result = EnrollmentResult::withoutGlobalScopes()->importVisible()->where('enrollment_id', $enrollmentId)->where('round', $round)->first();
        if ($result === null || $result->import_voided_at !== null) {
            return [];
        }

        return array_intersect_key($result->detail ?? [], ['total_mark' => 1, 'total_max' => 1]);
    }

    private function releaseOf(int $enrollmentId, string $round): ?ResultRelease
    {
        $enrollment = StudentEnrollment::withoutGlobalScopes()->find($enrollmentId);
        if ($enrollment === null) {
            return null;
        }

        return ResultRelease::withoutGlobalScopes()->where('branch_id', $enrollment->branch_id)
            ->where('academic_year_id', $enrollment->academic_year_id)->where('round', $round)->first();
    }

    private function row(EnrollmentResult $result, StudentEnrollment $enrollment, ResultRelease $release): ResultRow
    {
        $student = Student::withoutGlobalScopes()->find($enrollment->student_id);
        $detail = $result->detail ?? [];
        $examTotal = $detail['exam_total'] ?? null;

        return new ResultRow(
            enrollment_id: (int) $result->enrollment_id,
            academic_year_id: (int) $result->academic_year_id,
            branch_id: (int) $result->branch_id,
            study_level_id: (int) $enrollment->study_year_id,
            round: $result->round,
            gender: $student?->gender,
            enrollment_type: (string) $enrollment->enrollment_type,
            is_blind: $student !== null && (bool) $student->has_disability && in_array($student->disability_type, Student::BLIND_DISABILITY_LABELS, true),
            percentage: $result->percentage === null ? null : (float) $result->percentage,
            exam_total: $examTotal === null ? null : (float) $examTotal,
            band_code: $result->grade_band,
            stat_outcome: $this->statOutcome($result, $enrollment),
            approval_state: in_array($release->state, self::APPROVED_STATES, true) ? 'APPROVED' : 'PRELIMINARY',
            source: $result->source,
            updated_at: $result->updated_at,
        );
    }

    /** The one place that turns the stored outcome into the statistics vocabulary (PASSED | FAILED | ABSENT | ABSENT_EXCUSED | TRANSFERRED | PENDING). */
    private function statOutcome(EnrollmentResult $result, StudentEnrollment $enrollment): string
    {
        if ($enrollment->annual_status === 'TRANSFERRED') {
            return 'TRANSFERRED';
        }
        $absent = $result->detail['all_absent'] ?? null;
        if ($absent === 'UNEXCUSED') {
            return 'ABSENT';
        }
        if ($absent === 'EXCUSED') {
            return 'ABSENT_EXCUSED';
        }

        return match ($result->outcome) {
            EnrollmentResult::OUTCOME_PROMOTED, EnrollmentResult::OUTCOME_GRADUATED => 'PASSED',
            EnrollmentResult::OUTCOME_FAILED, EnrollmentResult::OUTCOME_REPEAT => 'FAILED',
            default => 'PENDING', // SECOND_ROUND / SPECIAL_EXAM / SUPPLEMENTARY: decided by a later round
        };
    }
}
