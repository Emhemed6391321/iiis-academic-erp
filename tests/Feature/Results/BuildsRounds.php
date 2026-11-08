<?php

namespace Tests\Feature\Results;

use App\Models\Branch;
use App\Models\Marks\MarkSheet;
use App\Models\Results\RoundAssignment;
use App\Models\StudentEnrollment;
use App\Services\Academic\RuleSetResolver;
use App\Services\Results\ResultComputationService;
use App\Services\Results\RoundAssignmentService;
use Illuminate\Support\Facades\DB;

/** Fixtures of the round tests (US2): a computed first round, proposals, confirmed assignments and approved round sheets. */
trait BuildsRounds
{
    /**
     * Enrolls one student per preset in level 1 of the branch, approves their first-round marks and computes FIRST.
     *
     * @param  array<string, string>  $presets  name => preset of approveLevelMarks
     * @return array<string, StudentEnrollment>
     */
    protected function firstRound(Branch $branch, array $presets, ?int $yearId = null, string $type = 'REGULAR'): array
    {
        $yearId ??= $this->yearId;
        $out = [];
        $byId = [];
        foreach ($presets as $name => $preset) {
            $out[$name] = $this->enrollIn($yearId, $branch, $type, 1);
            $byId[$out[$name]->id] = $preset;
        }
        $this->approveLevelMarks($branch, 1, $byId, $type, $yearId);
        app(ResultComputationService::class)->computeBranch($branch->id, $yearId, 'FIRST');

        return $out;
    }

    protected function rounds(): RoundAssignmentService
    {
        return app(RoundAssignmentService::class);
    }

    /** Proposes and confirms every assignment of the branch-year. */
    protected function confirmAll(Branch $branch, ?int $yearId = null): void
    {
        $yearId ??= $this->yearId;
        $this->rounds()->propose($branch->id, $yearId);
        $this->rounds()->confirm($branch->id, $yearId);
    }

    /** Max of the whole-year exam of a subject for the type, in marks (what a second-round cell may hold). */
    protected function examMax(int $code, int $yearId, string $type = 'REGULAR'): float
    {
        $snapshot = app(RuleSetResolver::class)->effectiveFor($yearId);
        foreach ($snapshot->subjectRules(1, $type) as $rule) {
            if ((int) $rule->officialCode === $code) {
                return $rule->maxExam / 100;
            }
        }
        throw new \RuntimeException("no rule for {$code}");
    }

    /** One approved (centrally, as the rules demand) round sheet cell. @param float|string $value number or an absence/cheating status */
    protected function roundMark(Branch $branch, StudentEnrollment $e, int $code, float|string $value, string $round = 'SECOND'): void
    {
        $subjectId = $this->subjectByCode($code);
        $sheet = MarkSheet::withoutGlobalScopes()->where(['branch_id' => $branch->id, 'academic_year_id' => $e->academic_year_id, 'subject_id' => $subjectId, 'period_key' => 'SECOND_ROUND', 'round' => $round])->first()
            ?? $this->approvedSheet($branch, 1, $code, 'SECOND_ROUND', $round, (int) $e->academic_year_id, 'EXAM', true);
        $this->putMark($sheet, $e, $value);
    }

    protected function assignment(StudentEnrollment $e, string $round = 'SECOND'): ?RoundAssignment
    {
        return RoundAssignment::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', $round)->first();
    }

    /** @return int[] official codes of the subjects of an assignment */
    protected function assignedCodes(RoundAssignment $a): array
    {
        $codes = DB::table('round_assignment_subjects')->join('subjects', 'subjects.id', '=', 'round_assignment_subjects.subject_id')
            ->where('round_assignment_id', $a->id)->pluck('subjects.official_code')->map(fn ($c) => (int) $c)->all();
        sort($codes);

        return $codes;
    }

    protected function absenceDays(StudentEnrollment $e, int $days, string $status = 'ABSENT'): void
    {
        $month = $e->academic_year_id === $this->yearId ? '2031-10-' : '2032-10-';
        for ($d = 1; $d <= $days; $d++) {
            DB::table('student_attendance')->insert([
                'student_id' => $e->student_id, 'branch_id' => $e->branch_id, 'academic_year_id' => $e->academic_year_id,
                'record_date' => $month . str_pad((string) $d, 2, '0', STR_PAD_LEFT), 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
