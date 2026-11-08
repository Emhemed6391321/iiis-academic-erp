<?php

namespace Tests\Feature\Results;

use App\Models\StudentEnrollment;
use Illuminate\Support\Carbon;

/**
 * T063: an exceptional year only for a REGULAR student who failed the year that exhausts the tolerated failed years; the approval creates a
 * new enrollment (is_exceptional_year, created_by_decision_id, source PROMOTION) through EnrollmentLedger::createFollowUp; the count and the
 * "then" come from repeat.exceptional_year of the year policy; the student is not in the next year before the approval.
 */
class ExceptionalYearTest extends EnrollmentChangeTestCase
{
    public function test_approval_creates_the_exceptional_enrollment_and_nothing_before(): void
    {
        $e = $this->failedTwice();
        $id = (int) $this->submit('EXCEPTIONAL_YEAR', $e)->assertStatus(201)->json('data.id');

        $this->assertNull(StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('academic_year_id', $this->yearBId)->first(), 'invisible next year before approval');
        $this->decideChange($id)->assertOk();
        $this->assertNull(StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('academic_year_id', $this->yearBId)->first(), 'still invisible after the decision alone');

        $this->applyChange($id)->assertOk();
        $new = StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('academic_year_id', $this->yearBId)->firstOrFail();
        $change = $this->change($id);
        $decision = \App\Models\AdministrativeDecision::where('request_id', $change->administrative_request_id)->firstOrFail();

        $this->assertTrue((bool) $new->is_exceptional_year);
        $this->assertSame((int) $decision->id, (int) $new->created_by_decision_id);
        $this->assertSame('PROMOTION', $new->source);
        $this->assertSame((int) $e->id, (int) $new->previous_enrollment_id);
        $this->assertSame((int) $e->study_year_id, (int) $new->study_year_id, 'same level');
        $this->assertSame('REGULAR', $new->enrollment_type);
        $this->assertSame('ENROLLED', $new->annual_status);
        $this->assertSame((int) $new->id, (int) $change->resulting_enrollment_id);
        $this->assertSame('ENROLLED', $e->fresh()->annual_status, 'the old row is untouched');
    }

    public function test_only_a_regular_student_who_exhausted_the_tolerated_failed_years_qualifies(): void
    {
        $single = $this->enrolled('REPEAT'); // one failed year: the year is simply repeated
        $this->submit('EXCEPTIONAL_YEAR', $single)->assertStatus(422)->assertJsonPath('code', 'not_eligible');

        $passed = $this->enrolledAfter(['REPEAT'], 'PROMOTED');
        $this->submit('EXCEPTIONAL_YEAR', $passed)->assertStatus(422);

        $intisab = $this->enrolledAfter(['REPEAT'], 'REPEAT', 1, 'INTISAB');
        $this->submit('EXCEPTIONAL_YEAR', $intisab)->assertStatus(422);

        $this->assertSame(0, \App\Models\Results\EnrollmentChangeRequest::withoutGlobalScopes()->count());
    }

    public function test_the_count_of_exceptional_years_comes_from_the_policy(): void
    {
        $e = $this->failedTwice();
        $first = $this->approved('EXCEPTIONAL_YEAR', $e);
        $this->applyChange($first)->assertOk();

        // a student who failed the exceptional year itself has used the policy's single exceptional year
        $exceptional = StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('academic_year_id', $this->yearBId)->firstOrFail();
        $this->storeResult($exceptional, 'REPEAT');
        $this->submit('EXCEPTIONAL_YEAR', $exceptional)->assertStatus(422)->assertJsonPath('code', 'exceptional_exhausted');
    }

    public function test_apply_refuses_when_the_target_year_already_has_a_row(): void
    {
        $e = $this->failedTwice();
        $id = $this->approved('EXCEPTIONAL_YEAR', $e);
        app(\App\Services\Academic\EnrollmentLedger::class)->create([
            'student_id' => $e->student_id, 'academic_year_id' => $this->yearBId, 'study_year_id' => $e->study_year_id,
            'branch_id' => $e->branch_id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL',
        ]);

        $this->applyChange($id)->assertStatus(422)->assertJsonPath('code', 'enrollment_exists');
        $this->assertSame('APPROVED', $this->change($id)->status, 'nothing consumed on a refused apply');
        $this->assertNull(\App\Models\AdministrativeRequest::withoutGlobalScopes()->find($this->change($id)->administrative_request_id)->consumed_at);
    }

    public function test_the_rollover_after_an_applied_exceptional_year_keeps_the_single_target_row(): void
    {
        $e = $this->failedTwice();
        $this->applyChange($this->approved('EXCEPTIONAL_YEAR', $e))->assertOk();
        $this->release($this->branchA);

        $run = $this->startRun($this->plan());
        $this->finish($run);

        $this->assertSame(1, StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('academic_year_id', $this->yearBId)->count());
        $this->assertTrue((bool) StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('academic_year_id', $this->yearBId)->value('is_exceptional_year'));
    }
}
