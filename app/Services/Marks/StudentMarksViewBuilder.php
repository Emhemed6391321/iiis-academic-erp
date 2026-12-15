<?php

namespace App\Services\Marks;

use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\RuleSetVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Read model of the by-student entry screen (US2): every cell of one enrollment across its sheets, with per-cell editability,
 * plus the student's absence counter. Raw statuses only; whether absences block anything is decided by the RuleEngine (003) / 005.
 */
class StudentMarksViewBuilder
{
    public function __construct(
        private readonly MarksPeriodGate $gate,
        private readonly StudentSheetsPreparer $preparer,
    ) {}

    /** @return array<string, mixed> */
    public function build(StudentEnrollment $enrollment, User $actor, ?string $period = null, ?string $round = null): array
    {
        $student = Student::withoutGlobalScopes()->find($enrollment->student_id);
        $level = StudyYear::find($enrollment->study_year_id);
        $department = $enrollment->department_id ? Department::find($enrollment->department_id) : null;

        $marks = Mark::withoutGlobalScopes()->importVisible()->where('enrollment_id', $enrollment->id)->orderBy('id')->get();
        $sheets = MarkSheet::withoutGlobalScopes()->importVisible()->whereIn('id', $marks->pluck('mark_sheet_id')->unique()->all())
            ->where('source', MarkSheet::SOURCE_ENTRY)->get()->keyBy('id');
        // the diploma exam is invisible to anyone without its own permission
        $visible = $sheets->filter(fn (MarkSheet $s) => $s->component !== MarkSheet::COMPONENT_DIPLOMA_EXAM || $actor->hasPermission('marks.enter_diploma'));
        // a moved student's cells on the old branch's sheets show only when they hold a counted mark
        $marks = $marks->filter(fn (Mark $m) => $visible->has($m->mark_sheet_id) && ((int) $visible[$m->mark_sheet_id]->branch_id === (int) $enrollment->branch_id
            || ($m->roster_state === Mark::ROSTER_ACTIVE && $m->entry_status !== Mark::EMPTY)));

        // exam absences (per subject cell) over every visible sheet, whatever filter the screen applies; kept apart from the attendance days
        $examUnexcused = $marks->where('entry_status', Mark::ABSENT_UNEXCUSED)->count();
        $examExcused = $marks->where('entry_status', Mark::ABSENT_EXCUSED)->count();
        $days = $this->attendanceDays($enrollment);
        $limit = $this->absenceLimit($enrollment, $sheets);

        $periodState = [];
        $subjects = [];
        $cells = $marks->filter(fn (Mark $m) => ($period === null || $visible[$m->mark_sheet_id]->period_key === $period)
            && ($round === null || $visible[$m->mark_sheet_id]->round === $round))
            ->map(function (Mark $m) use ($visible, $actor, &$periodState, &$subjects, $enrollment): array {
                /** @var MarkSheet $sheet */
                $sheet = $visible[$m->mark_sheet_id];
                $open = in_array($sheet->status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true);
                $periodKey = $sheet->period_key . ':' . $sheet->study_level_id;
                $periodState[$periodKey] ??= $this->gate->status($sheet->period_key, $sheet->branch_id, $sheet->academic_year_id, (int) StudyYear::whereKey($sheet->study_level_id)->value('level_order'))['open'];
                $subjects[$sheet->subject_id] ??= Subject::find($sheet->subject_id)?->nameIn($sheet->academic_year_id);

                return [
                    'mark_id' => $m->id,
                    'sheet_id' => $sheet->id,
                    'subject_name' => $subjects[$sheet->subject_id],
                    'period_key' => $sheet->period_key,
                    'round' => $sheet->round,
                    'component' => $sheet->component,
                    'sheet_status' => $sheet->status,
                    'value' => $m->raw_value !== null ? (float) $m->raw_value : null,
                    'status' => $m->entry_status,
                    'version' => (int) $m->version,
                    'is_required' => (bool) $m->is_required,
                    'max_value' => $m->max_value !== null ? (float) $m->max_value : null,
                    'min_value' => $m->min_value !== null ? (float) $m->min_value : null,
                    'roster_state' => $m->roster_state,
                    'period_open' => (bool) $periodState[$periodKey],
                    'editable' => SheetViewBuilder::canEnter($actor, $sheet) && ($actor->hasGlobalAccessScope() || (int) $actor->branch_id === (int) $sheet->branch_id) && $m->roster_state === Mark::ROSTER_ACTIVE && ($open || $m->unlock_request_id !== null)
                        && ($periodState[$periodKey] || $actor->isSuperAdmin() || $m->unlock_request_id !== null),
                ];
            })
            ->sortBy([['period_key', 'asc'], ['subject_name', 'asc'], ['mark_id', 'asc']])->values()->all();

        return [
            'enrollment' => [
                'id' => $enrollment->id,
                'student_name' => $student?->full_name,
                'academic_number' => $student?->academic_number,
                'enrollment_type' => $enrollment->enrollment_type,
                'level_name' => $level?->name,
                'department_name' => $department?->name,
                'annual_status' => $enrollment->annual_status,
            ],
            'periods' => $visible->pluck('period_key')->unique()->values()->all(),
            // client decision M-2: the blocking counter is DAYS of unexcused absence from the attendance table
            'absence' => ['unexcused' => $days['unexcused'], 'excused' => $days['excused'], 'blocking' => $days['unexcused'], 'limit' => $limit],
            'exam_absences' => ['unexcused' => $examUnexcused, 'excused' => $examExcused],
            'cells' => $cells,
            // every course of the student, so a course with no open sheet still shows on the screen
            'subjects' => $this->preparer->subjects($enrollment)->map(fn (Subject $s) => [
                'subject_id' => (int) $s->id,
                'subject_name' => $s->nameIn((int) $enrollment->academic_year_id),
                'has_cells' => $marks->contains(fn (Mark $m) => (int) $visible[$m->mark_sheet_id]->subject_id === (int) $s->id),
            ])->values()->all(),
            // first-round cells of an open period the student does not have yet; POST /marks/by-student/{id}/prepare adds them
            'missing' => count($this->preparer->missing($enrollment, $actor)),
        ];
    }

    /**
     * Distinct attendance days (student_attendance, read only) of the enrollment's student inside the academic year.
     * The year range comes from academic_years.start_date/end_date; a missing bound is left open, and a year with neither
     * falls back to the rows already linked to that year through student_attendance.academic_year_id.
     *
     * Public because feature 005 stores the same counter with the result (client decision M-2).
     *
     * @return array{unexcused: int, excused: int}
     */
    public function attendanceDays(StudentEnrollment $enrollment): array
    {
        $year = AcademicYear::withoutGlobalScopes()->find($enrollment->academic_year_id);
        $query = DB::table('student_attendance')->where('student_id', $enrollment->student_id);
        if ($year?->start_date === null && $year?->end_date === null) {
            $query->where('academic_year_id', $enrollment->academic_year_id);
        } else {
            if ($year->start_date !== null) {
                $query->whereDate('record_date', '>=', $year->start_date->toDateString());
            }
            if ($year->end_date !== null) {
                $query->whereDate('record_date', '<=', $year->end_date->toDateString());
            }
        }
        // the attendance screen writes ABSENT_UNEXCUSED / ABSENT_EXCUSED; plain ABSENT / EXCUSED are older rows
        $count = fn (array $statuses): int => (int) (clone $query)->whereIn('status', $statuses)->distinct()->count('record_date');

        return ['unexcused' => $count(['ABSENT', 'ABSENT_UNEXCUSED']), 'excused' => $count(['EXCUSED', 'ABSENT_EXCUSED'])];
    }

    /** Limit of unexcused absence days for the enrollment type, from the rule set the sheets were built on; null = no limit known. */
    private function absenceLimit(StudentEnrollment $enrollment, $sheets): ?int
    {
        $versionId = $sheets->pluck('rule_set_version_id')->filter()->first();
        $policy = $versionId ? RuleSetVersion::find($versionId)?->policy : null;
        $limit = $policy['second_round']['absence_limit_by_type'][$enrollment->enrollment_type] ?? null;

        return $limit === null ? null : (int) $limit;
    }
}
