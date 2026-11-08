<?php

namespace Tests\Feature\Results;

use App\Models\Results\EnrollmentResult;
use App\Models\Results\SubjectResult;
use App\Services\Results\Dto\Incomplete;
use App\Services\Results\ResultComputationService;
use Illuminate\Support\Facades\DB;

/**
 * T041: the second round / special exam / supplementary are computed from the confirmed assignment and the approved round marks;
 * the year's second_round.fail_outcome decides a failure; a consolidated FINAL row is what rollover reads.
 */
class SecondRoundOutcomeTest extends ResultsTestCase
{
    use BuildsRounds;

    private function service(): ResultComputationService
    {
        return app(ResultComputationService::class);
    }

    private function pass(int $code, int $year): float
    {
        return $this->examMax($code, $year) * 0.8;
    }

    public function test_passing_the_resat_subject_promotes_and_writes_the_final_row(): void
    {
        $this->publishBothYears();
        $e = $this->firstRound($this->branchA, ['fail' => 'fail1'])['fail'];
        $this->confirmAll($this->branchA);
        $this->roundMark($this->branchA, $e, 1101, $this->pass(1101, $this->yearId));

        $result = $this->service()->computeForEnrollment($e->id, 'SECOND');

        $this->assertInstanceOf(EnrollmentResult::class, $result);
        $this->assertSame(['SECOND', 'PROMOTED', 'COMPUTED'], [$result->round, $result->outcome, $result->state]);
        $first = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', 'FIRST')->first();
        $this->assertSame('SECOND_ROUND', $first->outcome, 'the first-round row is untouched');

        $final = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', 'FINAL')->firstOrFail();
        $this->assertSame('PROMOTED', $final->outcome);
        $this->assertSame($result->inputs_hash, $final->inputs_hash);
        $this->assertSame((int) $result->rule_set_version_id, (int) $final->rule_set_version_id);
        $this->assertSame((int) $first->rule_set_version_id, (int) $result->rule_set_version_id, 'a later round keeps the version of the first');
        $this->assertSame(12, SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', 'SECOND')->count(), 'all subjects, the passed ones carried over');
        $this->assertSame(12, SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', 'FINAL')->count());
        $this->assertSame('PASS', SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', 'SECOND')->where('subject_id', $this->subjectByCode(1101))->value('outcome'));
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'RESULT_COMPUTED')->where('payload', 'like', '%"round":"FINAL"%')->count());
    }

    public function test_failing_the_resat_subject_repeats_the_year_by_default(): void
    {
        $this->publishBothYears();
        $e = $this->firstRound($this->branchA, ['fail' => 'fail1'])['fail'];
        $this->confirmAll($this->branchA);
        $this->roundMark($this->branchA, $e, 1101, 1.0);

        $result = $this->service()->computeForEnrollment($e->id, 'SECOND');

        $this->assertSame('REPEAT', $result->outcome);
        $this->assertSame('REPEAT', EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', 'FINAL')->value('outcome'));
        $this->assertSame('FAIL', SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', 'SECOND')->where('subject_id', $this->subjectByCode(1101))->value('outcome'));
    }

    public function test_the_year_setting_changes_the_outcome_of_the_same_marks(): void
    {
        $year = $this->yearWithPolicy('2034-2035', function (array $raw): array {
            $raw['policy']['second_round']['fail_outcome'] = 'REPEAT_YEAR_IF_UNEXCUSED_ABSENT_AND_FAIL';

            return $raw;
        });
        $this->publishRulesFor($this->yearId, $this->policyA()); // default fail_outcome = any failed subject repeats
        $default = $this->firstRound($this->branchA, ['f' => 'fail1'])['f'];
        $alternative = $this->firstRound($this->branchA, ['f' => 'fail1'], $year)['f'];
        $this->confirmAll($this->branchA);
        $this->confirmAll($this->branchA, $year);
        $this->roundMark($this->branchA, $default, 1101, 1.0);
        $this->roundMark($this->branchA, $alternative, 1101, 1.0);

        $this->assertSame('REPEAT', $this->service()->computeForEnrollment($default->id, 'SECOND')->outcome);
        $this->assertInstanceOf(Incomplete::class, $this->service()->computeForEnrollment($alternative->id, 'SECOND'));
    }

    public function test_the_alternative_fail_outcome_needs_an_unexcused_absence_to_repeat(): void
    {
        $alt = function (array $raw): array {
            $raw['policy']['second_round']['fail_outcome'] = 'REPEAT_YEAR_IF_UNEXCUSED_ABSENT_AND_FAIL';

            return $raw;
        };
        $year = $this->yearWithPolicy('2034-2035', $alt);
        $set = $this->firstRound($this->branchA, ['plain' => 'fail1', 'absent' => 'fail1', 'excused' => 'fail1'], $year);
        $this->confirmAll($this->branchA, $year);
        $this->roundMark($this->branchA, $set['plain'], 1101, 1.0);
        $this->roundMark($this->branchA, $set['absent'], 1101, 'ABSENT_UNEXCUSED');
        $this->roundMark($this->branchA, $set['excused'], 1101, 'ABSENT_EXCUSED');

        $plain = $this->service()->computeForEnrollment($set['plain']->id, 'SECOND');
        $absent = $this->service()->computeForEnrollment($set['absent']->id, 'SECOND');
        $excused = $this->service()->computeForEnrollment($set['excused']->id, 'SECOND');

        $this->assertInstanceOf(Incomplete::class, $plain, 'failing without an unexcused absence is undefined under this setting: nothing is stored');
        $this->assertSame(0, EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $set['plain']->id)->whereIn('round', ['SECOND', 'FINAL'])->count());
        $this->assertSame('REPEAT', $absent->outcome, 'ABSENT_UNEXCUSED + failure repeats the year');
        $this->assertInstanceOf(Incomplete::class, $excused, 'ABSENT_EXCUSED is not an unexcused absence');
    }

    public function test_the_default_setting_repeats_for_an_excused_absence_in_the_round_too(): void
    {
        $this->publishBothYears();
        $e = $this->firstRound($this->branchA, ['fail' => 'fail1'])['fail'];
        $this->confirmAll($this->branchA);
        $this->roundMark($this->branchA, $e, 1101, 'ABSENT_EXCUSED');

        $this->assertSame('REPEAT', $this->service()->computeForEnrollment($e->id, 'SECOND')->outcome);
    }

    public function test_the_special_exam_is_computed_the_same_way(): void
    {
        $this->publishBothYears();
        $e = $this->firstRound($this->branchA, ['x' => 'absent_excused'], $this->yearBId)['x']; // year B: excused absence -> special exam
        $this->confirmAll($this->branchA, $this->yearBId);
        $this->roundMark($this->branchA, $e, 1101, $this->pass(1101, $this->yearBId), 'SPECIAL');

        $result = $this->service()->computeForEnrollment($e->id, 'SPECIAL');

        $this->assertSame(['SPECIAL', 'PROMOTED'], [$result->round, $result->outcome]);
        $this->assertSame('PROMOTED', EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', 'FINAL')->value('outcome'));
    }

    public function test_a_missing_round_mark_gives_no_row_and_names_the_subject(): void
    {
        $this->publishBothYears();
        $e = $this->firstRound($this->branchA, ['three' => 'fail3'])['three'];
        $this->confirmAll($this->branchA);
        $this->roundMark($this->branchA, $e, 1101, $this->pass(1101, $this->yearId));
        $this->roundMark($this->branchA, $e, 1102, $this->pass(1102, $this->yearId));

        $result = $this->service()->computeForEnrollment($e->id, 'SECOND');

        $this->assertInstanceOf(Incomplete::class, $result);
        $this->assertSame([$this->subjectByCode(1103)], $result->missingSubjects);
        $this->assertSame(0, EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->whereIn('round', ['SECOND', 'FINAL'])->count());
    }

    public function test_an_enrollment_without_a_confirmed_assignment_has_no_round_result(): void
    {
        $this->publishBothYears();
        $set = $this->firstRound($this->branchA, ['fail' => 'fail1', 'pass' => 'pass']);
        $this->rounds()->propose($this->branchA->id, $this->yearId); // proposed, not confirmed
        $this->roundMark($this->branchA, $set['fail'], 1101, $this->pass(1101, $this->yearId));

        $this->assertInstanceOf(Incomplete::class, $this->service()->computeForEnrollment($set['fail']->id, 'SECOND'));
        $this->assertInstanceOf(Incomplete::class, $this->service()->computeForEnrollment($set['pass']->id, 'SECOND'));
        $report = $this->service()->computeBranch($this->branchA->id, $this->yearId, 'SECOND');
        $this->assertSame([], $report->computed);
        $this->assertSame([], $report->incompleteAsArray(), 'only confirmed assignments are in the scope of a round run');
    }

    public function test_recomputing_is_idempotent_and_a_changed_round_mark_updates_both_rows(): void
    {
        $this->publishBothYears();
        $e = $this->firstRound($this->branchA, ['fail' => 'fail1'])['fail'];
        $this->confirmAll($this->branchA);
        $this->roundMark($this->branchA, $e, 1101, 1.0);
        $this->service()->computeBranch($this->branchA->id, $this->yearId, 'SECOND');
        $audits = DB::table('system_audit_trails')->count();

        $this->service()->computeBranch($this->branchA->id, $this->yearId, 'SECOND');
        $this->assertSame($audits, DB::table('system_audit_trails')->count(), 'unchanged inputs write nothing');

        DB::table('marks')->where('enrollment_id', $e->id)->whereIn('mark_sheet_id', \App\Models\Marks\MarkSheet::withoutGlobalScopes()->where('round', 'SECOND')->select('id'))
            ->update(['raw_value' => $this->pass(1101, $this->yearId)]);
        $this->service()->computeBranch($this->branchA->id, $this->yearId, 'SECOND');

        $this->assertSame('PROMOTED', EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', 'SECOND')->value('outcome'));
        $this->assertSame('PROMOTED', EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', 'FINAL')->value('outcome'));
    }

    public function test_an_unapproved_round_sheet_is_not_read(): void
    {
        $this->publishBothYears();
        $e = $this->firstRound($this->branchA, ['fail' => 'fail1'])['fail'];
        $this->confirmAll($this->branchA);
        $this->roundMark($this->branchA, $e, 1101, $this->pass(1101, $this->yearId));
        \App\Models\Marks\MarkSheet::withoutGlobalScopes()->where('round', 'SECOND')->update(['status' => \App\Models\Marks\MarkSheet::STATUS_BRANCH_APPROVED]); // central step still owed

        $this->assertInstanceOf(Incomplete::class, $this->service()->computeForEnrollment($e->id, 'SECOND'));
    }
}
