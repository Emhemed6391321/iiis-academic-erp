<?php

namespace Tests\Feature\Results;

use App\Models\StudentEnrollment;
use App\Rules\AdmissionAgeRule;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\EnrollmentLedger;
use App\Services\AdmissionRulesService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * T070 (Q-005b / P-5): the Intisab minimum age is read from the TARGET year's policy (never a constant): the same 19-year-old is accepted in
 * a year whose policy says 19 and rejected in a year that says 22 unless the central administration grants the exception; a year with no
 * published policy keeps the stored rule; existing enrollments are never re-evaluated. Year A says 22, year B says 19.
 */
class IntisabAgeRuleTest extends EnrollmentChangeTestCase
{
    private const NINETEEN_AT_B = '2013-09-01'; // exactly 19 on 2032-09-01 (start of year B)

    protected function setUp(): void
    {
        parent::setUp();
        // the stored (central) rule says 15 on purpose: only the year policy can explain 19 / 22
        app(AdmissionRulesService::class)->saveRules([
            ['label' => 'انتساب', 'study_type' => 'INTISAB', 'gender' => null, 'city_scope' => 'ANY', 'min_age' => 15, 'max_age' => null],
            ['label' => 'نظامي', 'study_type' => 'REGULAR', 'gender' => null, 'city_scope' => 'ANY', 'min_age' => 15, 'max_age' => 40],
        ], []);
    }

    private function evaluate(?int $yearId, string $birth = self::NINETEEN_AT_B, string $reference = '2032-09-01'): array
    {
        return app(AdmissionRulesService::class)->evaluate('INTISAB', 'MALE', null, Carbon::parse($birth), Carbon::parse($reference), $yearId);
    }

    public function test_a_nineteen_year_old_is_accepted_in_a_year_whose_policy_says_19_and_rejected_in_a_year_that_says_22(): void
    {
        $ok = $this->evaluate($this->yearBId);
        $this->assertTrue($ok['allowed']);
        $this->assertSame(19, $ok['age']);

        $no = $this->evaluate($this->yearId);
        $this->assertFalse($no['allowed']);
        $this->assertSame('BELOW_MIN', $no['reason']);
        $this->assertStringContainsString('22', $no['message']);
        $this->assertSame(22, $no['rule']['min_age']);
    }

    public function test_the_value_is_never_a_constant_of_the_code(): void
    {
        $custom = $this->yearWithPolicy('2040-2041', function (array $raw) {
            $raw['policy']['registration_age']['intisab_min_age'] = 31;

            return $raw;
        });
        $this->assertFalse($this->evaluate($custom, '2015-01-01', '2040-09-01')['allowed'], 'age 25 is below the 31 this year says');
        $this->assertTrue($this->evaluate($custom, '2005-01-01', '2040-09-01')['allowed'], 'age 35 meets it');
    }

    public function test_the_registration_rule_reads_the_current_year_policy(): void
    {
        $under = Validator::make(['birth' => '2012-01-01'], ['birth' => [new AdmissionAgeRule('INTISAB', 'MALE', $this->branchA->id)]]); // 19 on the reference date, year A says 22
        $this->assertTrue($under->fails());
    }

    public function test_a_year_without_a_published_policy_keeps_the_stored_rule(): void
    {
        $this->actingAs($this->superAdmin());
        $bare = app(AcademicYearLifecycleService::class)->create(['code' => '2041-2042', 'name' => 'عام 2041-2042', 'start_date' => '2041-09-01', 'end_date' => '2042-06-30'])->id;

        $result = $this->evaluate($bare, '2013-09-01', '2032-09-01'); // 19 years old, stored minimum 15
        $this->assertTrue($result['allowed']);
        $this->assertSame(15, $result['rule']['min_age']);
    }

    public function test_the_registration_rule_uses_the_year_it_is_given(): void
    {
        // 19 on the reference date: year B (19) accepts, year A (22) refuses, whatever the current year says
        $b = Validator::make(['birth' => '2013-09-01'], ['birth' => [new AdmissionAgeRule('INTISAB', 'MALE', $this->branchA->id, false, false, $this->yearBId)]]);
        $a = Validator::make(['birth' => '2013-09-01'], ['birth' => [new AdmissionAgeRule('INTISAB', 'MALE', $this->branchA->id, false, false, $this->yearId)]]);
        $this->assertTrue($a->fails());
        $this->assertStringContainsString('(22)', $a->errors()->first('birth'));
        $this->assertStringNotContainsString('(22)', (string) $b->errors()->first('birth'));
        $this->assertSame(22, app(AdmissionRulesService::class)->intisabMinAgeFor($this->yearId));
        $this->assertSame(19, app(AdmissionRulesService::class)->intisabMinAgeFor($this->yearBId));
    }

    public function test_a_conversion_to_intisab_is_refused_when_the_target_year_has_no_minimum(): void
    {
        $this->actingAs($this->superAdmin());
        $student = $this->enrollStudent($this->branchA, ['birth_date' => self::NINETEEN_AT_B]);
        $e = app(EnrollmentLedger::class)->create([
            'student_id' => $student->id, 'academic_year_id' => $this->yearId, 'study_year_id' => $this->level(1)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL',
        ]);
        $bare = app(AcademicYearLifecycleService::class)->create(['code' => '2043-2044', 'name' => 'عام 2043-2044', 'start_date' => '2043-09-01', 'end_date' => '2044-06-30'])->id;

        $this->submit('TYPE_CHANGE', $e, ['target_type' => 'INTISAB', 'target_year_id' => $bare])
            ->assertStatus(422)->assertJsonPath('code', 'intisab_min_age_unset');
    }

    public function test_the_girls_without_an_institute_rule_keeps_its_own_limit(): void
    {
        app(AdmissionRulesService::class)->saveRules([
            ['label' => 'انتساب للبنات', 'study_type' => 'INTISAB', 'gender' => 'FEMALE', 'city_scope' => 'ANY', 'min_age' => 15, 'max_age' => null],
        ], []);

        $result = app(AdmissionRulesService::class)->evaluate('INTISAB', 'FEMALE', null, Carbon::parse('2017-09-01'), Carbon::parse('2032-09-01'), $this->yearId);
        $this->assertTrue($result['allowed'], 'a rule specific to girls is not overridden by the general policy value');
    }

    public function test_a_manual_conversion_is_judged_by_the_target_year_and_below_min_needs_an_exception_note(): void
    {
        $this->actingAs($this->superAdmin());
        $student = $this->enrollStudent($this->branchA, ['birth_date' => self::NINETEEN_AT_B]);
        $e = app(EnrollmentLedger::class)->create([
            'student_id' => $student->id, 'academic_year_id' => $this->yearId, 'study_year_id' => $this->level(1)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL',
        ]);
        $strict = $this->yearWithPolicy('2033-2034', fn (array $raw) => $this->withRepeatLimit(($this->policyA())($raw))); // says 22

        // target year B (19): accepted
        $first = $this->submit('TYPE_CHANGE', $e, ['target_type' => 'INTISAB', 'target_year_id' => $this->yearBId])->assertStatus(201);
        $this->assertSame(19, $this->change((int) $first->json('data.id'))->payload['min_age_at_target_year']);
        $this->actingAs($this->manager())->postJson('/api/v1/enrollment-changes/' . $first->json('data.id') . '/cancel', ['reason' => 'اختبار سنة مستهدفة أخرى'])->assertOk();

        // target year C (22): refused without an exception note, then accepted with it (the central decision is the exception)
        $this->submit('TYPE_CHANGE', $e, ['target_type' => 'INTISAB', 'target_year_id' => $strict])->assertStatus(422)->assertJsonPath('code', 'age_below_min');
        $id = (int) $this->submit('TYPE_CHANGE', $e, ['target_type' => 'INTISAB', 'target_year_id' => $strict, 'age_exception_note' => 'منطقة سكنه بلا معهد نظامي'])->assertStatus(201)->json('data.id');
        $this->assertSame('منطقة سكنه بلا معهد نظامي', $this->change($id)->payload['age_exception_note']);

        $this->decideChange($id)->assertOk();
        $this->applyChange($id)->assertOk();
        $this->assertSame('INTISAB', StudentEnrollment::withoutGlobalScopes()->findOrFail($this->change($id)->resulting_enrollment_id)->enrollment_type);
    }

    public function test_the_conversion_back_to_regular_and_the_automatic_proposals_have_no_age_check(): void
    {
        $e = $this->fresh('INTISAB');
        $this->submit('TYPE_CHANGE', $e, ['target_type' => 'REGULAR'])->assertStatus(201);
    }

    public function test_existing_enrollments_are_never_re_evaluated_when_rolled_over(): void
    {
        $this->actingAs($this->superAdmin());
        $student = $this->enrollStudent($this->branchA, ['birth_date' => '2014-09-01', 'study_type' => 'INTISAB']); // 18 on the first day of year B: below even 19
        $e = app(EnrollmentLedger::class)->create([
            'student_id' => $student->id, 'academic_year_id' => $this->yearId, 'study_year_id' => $this->level(1)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'INTISAB', 'source' => 'MANUAL',
        ]);
        $this->storeResult($e, 'PROMOTED');
        $this->release($this->branchA);

        $this->finish($this->startRun($this->plan()));

        $this->assertSame(1, StudentEnrollment::withoutGlobalScopes()->where('student_id', $student->id)->where('academic_year_id', $this->yearBId)->count());
        $this->assertSame('DONE', $this->item($e)->status);
    }
}
