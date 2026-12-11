<?php

namespace App\Services\Marks;

use App\Exceptions\Marks\InvalidMarkInput;
use App\Exceptions\Marks\MarksException;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\User;
use App\Services\Academic\RuleSetResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Level-wide conveniences over the single-sheet services: every sheet still goes through SheetFactory and SheetStateMachine. */
class BulkSheetService
{
    public function __construct(
        private readonly SheetFactory $factory,
        private readonly SheetStateMachine $machine,
        private readonly RuleSetResolver $rules,
    ) {}

    /**
     * Opens one sheet per subject of the level that has a rule in the year's rule set.
     *
     * @return array{created: int, existing: int, refused: array<int, array{subject_id: int, subject_name: ?string, message: string}>}
     */
    public function openLevel(User $actor, int $branchId, int $yearId, int $levelId, string $periodKey, string $round): array
    {
        $level = StudyYear::findOrFail($levelId);
        $version = $this->rules->effectiveVersion($yearId)
            ?? throw new InvalidMarkInput('لا توجد حزمة قواعد منشورة لهذا العام الدراسي، فلا يمكن فتح كشف.', InvalidMarkInput::VALIDATION, ['rule_set' => 'missing']);
        $snapshot = $this->rules->snapshotOf($version);

        $subjects = Subject::active()->where('study_year_id', $level->id)->orderBy('default_name')->get()
            ->filter(fn (Subject $s) => isset($snapshot->rules[(int) $level->level_order][$s->id]));
        if ($round !== 'FIRST') {
            $confirmed = DB::table('round_assignments as ra')->join('round_assignment_subjects as ras', 'ras.round_assignment_id', '=', 'ra.id')
                ->where('ra.branch_id', $branchId)->where('ra.academic_year_id', $yearId)->where('ra.round', $round)->where('ra.status', 'CONFIRMED')
                ->pluck('ras.subject_id')->map(fn ($i) => (int) $i)->flip();
            $subjects = $subjects->filter(fn (Subject $s) => $confirmed->has($s->id));
        }

        $created = $existing = 0;
        $refused = [];
        $workCause = false;
        foreach ($subjects as $subject) {
            try {
                [, $new] = $this->factory->open($actor, $branchId, [
                    'academic_year_id' => $yearId, 'study_level_id' => $level->id, 'subject_id' => $subject->id, 'period_key' => $periodKey, 'round' => $round,
                ]);
                $new ? $created++ : $existing++;
            } catch (InvalidMarkInput|PeriodClosedException $e) {
                // a failure before anything opened is a request-wide cause (closed period, legacy or closed year): refuse it whole.
                // A subject without a period exam is its own cause: the other subjects of the level still open.
                $ownCause = $e instanceof InvalidMarkInput && (isset($e->errors['period_exam']) || isset($e->errors['period_work']));
                $workCause = $workCause || ($e instanceof InvalidMarkInput && isset($e->errors['period_work']));
                if ($created + $existing === 0 && ! $ownCause) {
                    throw $e;
                }
                $refused[] = ['subject_id' => $subject->id, 'subject_name' => $subject->nameIn($yearId), 'message' => $e->getMessage()];
            }
        }
        if ($created + $existing === 0 && $refused !== [] && $workCause) {
            throw new InvalidMarkInput(SheetFactory::WORK_SHEET_OLD_LIMITS, InvalidMarkInput::VALIDATION, ['period_work' => 'old_limits']);
        }
        if ($created + $existing === 0 && $refused !== []) {
            throw new InvalidMarkInput('قواعد هذه المرحلة لا تحدد درجة لامتحان الفترة. حدّدها في «تعديل القواعد» ثم انشر القواعد.', InvalidMarkInput::VALIDATION, ['period_exam' => 'missing']);
        }

        return ['created' => $created, 'existing' => $existing, 'refused' => $refused];
    }

    /**
     * Branch approval of several sheets, each in its own transaction; one refusal never rolls back the others.
     *
     * @param  array<int, array{id: int, version: int}>  $items
     * @return array{approved: int[], refused: array<int, array{id: int, code: string, message: string}>}
     */
    public function approveMany(User $actor, array $items): array
    {
        $approved = [];
        $refused = [];
        foreach ($items as $item) {
            $id = (int) $item['id'];
            $sheet = MarkSheet::find($id); // BranchScope: a foreign branch's sheet is not found
            if ($sheet === null || ($sheet->component === MarkSheet::COMPONENT_DIPLOMA_EXAM && ! $actor->hasPermission('marks.enter_diploma'))) {
                $refused[] = ['id' => $id, 'code' => 'not_found', 'message' => 'الكشف غير موجود.'];

                continue;
            }
            if (SectionScope::sheetHasForeign($sheet, $actor)) {
                $refused[] = ['id' => $id, 'code' => 'forbidden', 'message' => SectionScope::APPROVE_REFUSED];

                continue;
            }
            try {
                $this->machine->approveBranch($sheet, $actor, (int) $item['version']);
                $approved[] = $id;
            } catch (MarksException $e) {
                $refused[] = ['id' => $id, 'code' => $e->errorCode, 'message' => $e->getMessage()];
            } catch (PeriodClosedException $e) {
                $refused[] = ['id' => $id, 'code' => 'period_closed', 'message' => $e->getMessage()];
            }
        }

        return ['approved' => $approved, 'refused' => $refused];
    }

    /**
     * Required and filled required cells of the ACTIVE roster per sheet, in one grouped query (same definition as the single sheet view).
     *
     * @param  int[]  $sheetIds
     * @return array<int, array{required: int, filled_required: int}>
     */
    public function progressFor(array $sheetIds, User $user): array
    {
        if ($sheetIds === []) {
            return [];
        }
        $query = Mark::withoutGlobalScopes()->importVisible()
            ->whereIn('marks.mark_sheet_id', $sheetIds)->where('marks.roster_state', Mark::ROSTER_ACTIVE)->where('marks.is_required', true);
        if ($user->isSectionRestricted()) {
            // a section user counts their own slice only, as the single sheet view does
            $query->join('student_enrollments as se', 'se.id', '=', 'marks.enrollment_id')->whereIn('se.department_id', $user->sectionIds());
        }
        $out = [];
        foreach ($query->groupBy('marks.mark_sheet_id')
            ->selectRaw("marks.mark_sheet_id as sid, count(*) as required, sum(case when marks.entry_status != 'EMPTY' then 1 else 0 end) as filled")->get() as $r) {
            $out[(int) $r->sid] = ['required' => (int) $r->required, 'filled_required' => (int) $r->filled];
        }

        return $out;
    }

    /** @param  Collection<int, MarkSheet>  $sheets */
    public static function withProgress(Collection $sheets, array $progress): array
    {
        return $sheets->map(fn (MarkSheet $s) => SheetViewBuilder::sheetSummary($s) + [
            'required' => $progress[$s->id]['required'] ?? 0,
            'filled_required' => $progress[$s->id]['filled_required'] ?? 0,
        ])->values()->all();
    }
}
