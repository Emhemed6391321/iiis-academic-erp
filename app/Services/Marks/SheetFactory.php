<?php

namespace App\Services\Marks;

use App\Contracts\Marks\SheetRosterResolver;
use App\Exceptions\Marks\InvalidMarkInput;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\OperationalWindow;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\User;
use App\Services\Academic\MarkLimits;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RuleSetVersionService;
use App\Support\Database\BusyRetry;
use App\Support\Marks\MarkSheetKey;
use Illuminate\Database\UniqueConstraintViolationException;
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
        'S1_EXAM' => MarkSheet::COMPONENT_EXAM,
        'S2_EXAM' => MarkSheet::COMPONENT_EXAM,
        'SECOND_ROUND' => MarkSheet::COMPONENT_EXAM,
        'DIPLOMA_FINAL' => MarkSheet::COMPONENT_DIPLOMA_EXAM,
        'SECOND_ROUND_DIPLOMA' => MarkSheet::COMPONENT_DIPLOMA_EXAM,
    ];

    /** Components that belong to the third (diploma) level only; the others belong to levels 1 and 2. */
    private const LEVEL_THREE_COMPONENTS = [MarkSheet::COMPONENT_PERIOD, MarkSheet::COMPONENT_DIPLOMA_EXAM];

    public function __construct(
        private readonly RuleSetResolver $rules,
        private readonly RuleSetVersionService $versions,
        private readonly SheetRosterResolver $roster,
        private readonly MarksPeriodGate $gate,
    ) {}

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
                ? 'الصف الثالث يُرصد بالفترتين وامتحان الدبلوم فقط.'
                : 'الصفان الأول والثاني يُرصدان بأعمال الفصل وامتحانه فقط.');
        }

        $key = new MarkSheetKey($branchId, $data['academic_year_id'], $level->id, $subject->id, $data['period_key'], $data['round']);
        if ($existing = $this->find($key)) {
            return [$existing, false];
        }

        $version = $this->rules->effectiveVersion($key->academicYearId)
            ?? throw new InvalidMarkInput('لا توجد حزمة قواعد منشورة لهذا العام الدراسي، فلا يمكن فتح كشف.', InvalidMarkInput::VALIDATION, ['rule_set' => 'missing']);
        $snapshot = $this->rules->snapshotOf($version);

        try {
            return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $key, $data, $component, $level, $version, $snapshot): array {
                if ($existing = $this->find($key)) {
                    return [$existing, false];
                }
                $this->gate->assertOpen($key->periodKey, $key->branchId, $key->academicYearId, (int) $level->level_order, $actor);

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

    private function find(MarkSheetKey $key): ?MarkSheet
    {
        return MarkSheet::withoutGlobalScopes()
            ->where('branch_id', $key->branchId)->where('academic_year_id', $key->academicYearId)
            ->where('study_level_id', $key->studyLevelId)->where('subject_id', $key->subjectId)
            ->where('period_key', $key->periodKey)->where('round', $key->round)
            ->first();
    }

    private function seedMarks(MarkSheet $sheet, MarkSheetKey $key, $snapshot, int $levelOrder): void
    {
        $now = now();
        $rows = [];
        foreach ($this->roster->enrollmentsFor($key) as $enrollment) {
            $limits = $this->rules->limitsFor($snapshot, $key->subjectId, $enrollment->enrollment_type, self::limitComponent($sheet->component));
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
     * Which rule-set component bounds a sheet component. OPEN CLIENT QUESTION: the rule pack has no per-period cap for
     * grade-3 coursework (INTEGRATION C-8), so PERIOD cells are bounded by the whole-coursework maximum and DIPLOMA_EXAM
     * cells by the exam maximum until the office supplies the real caps.
     */
    public static function limitComponent(string $sheetComponent): string
    {
        return match ($sheetComponent) {
            MarkSheet::COMPONENT_COURSEWORK, MarkSheet::COMPONENT_PERIOD => 'COURSEWORK',
            default => 'EXAM',
        };
    }

    private static function money(int $hundredths): string
    {
        return number_format($hundredths / 100, 2, '.', '');
    }
}
