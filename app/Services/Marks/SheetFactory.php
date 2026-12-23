<?php

namespace App\Services\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Contracts\Marks\SheetRosterResolver;
use App\Exceptions\Marks\InvalidMarkInput;
use App\Exceptions\Marks\SheetLockedException;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\OperationalWindow;
use App\Models\RuleSetVersion;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\User;
use App\Services\Academic\MarkLimits;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RuleSetVersionService;
use App\Services\Audit\AuditRecord;
use App\Services\Results\RoundAssignmentService;
use App\Support\Database\BusyRetry;
use App\Support\Marks\MarkSheetKey;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Opens a mark sheet on an explicit POST only (never lazily on a read). Everything that depends on the rules is
 * resolved here once and frozen: the rule-set version, whether the central step applies, and each cell's limits.
 * Opening a sheet writes no mark audit entry (only mark events do); the first use of a rule-set version is recorded
 * by RuleSetVersionService::markUsed.
 */
class SheetFactory
{
    /** Assessment period -> component of the marks it collects (research R2). REGISTRATION collects no marks. */
    public const COMPONENT_BY_PERIOD = [
        'S1_COURSEWORK' => MarkSheet::COMPONENT_COURSEWORK,
        'S2_COURSEWORK' => MarkSheet::COMPONENT_COURSEWORK,
        'P1_COURSEWORK' => MarkSheet::COMPONENT_PERIOD,
        'P2_COURSEWORK' => MarkSheet::COMPONENT_PERIOD,
        'P1_EXAM' => MarkSheet::COMPONENT_PERIOD_EXAM,
        'P2_EXAM' => MarkSheet::COMPONENT_PERIOD_EXAM,
        'S1_EXAM' => MarkSheet::COMPONENT_EXAM,
        'S2_EXAM' => MarkSheet::COMPONENT_EXAM,
        'SECOND_ROUND' => MarkSheet::COMPONENT_EXAM,
        'DIPLOMA_FINAL' => MarkSheet::COMPONENT_DIPLOMA_EXAM,
        'SECOND_ROUND_DIPLOMA' => MarkSheet::COMPONENT_DIPLOMA_EXAM,
    ];

    public const NO_PERIOD_EXAM = 'قواعد هذا المقرر لا تحدد درجة لامتحان الفترة. حدّدها في «تعديل القواعد» ثم انشر القواعد.';

    public const WORK_SHEET_OLD_LIMITS = 'كشف أعمال هذه الفترة رُصد قبل تقسيم درجتها إلى أعمال وامتحان. أفرغ درجاته (بعد فك اعتماده إن كان معتمداً) ثم افتح كشف الامتحان.';

    /** Components that belong to the third (diploma) level only; the others belong to levels 1 and 2. */
    private const LEVEL_THREE_COMPONENTS = [MarkSheet::COMPONENT_PERIOD, MarkSheet::COMPONENT_PERIOD_EXAM, MarkSheet::COMPONENT_DIPLOMA_EXAM];

    public function __construct(
        private readonly RuleSetResolver $rules,
        private readonly RuleSetVersionService $versions,
        private readonly SheetRosterResolver $roster,
        private readonly MarksPeriodGate $gate,
        private readonly MarksAuditor $auditor,
    ) {}

    /**
     * Who sits an exam, before any sheet is opened (feature 011: halls, envelopes, minutes). Same roster as the sheet will have.
     *
     * @return Collection<int, StudentEnrollment>
     */
    public function rosterFor(MarkSheetKey $key): Collection
    {
        return $this->rosterOf($key, (string) self::componentFor($key->periodKey));
    }

    public static function componentFor(string $periodKey): ?string
    {
        return self::COMPONENT_BY_PERIOD[$periodKey] ?? null;
    }

    /**
     * @param  array{academic_year_id:int, study_level_id:int, subject_id:int, period_key:string, round:string, teacher_name?:?string}  $data
     * @return array{0: MarkSheet, 1: bool}  the sheet and whether this call created it
     *
     * @throws InvalidMarkInput
     * @throws PeriodClosedException
     */
    public function open(User $actor, int $branchId, array $data): array
    {
        $component = self::componentFor($data['period_key']) ?? throw new InvalidMarkInput('فترة الرصد المختارة لا يُرصد فيها درجات.');
        $level = StudyYear::find($data['study_level_id']) ?? throw new InvalidMarkInput('المرحلة الدراسية غير موجودة.');
        $subject = Subject::find($data['subject_id']) ?? throw new InvalidMarkInput('المقرر غير موجود.');
        if ((int) $subject->study_year_id !== (int) $level->id) {
            throw new InvalidMarkInput('المقرر لا يتبع المرحلة الدراسية المختارة.');
        }
        $isThree = (int) $level->level_order === 3;
        if ($isThree !== in_array($component, self::LEVEL_THREE_COMPONENTS, true)) {
            throw new InvalidMarkInput($isThree
                ? 'السنة الثالثة تُرصد بالفترتين وامتحان الدبلوم فقط.'
                : 'الصفان الأول والثاني يُرصدان بأعمال الفصل وامتحانه فقط.');
        }

        $key = new MarkSheetKey($branchId, $data['academic_year_id'], $level->id, $subject->id, $data['period_key'], $data['round']);
        if ($existing = $this->find($key)) {
            // a later-round roster is built from confirmations that may come after the first open
            if ($key->round !== 'FIRST' && $existing->source === MarkSheet::SOURCE_ENTRY && in_array($existing->status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true)) {
                try {
                    $this->syncRoster($existing, $actor);
                } catch (PeriodClosedException) {
                    // a closed period leaves the roster as it was; the sheet is still returned
                }
            }

            return [$existing, false];
        }

        // a LEGACY year keeps its grades in the old tables; new sheets are not opened for it
        if (app(LegacyGradeReader::class)->systemOf($key->academicYearId) === \App\Models\Marks\AcademicYearGradeSystem::LEGACY) {
            throw new InvalidMarkInput('هذا العام يعمل بالنظام القديم للدرجات؛ لا تُفتح له كشوف جديدة.');
        }

        // feature 005 US7 (T094): a CLOSED year opens no new sheet; its existing sheets are only edited through an unlock
        if (\App\Models\AcademicYear::withoutGlobalScopes()->whereKey($key->academicYearId)->value('lifecycle') === \App\Models\AcademicYear::LIFECYCLE_CLOSED) {
            throw new InvalidMarkInput('العام الدراسي مغلق؛ لا تُفتح كشوف درجات جديدة له.');
        }

        $version = $this->rules->effectiveVersion($key->academicYearId)
            ?? throw new InvalidMarkInput('لا توجد حزمة قواعد منشورة لهذا العام الدراسي، فلا يمكن فتح كشف.', InvalidMarkInput::VALIDATION, ['rule_set' => 'missing']);
        $snapshot = $this->rules->snapshotOf($version);
        if ($component === MarkSheet::COMPONENT_PERIOD_EXAM && ! $this->hasPeriodExam($snapshot, (int) $level->level_order, $key)) {
            throw new InvalidMarkInput(self::NO_PERIOD_EXAM, InvalidMarkInput::VALIDATION, ['period_exam' => 'missing']);
        }

        try {
            return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $key, $data, $component, $level, $version, $snapshot): array {
                if ($existing = $this->find($key)) {
                    return [$existing, false];
                }
                $this->gate->assertOpen($key->periodKey, $key->branchId, $key->academicYearId, (int) $level->level_order, $actor);
                if ($component === MarkSheet::COMPONENT_PERIOD_EXAM) {
                    $this->alignPeriodWork($key, $version, $snapshot, $actor);
                }

                $sheet = MarkSheet::withoutGlobalScopes()->create([
                    'branch_id' => $key->branchId,
                    'academic_year_id' => $key->academicYearId,
                    'study_level_id' => $key->studyLevelId,
                    'subject_id' => $key->subjectId,
                    'period_key' => $key->periodKey,
                    'operational_window_id' => OperationalWindow::where('academic_year_id', $key->academicYearId)->where('period_key', $key->periodKey)->value('id'),
                    'source' => MarkSheet::SOURCE_ENTRY,
                    'round' => $key->round,
                    'component' => $component,
                    'rule_set_version_id' => $version->id,
                    'requires_central' => $this->rules->requiresCentral($snapshot, $key->periodKey, $key->round, (int) $level->level_order),
                    'status' => MarkSheet::STATUS_DRAFT,
                    'teacher_name' => $data['teacher_name'] ?? null,
                    'reapproval' => false,
                    'version' => 1,
                ]);

                $this->seedMarks($sheet, $key, $snapshot, (int) $level->level_order);
                $this->versions->markUsed($version->id);

                return [$sheet, true];
            }));
        } catch (UniqueConstraintViolationException) {
            // two users opened the same sheet at once: the loser reads the winner's sheet
            return [$this->find($key) ?? throw new InvalidMarkInput('تعذّر فتح الكشف، أعد المحاولة.'), false];
        }
    }

    /**
     * US2 (T045): brings an open sheet in line with the current roster. Late enrollments get an EMPTY row (limits frozen from
     * the sheet's own rule-set version); students who left the ENROLLED roster (transferred, suspended, voided) become EXCLUDED and
     * keep their row and value; students who came back are ACTIVE again. Idempotent: a second run changes and audits nothing.
     * Exits are never deleted. Changed rows get a new version so a concurrent editor sees a conflict.
     *
     * @return array{added: int, excluded: int, reactivated: int}
     *
     * @throws SheetLockedException
     * @throws PeriodClosedException
     */
    public function syncRoster(MarkSheet $sheet, User $actor): array
    {
        $open = in_array($sheet->status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true) && $sheet->source === MarkSheet::SOURCE_ENTRY;
        if (! $open) {
            throw new SheetLockedException('الكشف معتمد ومقفل؛ لا تُعدَّل قائمة طلبته.');
        }
        $levelOrder = (int) StudyYear::whereKey($sheet->study_level_id)->value('level_order');
        if (! $actor->isSuperAdmin()) {
            $this->gate->assertOpen($sheet->period_key, $sheet->branch_id, $sheet->academic_year_id, $levelOrder, $actor); // throws when closed
        }

        $snapshot = $this->rules->snapshotOf(RuleSetVersion::findOrFail($sheet->rule_set_version_id));
        $key = new MarkSheetKey($sheet->branch_id, $sheet->academic_year_id, $sheet->study_level_id, $sheet->subject_id, $sheet->period_key, $sheet->round);

        return BusyRetry::run(fn () => DB::transaction(function () use ($sheet, $actor, $key, $snapshot, $levelOrder): array {
            $fresh = MarkSheet::withoutGlobalScopes()->findOrFail($sheet->id);
            if (! in_array($fresh->status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true)) {
                throw new SheetLockedException('الكشف اعتُمد قبل اكتمال المزامنة.');
            }
            $roster = $this->rosterOf($key, $sheet->component)->keyBy('id');
            $marks = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->get()->keyBy('enrollment_id');

            $toAdd = $roster->diffKeys($marks);
            $toExclude = $marks->filter(fn (Mark $m) => $m->roster_state === Mark::ROSTER_ACTIVE && ! $roster->has($m->enrollment_id));
            $toReactivate = $marks->filter(fn (Mark $m) => $m->roster_state === Mark::ROSTER_EXCLUDED && $roster->has($m->enrollment_id));
            $counts = ['added' => $toAdd->count(), 'excluded' => $toExclude->count(), 'reactivated' => $toReactivate->count()];
            if (array_sum($counts) === 0) {
                return $counts;
            }

            $this->gate->assertOpen($sheet->period_key, $sheet->branch_id, $sheet->academic_year_id, $levelOrder, $actor); // audits a super_admin override
            if ($toAdd->isNotEmpty()) {
                $this->seedMarks($fresh, $key, $snapshot, $levelOrder, $toAdd->values());
            }
            foreach ([Mark::ROSTER_EXCLUDED => $toExclude, Mark::ROSTER_ACTIVE => $toReactivate] as $state => $group) {
                if ($group->isNotEmpty()) {
                    Mark::withoutGlobalScopes()->whereIn('id', $group->pluck('id')->all())->update([
                        'roster_state' => $state, 'version' => DB::raw('version + 1'), 'updated_by' => $actor->id, 'updated_at' => now(),
                    ]);
                }
            }
            MarkSheet::withoutGlobalScopes()->whereKey($sheet->id)->update(['updated_at' => now()]);

            $this->auditor->record(new AuditRecord(
                eventType: 'SHEET_ROSTER_SYNCED',
                entityType: 'mark_sheet',
                entityId: "sheet:{$sheet->id}",
                new: $counts + [
                    'added_enrollments' => $toAdd->keys()->values()->all(),
                    'excluded_enrollments' => $toExclude->keys()->values()->all(),
                    'reactivated_enrollments' => $toReactivate->keys()->values()->all(),
                ],
                actorId: $actor->id,
                branchId: $sheet->branch_id,
            ));

            return $counts;
        }));
    }

    /**
     * Read-only twin of syncRoster: who the current roster would add, and who would be excluded. Uses the sheet-wide roster.
     *
     * @return array{added: array<int, array{enrollment_id: int, name: ?string}>, left: array<int, array{enrollment_id: int, name: ?string}>}
     */
    public function rosterDrift(MarkSheet $sheet): array
    {
        $key = new MarkSheetKey($sheet->branch_id, $sheet->academic_year_id, $sheet->study_level_id, $sheet->subject_id, $sheet->period_key, $sheet->round);
        $roster = $this->rosterOf($key, $sheet->component)->keyBy('id');
        $marks = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->get()->keyBy('enrollment_id');
        $added = $roster->diffKeys($marks)->keys()->all();
        $left = $marks->filter(fn (Mark $m) => $m->roster_state === Mark::ROSTER_ACTIVE && ! $roster->has($m->enrollment_id))->keys()->all();

        $ids = array_merge($added, $left);
        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $ids)->get()->keyBy('id');
        $students = \App\Models\Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $shape = fn (array $list) => array_map(fn ($id) => [
            'enrollment_id' => (int) $id,
            'name' => $students[$enrollments[$id]->student_id ?? 0]->full_name ?? null,
        ], $list);

        return ['added' => $shape($added), 'left' => $shape($left)];
    }

    /**
     * The sheet's students, without those whose rules hold no mark in this period: an Intisab student has no coursework and
     * no first-semester exam, so he is not in those sheets at all (a cap of 0 means the field does not exist for the type, as
     * the result computation reads it). Who takes part follows the year's current rules, so a corrected rule set reaches an
     * open sheet at its next sync; the limits of a new row still come from the sheet's own version. A student whose type has
     * no rule stays in (his row shows that the rule is missing).
     *
     * A student who moved between branches stays on the sheet that holds an entered mark of his and is left off the other
     * branch's sheet of the same cell, so every mark is entered once and the old branch's marks keep counting.
     *
     * @return Collection<int, StudentEnrollment>
     */
    private function rosterOf(MarkSheetKey $key, string $component): Collection
    {
        $enrollments = $this->roster->enrollmentsFor($key);
        $entered = fn () => Mark::withoutGlobalScopes()->entered()
            ->join('mark_sheets', 'mark_sheets.id', '=', 'marks.mark_sheet_id')->whereNull('mark_sheets.import_voided_at')
            ->where('mark_sheets.academic_year_id', $key->academicYearId)->where('mark_sheets.study_level_id', $key->studyLevelId)
            ->where('mark_sheets.subject_id', $key->subjectId)->where('mark_sheets.period_key', $key->periodKey)->where('mark_sheets.round', $key->round);
        $elsewhere = $entered()->where('mark_sheets.branch_id', '!=', $key->branchId)->pluck('marks.enrollment_id')->flip();
        $movedOut = StudentEnrollment::withoutGlobalScopes()->where('academic_year_id', $key->academicYearId)->where('study_year_id', $key->studyLevelId)
            ->where('branch_id', '!=', $key->branchId)->where('annual_status', 'ENROLLED')->whereNull('voided_at')
            ->whereIn('id', $entered()->where('mark_sheets.branch_id', $key->branchId)->select('marks.enrollment_id'))->get();
        $enrollments = $enrollments->reject(fn (StudentEnrollment $e) => $elsewhere->has($e->id))->concat($movedOut)->values();

        $version = $this->rules->effectiveVersion($key->academicYearId);
        if ($version === null || $enrollments->isEmpty()) {
            return $enrollments;
        }
        $snapshot = $this->rules->snapshotOf($version);
        $secondRound = in_array($key->periodKey, ['SECOND_ROUND', 'SECOND_ROUND_DIPLOMA'], true);
        $limitComponent = self::limitComponent($component);
        $capOf = [];

        return $enrollments->filter(function (StudentEnrollment $e) use ($snapshot, $key, $secondRound, $limitComponent, &$capOf): bool {
            $type = (string) $e->enrollment_type;
            if (! array_key_exists($type, $capOf)) {
                $limits = $this->rules->limitsFor($snapshot, $key->subjectId, $type, $limitComponent, $secondRound, $key->periodKey);
                $capOf[$type] = $limits?->max;
            }

            return $capOf[$type] === null || $capOf[$type] > 0;
        })->values();
    }

    /** Whether any enrollment type of the subject has a period-exam mark in this period (grade 3, set per subject in the rules). */
    private function hasPeriodExam($snapshot, int $levelOrder, MarkSheetKey $key): bool
    {
        foreach ($snapshot->rules[$levelOrder][$key->subjectId] ?? [] as $type => $rule) {
            $limits = $this->rules->limitsFor($snapshot, $key->subjectId, (string) $type, 'PERIOD_EXAM', false, $key->periodKey);
            if ($limits !== null && $limits->max > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * A period split into work and exam needs both sheets on the same rules. The work sheet of the period may have been opened
     * before the split, with the whole period mark as its cap. While nothing is entered in it, it takes the limits of the version
     * the exam sheet opens on (audited); once it holds marks it is left untouched and the exam sheet is refused, so a period is
     * never marked over its share. A work sheet whose limits already match is left as it is.
     *
     * @throws InvalidMarkInput
     */
    private function alignPeriodWork(MarkSheetKey $key, RuleSetVersion $version, $snapshot, User $actor): void
    {
        $workPeriod = str_replace('_EXAM', '_COURSEWORK', $key->periodKey);
        $work = $this->find(new MarkSheetKey($key->branchId, $key->academicYearId, $key->studyLevelId, $key->subjectId, $workPeriod, $key->round));
        if ($work === null || (int) $work->rule_set_version_id === (int) $version->id) {
            return;
        }
        $marks = Mark::withoutGlobalScopes()->where('mark_sheet_id', $work->id)->get();
        $types = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $marks->pluck('enrollment_id')->all())->pluck('enrollment_type', 'id');
        $changes = [];
        foreach ($marks as $mark) {
            $limits = $this->rules->limitsFor($snapshot, $key->subjectId, (string) ($types[$mark->enrollment_id] ?? 'REGULAR'), 'PERIOD', false, $workPeriod);
            $max = $limits !== null ? self::money($limits->max) : null;
            if ($max !== ($mark->max_value !== null ? number_format((float) $mark->max_value, 2, '.', '') : null)) {
                $changes[$mark->id] = ['max_value' => $max, 'min_value' => $limits?->min !== null ? self::money($limits->min) : null, 'is_required' => (bool) $mark->is_required && $limits !== null && $limits->max > 0];
            }
        }
        $open = in_array($work->status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true) && $work->source === MarkSheet::SOURCE_ENTRY;
        if (! $open || $marks->contains(fn (Mark $m) => $m->entry_status !== Mark::EMPTY)) {
            if ($changes === []) {
                return;
            }
            throw new InvalidMarkInput(self::WORK_SHEET_OLD_LIMITS, InvalidMarkInput::VALIDATION, ['period_work' => 'old_limits']);
        }
        // an untouched open sheet follows the new version even with no student yet: late enrollments are seeded from the sheet's version

        foreach ($changes as $markId => $fields) {
            Mark::withoutGlobalScopes()->whereKey($markId)->update($fields + ['version' => DB::raw('version + 1'), 'updated_at' => now()]);
        }
        MarkSheet::withoutGlobalScopes()->whereKey($work->id)->update(['rule_set_version_id' => $version->id, 'updated_at' => now()]);
        $this->auditor->record(new AuditRecord(
            eventType: 'SHEET_LIMITS_REFRESHED',
            entityType: 'mark_sheet',
            entityId: "sheet:{$work->id}",
            old: ['rule_set_version_id' => (int) $work->rule_set_version_id],
            new: ['rule_set_version_id' => (int) $version->id, 'marks' => count($changes)],
            actorId: $actor->id,
            branchId: $work->branch_id,
        ));
    }

    private function find(MarkSheetKey $key): ?MarkSheet
    {
        return MarkSheet::withoutGlobalScopes()
            ->where('branch_id', $key->branchId)->where('academic_year_id', $key->academicYearId)
            ->where('study_level_id', $key->studyLevelId)->where('subject_id', $key->subjectId)
            ->where('period_key', $key->periodKey)->where('round', $key->round)
            ->first();
    }

    /** @param  Collection<int, StudentEnrollment>|null  $only  seed just these enrollments (roster sync); null = the whole roster */
    private function seedMarks(MarkSheet $sheet, MarkSheetKey $key, $snapshot, int $levelOrder, ?Collection $only = null): void
    {
        $now = now();
        $rows = [];
        $enrollments = $only ?? $this->rosterOf($key, $sheet->component);
        $secondRound = in_array($sheet->period_key, ['SECOND_ROUND', 'SECOND_ROUND_DIPLOMA'], true);
        // an excused-absence sitting of the second round is judged as a first-round sitting, so its cell takes the first-round cap
        $excused = $secondRound && $key->round === 'SECOND' ? app(RoundAssignmentService::class)->excusedResitSubjects($enrollments->pluck('id')->all()) : [];
        foreach ($enrollments as $enrollment) {
            // the special exam is a first-round sitting held later: the engine applies no second-round criteria to it, so neither does its cell
            $uncapped = $key->round === 'SPECIAL' || in_array($key->subjectId, $excused[$enrollment->id] ?? [], true);
            $limits = $this->rules->limitsFor($snapshot, $key->subjectId, $enrollment->enrollment_type, self::limitComponent($sheet->component), $secondRound && ! $uncapped, $sheet->period_key);
            $rule = $snapshot->rule($levelOrder, $key->subjectId, $enrollment->enrollment_type);
            $exempt = $rule !== null && $rule->isExemptible && (bool) ($enrollment->student?->computer_exempt);

            $rows[] = [
                'mark_sheet_id' => $sheet->id,
                'enrollment_id' => $enrollment->id,
                'branch_id' => $sheet->branch_id,
                'raw_value' => null,
                'entry_status' => Mark::EMPTY,
                'is_required' => $limits !== null && $limits->max > 0 && ! $exempt,
                'max_value' => $limits !== null ? self::money($limits->max) : null,
                'min_value' => $limits?->min !== null ? self::money($limits->min) : null,
                'roster_state' => Mark::ROSTER_ACTIVE,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            Mark::withoutGlobalScopes()->insert($chunk);
        }
    }

    /**
     * Which rule-set component bounds a sheet component. PERIOD cells use the per-subject period cap (decision M-6,
     * subject_rules.max_period; the resolver falls back to the coursework maximum while it is unset); DIPLOMA_EXAM cells
     * are bounded by the exam maximum.
     */
    public static function limitComponent(string $sheetComponent): string
    {
        return match ($sheetComponent) {
            MarkSheet::COMPONENT_COURSEWORK => 'COURSEWORK',
            MarkSheet::COMPONENT_PERIOD => 'PERIOD',
            MarkSheet::COMPONENT_PERIOD_EXAM => 'PERIOD_EXAM',
            default => 'EXAM',
        };
    }

    private static function money(int $hundredths): string
    {
        return number_format($hundredths / 100, 2, '.', '');
    }
}
