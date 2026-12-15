<?php

namespace App\Services\Marks;

use App\Exceptions\Marks\MarksException;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\User;
use App\Services\Academic\RuleSetResolver;
use Illuminate\Support\Collection;

/**
 * By-student entry shows every course of the student, not only the sheets someone already opened.
 *  - subjects(): the student's courses = active subjects of the level that have a rule in the year's rule set and belong to
 *    no section or to the student's section (the same filter as BulkSheetService::openLevel and the roster resolver);
 *  - missing(): first-round (subject, period) pairs of an OPEN period where the student has no cell yet;
 *  - prepare(): on an explicit POST, opens those sheets through SheetFactory (never lazily on a read) and adds the student
 *    to an already open sheet built before the enrollment (SheetFactory::syncRoster).
 */
class StudentSheetsPreparer
{
    /** First-round periods of each level kind, in screen order. */
    private const PERIODS_LEVELS_ONE_TWO = ['S1_COURSEWORK', 'S1_EXAM', 'S2_COURSEWORK', 'S2_EXAM'];

    private const PERIODS_LEVEL_THREE = ['P1_COURSEWORK', 'P1_EXAM', 'P2_COURSEWORK', 'P2_EXAM', 'DIPLOMA_FINAL'];

    public function __construct(
        private readonly RuleSetResolver $rules,
        private readonly MarksPeriodGate $gate,
        private readonly SheetFactory $factory,
    ) {}

    /** @return Collection<int, Subject> */
    public function subjects(StudentEnrollment $enrollment): Collection
    {
        $level = StudyYear::find($enrollment->study_year_id);
        $version = $level ? $this->rules->effectiveVersion((int) $enrollment->academic_year_id) : null;
        if ($version === null) {
            return collect();
        }
        $snapshot = $this->rules->snapshotOf($version);
        $levelOrder = (int) $level->level_order;

        return Subject::active()->where('study_year_id', $level->id)
            ->where(fn ($q) => $q->whereNull('department_id')->when($enrollment->department_id !== null, fn ($q) => $q->orWhere('department_id', $enrollment->department_id)))
            ->orderBy('default_name')->get()
            ->filter(fn (Subject $s) => isset($snapshot->rules[$levelOrder][$s->id]))
            ->values();
    }

    /** @return string[] the first-round periods the actor may open for this level */
    public function periodsFor(StudentEnrollment $enrollment, User $actor): array
    {
        $levelOrder = (int) StudyYear::whereKey($enrollment->study_year_id)->value('level_order');
        if ($levelOrder !== 3) {
            return $actor->hasPermission('marks.enter') ? self::PERIODS_LEVELS_ONE_TWO : [];
        }

        return array_values(array_filter(self::PERIODS_LEVEL_THREE, fn (string $p) => $actor->hasPermission(
            SheetFactory::componentFor($p) === MarkSheet::COMPONENT_DIPLOMA_EXAM ? 'marks.enter_diploma' : 'marks.enter'
        )));
    }

    /**
     * Pairs the actor could add now: the period is open for the student's branch and the student has no cell for the subject in it.
     *
     * @return array<int, array{subject_id: int, period_key: string}>
     */
    public function missing(StudentEnrollment $enrollment, User $actor): array
    {
        $periods = $this->periodsFor($enrollment, $actor);
        if ($periods === []) {
            return [];
        }
        $levelOrder = (int) StudyYear::whereKey($enrollment->study_year_id)->value('level_order');
        $open = array_values(array_filter($periods, fn (string $p) => $this->gate->isOpen($p, (int) $enrollment->branch_id, (int) $enrollment->academic_year_id, $levelOrder)));
        if ($open === []) {
            return [];
        }

        $have = Mark::withoutGlobalScopes()->where('marks.enrollment_id', $enrollment->id)
            ->join('mark_sheets', 'mark_sheets.id', '=', 'marks.mark_sheet_id')
            ->where('mark_sheets.round', 'FIRST')
            // a moved student's empty cell on the old branch's sheet does not stand for a mark; the new branch enters it
            ->where(fn ($q) => $q->where('mark_sheets.branch_id', $enrollment->branch_id)->orWhere(fn ($q) => $q->entered()))
            ->get(['mark_sheets.subject_id', 'mark_sheets.period_key'])
            ->map(fn ($r) => $r->subject_id . ':' . $r->period_key)->flip();

        // a period the student's rules hold no mark in (Intisab: coursework and the first-semester exam) is never missing
        $version = $this->rules->effectiveVersion((int) $enrollment->academic_year_id);
        $snapshot = $version !== null ? $this->rules->snapshotOf($version) : null;
        $takesPart = function (int $subjectId, string $period) use ($snapshot, $enrollment): bool {
            if ($snapshot === null) {
                return true;
            }
            $limits = $this->rules->limitsFor($snapshot, $subjectId, (string) $enrollment->enrollment_type, SheetFactory::limitComponent((string) SheetFactory::componentFor($period)), false, $period);

            return $limits === null || $limits->max > 0;
        };

        $out = [];
        foreach ($this->subjects($enrollment) as $subject) {
            foreach ($open as $period) {
                if (! $have->has($subject->id . ':' . $period) && $takesPart((int) $subject->id, $period)) {
                    $out[] = ['subject_id' => (int) $subject->id, 'period_key' => $period];
                }
            }
        }

        return $out;
    }

    /**
     * Opens the missing sheets and adds the student to open sheets that predate the enrollment. One refusal never stops the rest.
     *
     * @return array{added: int, refused: array<int, array{subject_name: ?string, period_key: string, message: string}>}
     */
    public function prepare(StudentEnrollment $enrollment, User $actor): array
    {
        $added = 0;
        $refused = [];
        $yearId = (int) $enrollment->academic_year_id;
        foreach ($this->missing($enrollment, $actor) as $pair) {
            try {
                [$sheet, $created] = $this->factory->open($actor, (int) $enrollment->branch_id, [
                    'academic_year_id' => $yearId, 'study_level_id' => (int) $enrollment->study_year_id,
                    'subject_id' => $pair['subject_id'], 'period_key' => $pair['period_key'], 'round' => 'FIRST',
                ]);
                if (! $created && in_array($sheet->status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true)) {
                    $this->factory->syncRoster($sheet, $actor);
                }
                $onSheet = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $enrollment->id)->exists();
                if ($onSheet) {
                    $added++;

                    continue;
                }
                $message = $created || in_array($sheet->status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true)
                    ? 'الطالب غير مقيد قيداً فعالاً في هذه المرحلة.'
                    : 'الكشف معتمد، ولا يضاف إليه طالب إلا بعد فك اعتماده.';
                $refused[] = ['subject_name' => Subject::find($pair['subject_id'])?->nameIn($yearId), 'period_key' => $pair['period_key'], 'message' => $message];
            } catch (MarksException|PeriodClosedException $e) {
                $refused[] = ['subject_name' => Subject::find($pair['subject_id'])?->nameIn($yearId), 'period_key' => $pair['period_key'], 'message' => $e->getMessage()];
            }
        }

        return ['added' => $added, 'refused' => $refused];
    }
}
