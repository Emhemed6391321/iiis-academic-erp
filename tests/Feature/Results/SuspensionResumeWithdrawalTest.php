<?php

namespace Tests\Feature\Results;

use Illuminate\Support\Facades\DB;
use App\Models\EnrollmentStatusChange;
use App\Models\Results\Appeal;
use App\Models\StudentEnrollment;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Results\ResultHistoryReader;
use Illuminate\Support\Carbon;

/**
 * T064: suspension (beginning of the year only, once), its final application by the branch exams head, resume at the SAME level in a new
 * enrollment, withdrawal of a REGULAR student as a dropout (INTISAB untouched), and the guards (open appeal, rollover gate, duplicate request).
 */
class SuspensionResumeWithdrawalTest extends EnrollmentChangeTestCase
{
    private function atYearStart(int $days = 5): void
    {
        Carbon::setTestNow($this->yearStart()->addDays($days));
    }

    public function test_suspension_is_accepted_inside_the_policy_window_and_refused_after_it(): void
    {
        $this->atYearStart(10);
        $this->submit('SUSPENSION', $this->fresh())->assertStatus(201);

        Carbon::setTestNow($this->yearStart()->addDays(60));
        $this->submit('SUSPENSION', $this->fresh())->assertStatus(422)->assertJsonPath('code', 'outside_window');
    }

    public function test_the_window_is_the_policy_value_of_the_enrollments_own_year(): void
    {
        $e = $this->fresh();
        Carbon::setTestNow($this->yearStart()->addDays(30)); // the last day of the 30-day window
        $this->submit('SUSPENSION', $e)->assertStatus(201);
        Carbon::setTestNow($this->yearStart()->addDays(31));
        $this->submit('SUSPENSION', $this->fresh())->assertStatus(422)->assertJsonPath('code', 'outside_window');
    }

    public function test_only_the_branch_exams_head_applies_the_suspension_after_the_central_approval(): void
    {
        $this->atYearStart();
        $e = $this->fresh();
        $id = $this->approved('SUSPENSION', $e);

        $this->applyChange($id, $this->manager())->assertForbidden(); // a branch manager requests, the exams head applies
        $this->assertSame('ENROLLED', $e->fresh()->annual_status);

        $officer = $this->officer();
        $this->applyChange($id, $officer)->assertOk();
        $change = $this->change($id);
        $this->assertSame('SUSPENDED', $e->fresh()->annual_status);
        $this->assertSame((int) $officer->id, (int) $change->branch_head_applied_by);
        $this->assertNotNull($change->branch_head_applied_at);

        $row = EnrollmentStatusChange::where('enrollment_id', $e->id)->firstOrFail(); // through EnrollmentLedger::changeStatus
        $this->assertSame(['ENROLLED', 'SUSPENDED'], [$row->from_status, $row->to_status]);
        $this->assertStringContainsString('إيقاف قيد', $row->reason);
    }

    public function test_a_second_suspension_is_refused_but_a_rejected_one_does_not_count(): void
    {
        $this->atYearStart();
        $e = $this->fresh();
        $first = (int) $this->submit('SUSPENSION', $e)->assertStatus(201)->json('data.id');
        $this->decideChange($first, 'REJECTED', null, 'العذر غير موثق بما يكفي')->assertOk();

        $second = $this->approved('SUSPENSION', $e); // allowed: the first was rejected
        $this->applyChange($second)->assertOk();

        $this->submit('SUSPENSION', $e)->assertStatus(422);
        $later = $this->enrollIn($this->yearBId, $this->branchA); // another student unaffected
        $this->assertNotNull($later);
        $this->assertSame(1, \App\Models\Results\EnrollmentChangeRequest::withoutGlobalScopes()->where('student_id', $e->student_id)->where('type', 'SUSPENSION')->whereNotNull('suspension_once_key')->count());
    }

    public function test_a_second_suspension_for_the_same_student_in_a_later_year_is_refused(): void
    {
        $this->atYearStart();
        $e = $this->fresh();
        $this->applyChange($this->approved('SUSPENSION', $e))->assertOk();
        $next = app(EnrollmentLedger::class)->create([
            'student_id' => $e->student_id, 'academic_year_id' => $this->yearBId, 'study_year_id' => $e->study_year_id,
            'branch_id' => $e->branch_id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL', 'previous_enrollment_id' => $e->id,
        ]);
        Carbon::setTestNow($this->yearStart($this->yearBId)->addDays(3));

        $this->submit('SUSPENSION', $next)->assertStatus(422)->assertJsonPath('code', 'suspension_once');
    }

    public function test_resume_creates_a_new_enrollment_at_the_same_level_and_the_suspended_year_is_not_a_result_year(): void
    {
        $this->atYearStart();
        $e = $this->fresh('REGULAR', 2);
        $this->applyChange($this->approved('SUSPENSION', $e))->assertOk();

        $id = $this->approved('RESUME', $e->fresh());
        $this->applyChange($id)->assertOk();

        $new = StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('academic_year_id', $this->yearBId)->firstOrFail();
        $this->assertSame((int) $e->study_year_id, (int) $new->study_year_id, 'resumes at the SAME level (US5.4)');
        $this->assertSame((int) $e->id, (int) $new->previous_enrollment_id);
        $this->assertSame('ENROLLED', $new->annual_status);
        $this->assertSame('SUSPENDED', $e->fresh()->annual_status, 'the suspended row is history, not rewritten');
        $this->assertSame([], app(ResultHistoryReader::class)->previousResults($new), 'a suspended year carries no result: it never counts as a failed year');
    }

    public function test_resume_is_refused_for_an_enrollment_that_is_not_suspended(): void
    {
        $this->atYearStart();
        $this->submit('RESUME', $this->fresh())->assertStatus(409);
    }

    public function test_withdrawal_of_a_regular_student_is_a_dropout_with_a_reason(): void
    {
        $this->atYearStart();
        $e = $this->fresh();
        $this->applyChange($this->approved('WITHDRAWAL', $e))->assertOk();

        $this->assertSame('DISCONTINUED', $e->fresh()->annual_status);
        $row = EnrollmentStatusChange::where('enrollment_id', $e->id)->firstOrFail();
        $this->assertSame('DISCONTINUED', $row->to_status);
        $this->assertStringContainsString('سحب ملف', $row->reason);
        $this->assertNotNull($row->changed_by);
    }

    public function test_withdrawal_does_not_apply_to_an_intisab_student(): void
    {
        $this->atYearStart();
        $e = $this->fresh('INTISAB');
        $this->submit('WITHDRAWAL', $e)->assertStatus(422);
        $this->assertSame('ENROLLED', $e->fresh()->annual_status);
    }

    public function test_a_request_is_refused_while_the_students_result_is_under_review(): void
    {
        $this->atYearStart();
        $e = $this->fresh();
        $release = $this->release($this->branchA);
        Appeal::withoutGlobalScopes()->create([
            'appeal_number' => 'AP-2099-000007', 'branch_id' => $this->branchA->id, 'enrollment_id' => $e->id, 'release_id' => $release->id, 'round' => 'FIRST',
            'filed_by' => $this->manager()->id, 'filed_at' => now(), 'deadline_at' => now()->addDays(3), 'status' => 'FILED', 'open_key' => $e->id * 10 + 1,
        ]);

        $this->submit('SUSPENSION', $e)->assertStatus(422)->assertJsonPath('code', 'result_under_review');
        $this->submit('WITHDRAWAL', $e)->assertStatus(422)->assertJsonPath('code', 'result_under_review');
    }

    public function test_a_request_is_refused_while_the_previous_year_rollover_is_incomplete(): void
    {
        $this->atYearStart();
        $stale = $this->fresh();
        app(\App\Services\Academic\AcademicYearLifecycleService::class)->activate($this->yearB()); // the new year begins; this record was not rolled over

        $this->submit('WITHDRAWAL', $stale)->assertStatus(422)->assertJsonPath('message', 'لا يمكن إجراء حركة على الطالب قبل اكتمال ترحيل قيده من العام السابق.');
        $this->assertSame('ENROLLED', $stale->fresh()->annual_status);
    }

    public function test_a_duplicate_open_request_of_the_same_type_is_refused(): void
    {
        $this->atYearStart();
        $e = $this->fresh();
        $this->submit('WITHDRAWAL', $e)->assertStatus(201);
        $this->submit('WITHDRAWAL', $e)->assertStatus(422)->assertJsonPath('code', 'duplicate_open');
        $this->assertSame(1, \App\Models\Results\EnrollmentChangeRequest::withoutGlobalScopes()->where('student_id', $e->student_id)->count());
    }

    public function test_the_reason_is_required(): void
    {
        $this->atYearStart();
        $this->submit('WITHDRAWAL', $this->fresh(), ['reason' => 'قصير'])->assertStatus(422);
        $this->submit('WITHDRAWAL', $this->fresh(), ['reason' => ''])->assertStatus(422);
    }

    public function test_cancel_withdraws_an_open_request_with_a_reason_and_frees_the_slot(): void
    {
        $this->atYearStart();
        $e = $this->fresh();
        $id = (int) $this->submit('WITHDRAWAL', $e)->assertStatus(201)->json('data.id');

        $this->actingAs($this->manager())->postJson("/api/v1/enrollment-changes/{$id}/cancel", ['reason' => 'x'])->assertStatus(422);
        $this->actingAs($this->manager())->postJson("/api/v1/enrollment-changes/{$id}/cancel", ['reason' => 'تراجع ولي الأمر عن الطلب'])->assertOk();
        $this->assertSame('CANCELLED', $this->change($id)->status);
        $this->decideChange($id)->assertStatus(409);
        $this->submit('WITHDRAWAL', $e)->assertStatus(201);
    }

    public function test_an_applied_withdrawal_marks_the_student_as_discontinued(): void
    {
        $e = $this->fresh();
        DB::table('students')->where('id', $e->student_id)->update(['academic_status' => 'ENROLLED_ACTIVE']);

        $this->applyChange($this->approved('WITHDRAWAL', $e))->assertOk();

        $this->assertSame('DISCONTINUED', DB::table('students')->where('id', $e->student_id)->value('academic_status'));
        $this->assertSame(1, DB::table('student_status_history')->where('student_id', $e->student_id)
            ->where('old_status', 'ENROLLED_ACTIVE')->where('new_status', 'DISCONTINUED')->count());
    }
}
