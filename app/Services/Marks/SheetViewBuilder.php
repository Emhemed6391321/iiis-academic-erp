<?php

namespace App\Services\Marks;

use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\EvaluationContext;
use App\Domain\Rules\Input\SubjectMarks;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\RuleSetVersion;
use App\Models\Student;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\User;
use App\Services\Academic\RuleSetResolver;
use Illuminate\Support\Collection;

/**
 * Read model of one sheet for the entry screen and the show endpoint: cells with their per-cell editability and a
 * derived preview. The preview is computed on read by the pure RuleEngine from the sheet's bound rule-set version and the
 * raw marks of the sibling sheets (coursework / exam / period of the same subject); nothing derived is stored.
 */
class SheetViewBuilder
{
    /** period_key => [rule term key, field] */
    private const TERM_OF_PERIOD = [
        'S1_COURSEWORK' => ['S1', 'coursework'], 'S1_EXAM' => ['S1', 'exam'],
        'S2_COURSEWORK' => ['S2', 'coursework'], 'S2_EXAM' => ['S2', 'exam'],
        'P1_COURSEWORK' => ['P1', 'coursework'], 'P2_COURSEWORK' => ['P2', 'coursework'],
        'DIPLOMA_FINAL' => ['FINAL', 'exam'],
    ];

    public function __construct(
        private readonly RuleSetResolver $rules,
        private readonly RuleEngine $engine,
        private readonly MarksPeriodGate $gate,
    ) {}

    public static function sheetSummary(MarkSheet $s): array
    {
        return [
            'id' => $s->id, 'branch_id' => $s->branch_id, 'academic_year_id' => $s->academic_year_id,
            'study_level_id' => $s->study_level_id, 'subject_id' => $s->subject_id, 'period_key' => $s->period_key,
            'round' => $s->round, 'component' => $s->component, 'source' => $s->source, 'status' => $s->status,
            'requires_central' => (bool) $s->requires_central, 'rule_set_version_id' => $s->rule_set_version_id,
            'teacher_name' => $s->teacher_name, 'reapproval' => (bool) $s->reapproval, 'version' => (int) $s->version,
        ];
    }

    /** @return array<string, mixed> */
    public function build(MarkSheet $sheet, User $actor, ?int $group = null): array
    {
        $marks = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->orderBy('id')->get();
        $enrollments = \App\Models\StudentEnrollment::withoutGlobalScopes()->whereIn('id', $marks->pluck('enrollment_id'))->get()->keyBy('id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $level = StudyYear::find($sheet->study_level_id);
        $levelOrder = (int) ($level?->level_order ?? 1);
        $subject = Subject::find($sheet->subject_id);
        $preview = $this->preview($sheet, $marks, $enrollments, $students, $levelOrder);
        $canEnter = $this->canEnter($actor, $sheet);
        $open = in_array($sheet->status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true) && $sheet->source === MarkSheet::SOURCE_ENTRY;

        $cells = $marks->map(function (Mark $m) use ($enrollments, $students, $preview, $canEnter, $open): array {
            $enrollment = $enrollments[$m->enrollment_id] ?? null;
            $student = $enrollment ? ($students[$enrollment->student_id] ?? null) : null;

            return [
                'mark_id' => $m->id,
                'enrollment_id' => $m->enrollment_id,
                'student_name' => $student?->full_name,
                'academic_number' => $student?->academic_number,
                'enrollment_type' => $enrollment?->enrollment_type,
                'department_id' => $enrollment?->department_id,
                'value' => $m->raw_value !== null ? (float) $m->raw_value : null,
                'status' => $m->entry_status,
                'version' => (int) $m->version,
                'is_required' => (bool) $m->is_required,
                'max_value' => $m->max_value !== null ? (float) $m->max_value : null,
                'min_value' => $m->min_value !== null ? (float) $m->min_value : null,
                'roster_state' => $m->roster_state,
                'editable' => $canEnter && $m->roster_state === Mark::ROSTER_ACTIVE && ($open || $m->unlock_request_id !== null),
                'derived' => $preview[$m->enrollment_id] ?? null,
            ];
        })->values();
        // US2 group mode: the roster slice of one section/department; progress and totals still describe the whole sheet
        $groups = $this->groups($cells);
        $cells = ($group === null ? $cells : $cells->where('department_id', $group))->values()->all();

        $required = $marks->where('is_required', true)->where('roster_state', Mark::ROSTER_ACTIVE);

        return [
            'sheet' => self::sheetSummary($sheet) + [
                'subject_name' => $subject?->nameIn($sheet->academic_year_id),
                'level_name' => $level?->name ?? null,
                'level_order' => $levelOrder,
                'locked' => ! $open,
            ],
            'period' => $this->gate->status($sheet->period_key, $sheet->branch_id, $sheet->academic_year_id, $levelOrder),
            'progress' => [
                'total' => $marks->count(),
                'required' => $required->count(),
                'filled_required' => $required->where('entry_status', '!=', Mark::EMPTY)->count(),
            ],
            'can_enter' => $canEnter,
            'groups' => $groups,
            'can_approve' => $actor->hasPermission('marks.approve_branch') && in_array($sheet->status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true) && $sheet->source === MarkSheet::SOURCE_ENTRY,
            'cells' => $cells,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $cells
     * @return array<int, array{id: int, name: string}>  the sections present on the sheet, for the group selector
     */
    private function groups(Collection $cells): array
    {
        $ids = $cells->pluck('department_id')->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return \App\Models\Department::whereIn('id', $ids->all())->orderBy('name')->get(['id', 'name'])
            ->map(fn ($d) => ['id' => (int) $d->id, 'name' => (string) $d->name])->values()->all();
    }

    /** Component-specific entry permission: diploma sheets need marks.enter_diploma, the others marks.enter. */
    public static function canEnter(User $user, MarkSheet $sheet): bool
    {
        return $user->hasPermission($sheet->component === MarkSheet::COMPONENT_DIPLOMA_EXAM ? 'marks.enter_diploma' : 'marks.enter');
    }

    /**
     * @param  Collection<int, Mark>  $marks
     * @return array<int, array<string, mixed>>  enrollment id => derived values (null entries are omitted)
     */
    private function preview(MarkSheet $sheet, Collection $marks, Collection $enrollments, Collection $students, int $levelOrder): array
    {
        if ($sheet->rule_set_version_id === null || ! isset(self::TERM_OF_PERIOD[$sheet->period_key])) {
            return [];
        }
        $version = RuleSetVersion::find($sheet->rule_set_version_id);
        if ($version === null) {
            return [];
        }
        $snapshot = $this->rules->snapshotOf($version);

        $siblings = MarkSheet::withoutGlobalScopes()
            ->where('branch_id', $sheet->branch_id)->where('academic_year_id', $sheet->academic_year_id)
            ->where('study_level_id', $sheet->study_level_id)->where('subject_id', $sheet->subject_id)
            ->where('round', $sheet->round)->where('source', MarkSheet::SOURCE_ENTRY)
            ->whereIn('period_key', array_keys(self::TERM_OF_PERIOD))->get()->keyBy('id');
        $byEnrollment = Mark::withoutGlobalScopes()->whereIn('mark_sheet_id', $siblings->keys())
            ->whereIn('enrollment_id', $marks->pluck('enrollment_id'))->get()->groupBy('enrollment_id');

        $out = [];
        foreach ($marks as $m) {
            $enrollment = $enrollments[$m->enrollment_id] ?? null;
            if ($enrollment === null) {
                continue;
            }
            $terms = [];
            $absence = SubjectMarks::ABSENCE_NONE;
            $cheating = false;
            foreach ($byEnrollment[$m->enrollment_id] ?? [] as $cell) {
                [$term, $field] = self::TERM_OF_PERIOD[$siblings[$cell->mark_sheet_id]->period_key];
                if ($cell->entry_status === Mark::VALUE) {
                    $terms[$term][$field] = $cell->raw_value;
                } elseif ($cell->entry_status === Mark::ABSENT_UNEXCUSED) {
                    $absence = SubjectMarks::ABSENCE_UNEXCUSED;
                } elseif ($cell->entry_status === Mark::ABSENT_EXCUSED && $absence === SubjectMarks::ABSENCE_NONE) {
                    $absence = SubjectMarks::ABSENCE_EXCUSED;
                } elseif ($cell->entry_status === Mark::CHEATING) {
                    $cheating = true;
                }
            }
            $exempt = (bool) ($students[$enrollment->student_id]->computer_exempt ?? false);
            $subjectMarks = SubjectMarks::fromArray($sheet->subject_id, [
                'terms' => $terms, 'absence' => $absence, 'cheating' => $cheating, 'exempt_requested' => $exempt,
            ]);
            $result = $this->engine->evaluateSubject($snapshot, $subjectMarks, new EvaluationContext($levelOrder, $enrollment->enrollment_type, $sheet->round, $exempt));
            $out[$m->enrollment_id] = [
                'subject_total' => $result->mark !== null ? $result->mark / 100 : null,
                'coursework' => $result->coursework !== null ? $result->coursework / 100 : null,
                'exam' => $result->exam !== null ? $result->exam / 100 : null,
                'max' => $result->max / 100,
                'result' => $result->status,
            ];
        }

        return $out;
    }
}
