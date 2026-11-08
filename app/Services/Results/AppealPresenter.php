<?php

namespace App\Services\Results;

use App\Models\Branch;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\UnlockRequest;
use App\Models\Results\Appeal;
use App\Models\Results\AppealSubject;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Support\AcademicLabels;
use Illuminate\Support\Collection;

/**
 * The one shape in which an appeal leaves the server (API and page): Arabic labels next to every code, the three-way comparison
 * flags per subject, no vault path. Reads only; never changes a status.
 */
final class AppealPresenter
{
    /**
     * @param  Collection<int, Appeal>  $appeals
     * @return list<array<string, mixed>>
     */
    public function many(Collection $appeals, bool $withCandidates = false): array
    {
        if ($appeals->isEmpty()) {
            return [];
        }
        $subjects = AppealSubject::whereIn('appeal_id', $appeals->pluck('id'))->orderBy('id')->get()->groupBy('appeal_id');
        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $appeals->pluck('enrollment_id'))->get()->keyBy('id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $branches = Branch::query()->whereIn('id', $appeals->pluck('branch_id'))->pluck('name', 'id');
        $names = Subject::query()->whereIn('id', $subjects->flatten()->pluck('subject_id')->unique())->get()->keyBy('id');
        $unlocks = UnlockRequest::withoutGlobalScopes()->whereIn('id', $subjects->flatten()->pluck('unlock_request_id')->filter()->unique())->get()->keyBy('id');

        return $appeals->map(function (Appeal $a) use ($subjects, $enrollments, $students, $branches, $names, $unlocks, $withCandidates): array {
            $enrollment = $enrollments[$a->enrollment_id] ?? null;
            $yearId = (int) ($enrollment?->academic_year_id ?? 0);
            $lines = ($subjects[$a->id] ?? collect())->map(fn (AppealSubject $s) => $this->subject($a, $s, $names[$s->subject_id] ?? null, $yearId, $unlocks, $withCandidates))->values()->all();
            $pending = collect($lines)->contains(fn ($l) => in_array($l['unlock_status'], ['PENDING', 'APPROVED'], true));

            return [
                'id' => (int) $a->id,
                'appeal_number' => $a->appeal_number,
                'status' => $a->status,
                'status_label' => AppealLabels::status($a->status),
                'round' => $a->round,
                'round_label' => ResultLabels::round($a->round),
                'branch_id' => (int) $a->branch_id,
                'branch_name' => $branches[$a->branch_id] ?? null,
                'enrollment_id' => (int) $a->enrollment_id,
                'student_name' => $students[$enrollment?->student_id]?->full_name,
                'filing_reason' => $a->filing_reason,
                'filed_at' => $a->filed_at?->toIso8601String(),
                'deadline_at' => $a->deadline_at?->toIso8601String(),
                'branch_report' => $a->branch_report,
                'has_report' => $a->report_file_path !== null,
                'report_name' => $a->report_file_name,
                'decided_at' => $a->decided_at?->toIso8601String(),
                'decision_notes' => $a->decision_notes,
                'correction_pending' => $pending,
                'subjects' => $lines,
            ];
        })->all();
    }

    /** @return array<string, mixed> */
    public function one(Appeal $appeal, bool $withCandidates = true): array
    {
        return $this->many(collect([$appeal]), $withCandidates)[0];
    }

    /** @param  Collection<int, UnlockRequest>  $unlocks */
    private function subject(Appeal $appeal, AppealSubject $s, ?Subject $subject, int $yearId, Collection $unlocks, bool $withCandidates): array
    {
        $system = $s->recorded_mark_snapshot === null ? null : (float) $s->recorded_mark_snapshot;
        $inside = $s->inside_paper_value === null ? null : (float) $s->inside_paper_value;
        $outside = $s->outside_paper_value === null ? null : (float) $s->outside_paper_value;
        $teacher = $s->teacher_sheet_value === null ? null : (float) $s->teacher_sheet_value;
        $unlock = $s->unlock_request_id === null ? null : ($unlocks[$s->unlock_request_id] ?? null);

        return [
            'subject_id' => (int) $s->subject_id,
            'subject_name' => $subject?->nameIn($yearId),
            'recorded_mark' => $system,
            'inside_paper_value' => $inside,
            'outside_paper_value' => $outside,
            'teacher_sheet_value' => $teacher,
            'inside_vs_outside_match' => $inside === null || $outside === null ? null : $this->same($inside, $outside),
            'system_vs_paper_match' => $this->systemVsPaper($system, $inside, $outside),
            'system_vs_teacher_match' => $system === null || $teacher === null ? null : $this->same($system, $teacher),
            'review_outcome' => $s->review_outcome,
            'review_outcome_label' => AppealLabels::reviewOutcome($s->review_outcome),
            'corrected_value' => $s->corrected_value === null ? null : (float) $s->corrected_value,
            'mark_id' => $s->mark_id === null ? null : (int) $s->mark_id,
            'unlock_request_number' => $unlock?->request_number,
            'unlock_status' => $unlock?->status,
            'unlock_status_label' => $unlock === null ? null : AppealLabels::unlock($unlock->status),
            'candidate_marks' => $withCandidates ? $this->candidates($appeal, (int) $s->subject_id) : [],
        ];
    }

    private function systemVsPaper(?float $system, ?float $inside, ?float $outside): ?bool
    {
        if ($system === null || ($inside === null && $outside === null)) {
            return null;
        }
        if ($inside !== null && $outside !== null && ! $this->same($inside, $outside)) {
            return false; // the two papers disagree: the system value cannot match "the paper"
        }

        return $this->same($system, $inside ?? $outside);
    }

    private function same(float $a, float $b): bool
    {
        return abs($a - $b) < 0.005;
    }

    /** @return list<array{id: int, label: string, value: ?float}> the cells of the subject in that round the reviewer may pick */
    private function candidates(Appeal $appeal, int $subjectId): array
    {
        $sheets = MarkSheet::withoutGlobalScopes()->where('subject_id', $subjectId)->where('round', $appeal->round)->where('branch_id', $appeal->branch_id)
            ->where('academic_year_id', StudentEnrollment::withoutGlobalScopes()->whereKey($appeal->enrollment_id)->value('academic_year_id'))->get()->keyBy('id');

        return Mark::withoutGlobalScopes()->where('enrollment_id', $appeal->enrollment_id)->whereIn('mark_sheet_id', $sheets->keys())
            ->where('roster_state', Mark::ROSTER_ACTIVE)->orderBy('id')->get()->map(fn (Mark $m) => [
                'id' => (int) $m->id,
                'label' => AcademicLabels::period($sheets[$m->mark_sheet_id]->period_key) . ($sheets[$m->mark_sheet_id]->component === 'COURSEWORK' ? ' - أعمال' : ' - امتحان'),
                'value' => $m->raw_value === null ? null : (float) $m->raw_value,
            ])->all();
    }
}
