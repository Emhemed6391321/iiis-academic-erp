<?php

namespace App\Services\Marks;

use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\EvaluationContext;
use App\Domain\Rules\Input\SubjectMarks;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkApprovalEvent;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\UnlockRequest;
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
        'P1_EXAM' => ['P1', 'exam'], 'P2_EXAM' => ['P2', 'exam'],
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
            'return_reason' => $s->status === MarkSheet::STATUS_RETURNED ? $s->return_reason : null,
        ];
    }

    /** @return array<string, mixed> */
    public function build(MarkSheet $sheet, User $actor, ?int $group = null): array
    {
        $marks = Mark::withoutGlobalScopes()->importVisible()->where('mark_sheet_id', $sheet->id)->orderBy('id')->get();
        $enrollments = \App\Models\StudentEnrollment::withoutGlobalScopes()->whereIn('id', $marks->pluck('enrollment_id'))->get()->keyBy('id');
        // a user limited to sections sees only their students; counters and totals below describe what they see
        $restricted = $actor->isSectionRestricted();
        $hasForeign = false;
        if ($restricted) {
            $mine = $actor->sectionIds();
            $inScope = fn (Mark $m) => in_array((int) ($enrollments[$m->enrollment_id]->department_id ?? 0), $mine, true);
            $hasForeign = $marks->contains(fn (Mark $m) => ! $inScope($m));
            $marks = $marks->filter($inScope)->values();
            $keep = array_flip($marks->pluck('enrollment_id')->all());
            $enrollments = $enrollments->filter(fn ($e, $id) => isset($keep[$id]));
        }
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $level = StudyYear::find($sheet->study_level_id);
        $levelOrder = (int) ($level?->level_order ?? 1);
        $subject = Subject::find($sheet->subject_id);
        $preview = $this->preview($sheet, $marks, $enrollments, $students, $levelOrder);
        $canEnter = $this->canEnter($actor, $sheet);
        $open = in_array($sheet->status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true) && $sheet->source === MarkSheet::SOURCE_ENTRY;

        // US7: a cell is editable only inside an open period (a super_admin may override, audited, on save); M-7: a cell opened by an approved unlock request stays editable after the period closed
        $period = $this->gate->status($sheet->period_key, $sheet->branch_id, $sheet->academic_year_id, $levelOrder);
        $periodOpen = $period['open'] || $actor->isSuperAdmin();

        $unlocks = $this->openUnlocks($marks);
        $canRequestUnlock = $actor->hasPermission('marks.unlock_request') && ! $open;
        $cells = $marks->map(function (Mark $m) use ($enrollments, $students, $preview, $canEnter, $open, $unlocks, $canRequestUnlock, $periodOpen, $sheet): array {
            $enrollment = $enrollments[$m->enrollment_id] ?? null;
            $student = $enrollment ? ($students[$enrollment->student_id] ?? null) : null;

            return [
                'mark_id' => $m->id,
                'enrollment_id' => $m->enrollment_id,
                'student_name' => $student?->full_name,
                'academic_number' => $student?->academic_number,
                'gender' => $student?->gender,
                'enrollment_type' => $enrollment?->enrollment_type,
                'department_id' => $enrollment?->department_id,
                'value' => $m->raw_value !== null ? (float) $m->raw_value : null,
                'status' => $m->entry_status,
                'version' => (int) $m->version,
                'is_required' => (bool) $m->is_required,
                'max_value' => $m->max_value !== null ? (float) $m->max_value : null,
                'min_value' => $m->min_value !== null ? (float) $m->min_value : null,
                'roster_state' => $m->roster_state,
                'no_rule' => $m->max_value === null && $sheet->source === MarkSheet::SOURCE_ENTRY,
                'editable' => $canEnter && ! ($m->max_value === null && $sheet->source === MarkSheet::SOURCE_ENTRY) && ($periodOpen || $m->unlock_request_id !== null) && $m->roster_state === Mark::ROSTER_ACTIVE && ($open || $m->unlock_request_id !== null),
                'derived' => $preview[$m->enrollment_id] ?? null,
                // US5 BEGIN: the single-cell unlock state of this cell
                'unlock' => $unlocks[$m->id] ?? null,
                'can_request_unlock' => $canRequestUnlock && $m->roster_state === Mark::ROSTER_ACTIVE && ! isset($unlocks[$m->id]),
                // US5 END
            ];
        })->sort(fn (array $a, array $b) => SeatNumberGenerator::compareNames($a['student_name'], $b['student_name']) ?: $a['mark_id'] <=> $b['mark_id'])->values();
        // US2 group mode: the roster slice of one section/department; progress and totals still describe the whole sheet
        $groups = $this->groups($cells);
        $cells = ($group === null ? $cells : $cells->where('department_id', $group))->values()->all();

        $required = $marks->where('is_required', true)->where('roster_state', Mark::ROSTER_ACTIVE);
        // the page shows regular and انتساب students on separate tabs, each with its own progress
        $byType = [];
        foreach (['REGULAR', 'INTISAB'] as $type) {
            $part = $required->filter(fn (Mark $m) => ((string) ($enrollments[$m->enrollment_id]->enrollment_type ?? 'REGULAR') === 'INTISAB' ? 'INTISAB' : 'REGULAR') === $type);
            $byType[$type] = ['required' => $part->count(), 'filled_required' => $part->where('entry_status', '!=', Mark::EMPTY)->count()];
        }

        return [
            'sheet' => self::sheetSummary($sheet) + [
                'subject_name' => $subject?->nameIn($sheet->academic_year_id),
                'level_name' => $level?->name ?? null,
                'level_order' => $levelOrder,
                'locked' => ! $open,
            ],
            'period' => $period,
            'window_closes_at' => $period['until'], // US7: end of the window (or of this branch's extension); null when the period is not configured
            'progress' => [
                'total' => $marks->count(),
                'required' => $required->count(),
                'filled_required' => $required->where('entry_status', '!=', Mark::EMPTY)->count(),
                'by_type' => $byType,
            ],
            'can_enter' => $canEnter,
            'can_reapprove' => ! $hasForeign && $actor->hasPermission('marks.approve_branch') && $marks->whereNotNull('unlock_request_id')->isNotEmpty(), // US5
            'can_return_late' => ! $sheet->requires_central && CentralQueueBuilder::canSee($actor) && $actor->hasPermission('marks.approve_central')
                && app(SheetStateMachine::class)->hasLateStudents($sheet),
            'groups' => $groups,
            'section_restricted' => $restricted,
            'can_approve' => ! $hasForeign && $actor->hasPermission('marks.approve_branch') && in_array($sheet->status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true) && $sheet->source === MarkSheet::SOURCE_ENTRY,
            'cells' => $cells,
        ];
    }

    /**
     * US5: open (PENDING or APPROVED) unlock requests of the sheet's cells, keyed by mark id. `changed` tells whether an
     * approved cell was saved since it was opened (the re-approval asks the branch to confirm the unchanged ones).
     *
     * @param  Collection<int, Mark>  $marks
     * @return array<int, array{id: int, number: string, status: string, changed: bool}>
     */
    private function openUnlocks(Collection $marks): array
    {
        $rows = UnlockRequest::withoutGlobalScopes()->whereIn('mark_id', $marks->pluck('id'))
            ->whereIn('status', [UnlockRequest::PENDING, UnlockRequest::APPROVED])->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $baseline = [];
        foreach (MarkApprovalEvent::where('action', 'UNLOCK_OPEN')->whereIn('unlock_request_id', $rows->pluck('id'))->get() as $event) {
            $baseline[$event->unlock_request_id] = json_decode((string) $event->note, true)['version'] ?? null;
        }
        $byId = $marks->keyBy('id');
        $out = [];
        foreach ($rows as $r) {
            $opened = $baseline[$r->id] ?? null;
            $out[$r->mark_id] = [
                'id' => $r->id, 'number' => $r->request_number, 'status' => $r->status,
                'changed' => $opened !== null && (int) ($byId[$r->mark_id]->version ?? 0) > (int) $opened,
            ];
        }

        return $out;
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
        $byEnrollment = Mark::withoutGlobalScopes()->importVisible()->whereIn('mark_sheet_id', $siblings->keys())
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
            $rule = $snapshot->rule($levelOrder, (int) $sheet->subject_id, (string) $enrollment->enrollment_type);
            foreach ($byEnrollment[$m->enrollment_id] ?? [] as $cell) {
                [$term, $field] = self::TERM_OF_PERIOD[$siblings[$cell->mark_sheet_id]->period_key];
                if ($rule !== null && ! $rule->hasCell($term, $field)) {
                    continue; // the same as the result computation: a period this enrollment type has no part in
                }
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
