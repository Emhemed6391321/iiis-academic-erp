<?php

namespace App\Services\Marks;

use App\Models\Department;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\User;

/**
 * Read model of the by-student entry screen (US2): every cell of one enrollment across its sheets, with per-cell editability,
 * plus the student's absence counter. Raw statuses only; whether absences block anything is decided by the RuleEngine (003) / 005.
 */
class StudentMarksViewBuilder
{
    public function __construct(private readonly MarksPeriodGate $gate) {}

    /** @return array<string, mixed> */
    public function build(StudentEnrollment $enrollment, User $actor, ?string $period = null, ?string $round = null): array
    {
        $student = Student::withoutGlobalScopes()->find($enrollment->student_id);
        $level = StudyYear::find($enrollment->study_year_id);
        $department = $enrollment->department_id ? Department::find($enrollment->department_id) : null;

        $marks = Mark::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)->orderBy('id')->get();
        $sheets = MarkSheet::withoutGlobalScopes()->whereIn('id', $marks->pluck('mark_sheet_id')->unique()->all())
            ->where('source', MarkSheet::SOURCE_ENTRY)->get()->keyBy('id');
        // the diploma exam is invisible to anyone without its own permission
        $visible = $sheets->filter(fn (MarkSheet $s) => $s->component !== MarkSheet::COMPONENT_DIPLOMA_EXAM || $actor->hasPermission('marks.enter_diploma'));
        $marks = $marks->filter(fn (Mark $m) => $visible->has($m->mark_sheet_id));

        // the absence counter looks at every visible sheet of the student, whatever filter the screen applies
        $unexcused = $marks->where('entry_status', Mark::ABSENT_UNEXCUSED)->count();
        $excused = $marks->where('entry_status', Mark::ABSENT_EXCUSED)->count();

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
                    'editable' => SheetViewBuilder::canEnter($actor, $sheet) && $m->roster_state === Mark::ROSTER_ACTIVE && ($open || $m->unlock_request_id !== null),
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
            'absence' => ['unexcused' => $unexcused, 'excused' => $excused, 'blocking' => $unexcused],
            'cells' => $cells,
        ];
    }
}
