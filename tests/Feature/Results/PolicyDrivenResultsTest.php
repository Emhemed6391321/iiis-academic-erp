<?php

namespace Tests\Feature\Results;

use App\Models\Results\EnrollmentResult;
use App\Models\StudentEnrollment;
use App\Services\Results\ResultComputationService;
use Illuminate\Support\Facades\DB;

/**
 * T028 (SC-001 / SC-002): the decisions are DATA. Only the YearPolicy of a year changes between the cases below; no code,
 * no engine and no fixture marks change, and the stored outcome follows the policy of the year the enrollment belongs to.
 */
class PolicyDrivenResultsTest extends ResultsTestCase
{
    private function compute(int $enrollmentId): EnrollmentResult
    {
        $result = app(ResultComputationService::class)->computeForEnrollment($enrollmentId, 'FIRST');
        $this->assertInstanceOf(EnrollmentResult::class, $result);

        return $result;
    }

    /** one enrollment per year with the SAME marks pattern, the policies being the only difference */
    private function pair(string $preset, ?callable $policyA = null, ?callable $policyB = null): array
    {
        $this->publishRulesFor($this->yearId, $policyA ?? $this->policyA());
        $this->publishRulesFor($this->yearBId, $policyB ?? $this->policyB());
        $a = $this->enrollIn($this->yearId, $this->branchA);
        $b = $this->enrollIn($this->yearBId, $this->branchA);
        $this->approveLevelMarks($this->branchA, 1, [$a->id => $preset]);
        $this->approveLevelMarks($this->branchA, 1, [$b->id => $preset], 'REGULAR', $this->yearBId);

        return [$a, $b];
    }

    private function absences(StudentEnrollment $e, int $days): void
    {
        $month = $e->academic_year_id === $this->yearId ? '2031-10-' : '2032-10-';
        for ($d = 1; $d <= $days; $d++) {
            DB::table('student_attendance')->insert([
                'student_id' => $e->student_id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $e->academic_year_id,
                'record_date' => $month . str_pad((string) $d, 2, '0', STR_PAD_LEFT), 'status' => 'ABSENT',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_the_absence_limit_of_the_year_decides_the_same_four_absences(): void
    {
        // year A tolerates 4 absence days; year B only 3 -> the same attendance gives different decisions
        [$a, $b] = $this->pair('fail1');
        $this->absences($a, 4);
        $this->absences($b, 4);

        $ra = $this->compute($a->id);
        $rb = $this->compute($b->id);

        $this->assertSame(4, $ra->unexcused_absences);
        $this->assertSame(4, $rb->unexcused_absences);
        $this->assertSame('SECOND_ROUND', $ra->outcome);
        $this->assertSame('REPEAT', $rb->outcome, 'four days exceed the limit of year B: not eligible for the second round');
    }

    public function test_changing_only_the_absence_limit_changes_the_decision_of_the_same_year(): void
    {
        $this->publishRulesFor($this->yearId, $this->policyA());
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $late = $this->enrollIn($this->yearId, $this->branchA);
        $this->approveLevelMarks($this->branchA, 1, [$e->id => 'fail1', $late->id => 'fail1']);
        $this->absences($e, 4);
        $this->absences($late, 4);
        $with4 = $this->compute($e->id);
        $this->assertSame('SECOND_ROUND', $with4->outcome);

        // a new version of the SAME year, limit 4 -> 3, nothing else moves
        $this->actingAs($this->superAdmin());
        app(\App\Services\Academic\RuleSetVersionService::class)->publish(\App\Models\RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId, 'y2018_plus', function (array $raw) {
            $raw = ($this->policyA())($raw);
            $raw['policy']['second_round']['absence_limit_by_type']['REGULAR'] = 3;

            return $raw;
        }, 2)));
        $report = app(ResultComputationService::class)->computeBranch($this->branchA->id, $this->yearId, 'FIRST');
        $this->assertSame('SECOND_ROUND', EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->value('outcome'), 'Q-003b: the stored result keeps its version until an approved recompute');
        $this->assertSame([$e->id => 'SECOND_ROUND', $late->id => 'REPEAT'], $report->computed);

        // the enrollment first decided after the change is judged by the new version: same marks, same four days, other limit
        $with3 = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $late->id)->firstOrFail();

        $this->assertSame('REPEAT', $with3->outcome);
        $this->assertNotSame($with4->rule_set_version_id, $with3->rule_set_version_id);
    }

    public function test_the_excused_absence_treatment_of_the_year_decides_second_round_or_special_exam(): void
    {
        [$a, $b] = $this->pair('absent_excused'); // A: SECOND_ROUND, B: SPECIAL_EXAM, identical marks

        $this->assertSame('SECOND_ROUND', $this->compute($a->id)->outcome);
        $this->assertSame('SPECIAL_EXAM', $this->compute($b->id)->outcome);
    }

    public function test_swapping_the_two_policies_swaps_the_decisions_with_no_code_change(): void
    {
        [$a, $b] = $this->pair('absent_excused', $this->policyB(), $this->policyA());

        $this->assertSame('SPECIAL_EXAM', $this->compute($a->id)->outcome);
        $this->assertSame('SECOND_ROUND', $this->compute($b->id)->outcome);
    }

    public function test_the_failed_subject_limit_and_the_second_round_switch_are_policy_data(): void
    {
        $cases = [
            'unlimited' => [fn (array $raw) => $raw, 'SECOND_ROUND'],
            'max two failed subjects' => [function (array $raw) { $raw['policy']['second_round']['max_failed_subjects'] = 2; return $raw; }, 'REPEAT'],
            'second round disabled' => [function (array $raw) { $raw['policy']['second_round']['enabled'] = false; return $raw; }, 'REPEAT'],
        ];

        $i = 0;
        foreach ($cases as $label => [$mutate, $expected]) {
            $year = $this->yearWithPolicy('204' . $i . '-204' . ($i + 1), fn (array $raw) => $mutate(($this->policyA())($raw)));
            $e = $this->enrollIn($year, $this->branchA);
            $this->approveLevelMarks($this->branchA, 1, [$e->id => 'fail3'], 'REGULAR', $year); // three failed subjects
            $this->assertSame($expected, $this->compute($e->id)->outcome, $label);
            $i++;
        }
    }

    public function test_each_year_keeps_its_own_version_when_both_are_computed_in_one_run(): void
    {
        [$a, $b] = $this->pair('absent_excused');
        $service = app(ResultComputationService::class);
        $service->computeBranch($this->branchA->id, $this->yearBId, 'FIRST');
        $service->computeBranch($this->branchA->id, $this->yearId, 'FIRST');

        $rows = EnrollmentResult::withoutGlobalScopes()->whereIn('enrollment_id', [$a->id, $b->id])->get()->keyBy('enrollment_id');
        $this->assertSame('SECOND_ROUND', $rows[$a->id]->outcome);
        $this->assertSame('SPECIAL_EXAM', $rows[$b->id]->outcome);
        $this->assertNotSame($rows[$a->id]->rule_set_version_id, $rows[$b->id]->rule_set_version_id);
    }
}
