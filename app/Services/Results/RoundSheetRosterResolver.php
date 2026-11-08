<?php

namespace App\Services\Results;

use App\Contracts\Marks\SheetRosterResolver;
use App\Exceptions\Marks\InvalidMarkInput;
use App\Models\Results\RoundAssignment;
use App\Models\StudentEnrollment;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetResolver;
use App\Support\Marks\MarkSheetKey;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Binds 004's roster seam for feature 005. The FIRST round keeps 004's default roster (including the section rosters of M-8).
 * A SECOND, SPECIAL or SUPPLEMENTARY sheet lists exactly the enrollments whose CONFIRMED assignment names the sheet's subject, so
 * 004 creates marks only for the subjects a student has to sit (004 FR-010) with no special case of its own.
 *
 * The supplementary round is off unless the year enables it: opening a sheet for it is refused while disabled, and an enrollment
 * whose subjects exceed supplementary.max_subjects is never listed.
 */
class RoundSheetRosterResolver implements SheetRosterResolver
{
    public function __construct(
        private readonly SheetRosterResolver $first,
        private readonly RuleSetResolver $rules,
    ) {}

    public function enrollmentsFor(MarkSheetKey $key): Collection
    {
        if ($key->round === 'FIRST') {
            return $this->first->enrollmentsFor($key);
        }
        $max = $this->supplementaryGate($key);

        $assignments = RoundAssignment::withoutGlobalScopes()
            ->where('branch_id', $key->branchId)->where('academic_year_id', $key->academicYearId)
            ->where('round', $key->round)->where('status', RoundAssignment::STATUS_CONFIRMED)
            ->whereIn('id', DB::table('round_assignment_subjects')->where('subject_id', $key->subjectId)->select('round_assignment_id'))
            ->get(['id', 'enrollment_id']);
        if ($assignments->isEmpty()) {
            return new Collection;
        }

        $enrollmentIds = $assignments->pluck('enrollment_id')->all();
        if ($max !== null) {
            $counts = DB::table('round_assignment_subjects')->whereIn('round_assignment_id', $assignments->pluck('id'))->groupBy('round_assignment_id')
                ->selectRaw('round_assignment_id, count(*) as n')->pluck('n', 'round_assignment_id');
            $enrollmentIds = $assignments->filter(fn ($a) => (int) ($counts[$a->id] ?? 0) <= $max)->pluck('enrollment_id')->all();
        }

        return StudentEnrollment::query()
            ->active()
            ->whereIn('id', $enrollmentIds)
            ->where('branch_id', $key->branchId)
            ->where('academic_year_id', $key->academicYearId)
            ->where('study_year_id', $key->studyLevelId)
            ->with(['student' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'computer_exempt')])
            ->orderBy('id')
            ->get();
    }

    /**
     * @return ?int the supplementary subject limit (null = none); throws while the round is not enabled for the year
     *
     * @throws InvalidMarkInput
     */
    private function supplementaryGate(MarkSheetKey $key): ?int
    {
        if ($key->round !== RoundAssignment::ROUND_SUPPLEMENTARY) {
            return null;
        }
        try {
            $policy = new YearPolicyReader($this->rules->effectiveFor($key->academicYearId)->policy);
        } catch (NoEffectiveRuleSet) {
            throw new InvalidMarkInput('لا توجد حزمة قواعد منشورة لهذا العام الدراسي.');
        }
        if (! $policy->supplementaryEnabled()) {
            throw new InvalidMarkInput('الدور التكميلي غير مفعّل لهذا العام الدراسي؛ لا يمكن فتح كشف له.');
        }

        return $policy->supplementaryMaxSubjects();
    }
}
