<?php

namespace Tests\Feature\Rollover;

use App\Models\EnrollmentStatusChange;
use App\Models\Results\EnrollmentChangeRequest;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\StudentEnrollment;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Rollover\RolloverExecutor;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fingerprint;

/**
 * T075: per item EnrollmentLedger::createFollowUp (INSERT only, previous_enrollment_id, source PROMOTION); the source row keeps every
 * immutable field and only annual_status moves through the ledger; one failing student is marked ERROR and the run continues.
 */
class RolloverExecutorTest extends RolloverTestCase
{
    /** The immutable part of an enrollment row (everything except the status columns). */
    private function immutable(StudentEnrollment $e): array
    {
        return (array) DB::table('student_enrollments')->where('id', $e->id)->first(['id', 'student_id', 'academic_year_id', 'study_year_id', 'branch_id', 'enrollment_type', 'department_id', 'source', 'previous_enrollment_id', 'created_at']);
    }

    private function started(): RolloverRun
    {
        return $this->finish($this->startRun($this->plan()));
    }

    public function test_each_outcome_creates_the_right_follow_up_and_moves_only_the_source_status(): void
    {
        ['promoted' => $promoted, 'repeat' => $repeat, 'graduate' => $graduate] = $this->cohortWorld();
        $before = [$promoted->id => $this->immutable($promoted), $repeat->id => $this->immutable($repeat), $graduate->id => $this->immutable($graduate)];

        $run = $this->started();

        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->status);
        $targetOf = fn (StudentEnrollment $e) => StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $e->id)->first();

        $up = $targetOf($promoted);
        $this->assertSame($this->yearBId, (int) $up->academic_year_id);
        $this->assertSame($this->level(2)->id, (int) $up->study_year_id, 'promoted to the next level');
        $this->assertSame('PROMOTION', $up->source);
        $this->assertSame('ENROLLED', $up->annual_status);
        $this->assertSame($promoted->student_id, $up->student_id);

        $again = $targetOf($repeat);
        $this->assertSame($this->level(1)->id, (int) $again->study_year_id, 'the repeater stays in the same level');
        $this->assertFalse((bool) $again->is_exceptional_year);

        $this->assertNull($targetOf($graduate), 'a graduate gets no new enrollment');

        $this->assertSame('PROMOTED', $promoted->fresh()->annual_status);
        $this->assertSame('HELD_BACK', $repeat->fresh()->annual_status);
        $this->assertSame('GRADUATED', $graduate->fresh()->annual_status);
        foreach ([$promoted, $repeat, $graduate] as $source) {
            $this->assertSame($before[$source->id], $this->immutable($source), 'every immutable field of the source is unchanged');
        }
        $this->assertSame(['DONE'], RolloverItem::withoutGlobalScopes()->where('run_id', $run->id)->pluck('status')->unique()->values()->all());
        $this->assertSame(1, EnrollmentStatusChange::where('enrollment_id', $promoted->id)->count());
    }

    public function test_nothing_outside_the_enrollment_ledger_and_the_legacy_mirror_changes(): void
    {
        $this->cohortWorld();
        $beforeGrades = Fingerprint::take(['grade_batches', 'student_grades', 'administrative_requests']);
        $students = DB::table('students')->orderBy('id')->get()->map(fn ($s) => collect((array) $s)->except(['current_study_year_id', 'enrolled_academic_year_id', 'updated_at'])->all())->all();

        $this->started();

        $this->assertSame([], array_diff(Fingerprint::diff($beforeGrades, Fingerprint::take(['grade_batches', 'student_grades', 'administrative_requests'])), ['administrative_requests']), 'only the numbered decision is added to the requests');
        $after = DB::table('students')->orderBy('id')->get()->map(fn ($s) => collect((array) $s)->except(['current_study_year_id', 'enrolled_academic_year_id', 'updated_at'])->all())->all();
        $this->assertSame($students, $after, 'students keep every column but the two legacy mirror columns');
    }

    public function test_the_legacy_mirror_follows_the_new_enrollment_only_for_enrolled_ones(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();

        $this->started();

        $student = DB::table('students')->where('id', $promoted->student_id)->first();
        $this->assertSame($this->level(2)->id, (int) $student->current_study_year_id);
        $this->assertSame($this->yearBId, (int) $student->enrolled_academic_year_id);
    }

    public function test_an_exceptional_year_creates_an_exceptional_enrollment(): void
    {
        $e = $this->enrolledAfter(['REPEAT'], 'REPEAT');
        EnrollmentChangeRequest::withoutGlobalScopes()->create([
            'request_number' => 'EC-2031-000001', 'branch_id' => $e->branch_id, 'student_id' => $e->student_id, 'enrollment_id' => $e->id,
            'type' => 'EXCEPTIONAL_YEAR', 'status' => 'APPROVED', 'origin' => 'MANUAL',
        ]);
        $this->release($this->branchA);

        $this->started();

        $target = StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $e->id)->firstOrFail();
        $this->assertTrue((bool) $target->is_exceptional_year);
        $this->assertSame($this->level(1)->id, (int) $target->study_year_id);
        $this->assertSame('FAILED', $e->fresh()->annual_status);
    }

    public function test_a_resumed_student_gets_an_enrollment_and_a_deferred_one_does_not(): void
    {
        $resume = $this->enrolled('PROMOTED');
        $defer = $this->enrolled('PROMOTED');
        foreach ([$resume, $defer] as $e) {
            app(EnrollmentLedger::class)->changeStatus($e, 'SUSPENDED', 'إيقاف قيد بقرار مركزي');
        }
        EnrollmentChangeRequest::withoutGlobalScopes()->create([
            'request_number' => 'EC-2031-000002', 'branch_id' => $resume->branch_id, 'student_id' => $resume->student_id, 'enrollment_id' => $resume->id,
            'type' => 'RESUME', 'status' => 'APPROVED', 'origin' => 'MANUAL',
        ]);
        $this->release($this->branchA);

        $run = $this->started();

        $this->assertSame(1, StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $resume->id)->count());
        $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $defer->id)->count());
        $this->assertSame('SUSPENDED', $resume->fresh()->annual_status, 'a resumed source keeps its status');
        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->status);
    }

    public function test_an_intisab_follow_up_is_provisional_until_the_branch_confirms(): void
    {
        $e = $this->enrolled('PROMOTED', 1, 'INTISAB');
        $this->release($this->branchA);

        $this->started();

        $target = StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $e->id)->firstOrFail();
        $this->assertSame('PROVISIONAL', $target->annual_status);
        $this->assertSame('INTISAB', $target->enrollment_type);
    }

    public function test_one_failing_student_is_marked_error_and_the_run_goes_on(): void
    {
        ['promoted' => $promoted, 'repeat' => $repeat] = $this->cohortWorld();
        // the fault: the student already holds a different enrollment in the new year (not the follow-up the plan expects)
        app(EnrollmentLedger::class)->create([
            'student_id' => $repeat->student_id, 'academic_year_id' => $this->yearBId, 'study_year_id' => $this->level(3)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL',
        ]);

        $run = $this->started();

        $this->assertSame(RolloverRun::STATUS_COMPLETED_WITH_ERRORS, $run->status);
        $this->assertSame('ERROR', $this->item($repeat)->status);
        $this->assertNotEmpty($this->item($repeat)->error);
        $this->assertSame('DONE', $this->item($promoted)->status, 'the others are not held back by the failure');
        $this->assertSame('ENROLLED', $repeat->fresh()->annual_status, 'the failed student keeps their status');
        $this->assertSame(1, $run->reconciliation['errors']);
    }

    public function test_retry_handles_one_student_after_the_fault_is_fixed(): void
    {
        ['repeat' => $repeat] = $this->cohortWorld();
        $wrong = app(EnrollmentLedger::class)->create([
            'student_id' => $repeat->student_id, 'academic_year_id' => $this->yearBId, 'study_year_id' => $this->level(3)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL',
        ]);
        $run = $this->started();
        $this->assertSame(RolloverRun::STATUS_COMPLETED_WITH_ERRORS, $run->status);

        app(EnrollmentLedger::class)->void($wrong, 'قيد خاطئ في العام الجديد');   // fix the data, then retry that one student
        $this->actingAs($this->director())->postJson('/api/v1/rollover/items/' . $this->item($repeat)->id . '/retry')->assertOk()->assertJsonPath('data.status', 'DONE');

        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->fresh()->status);
        $this->assertSame('HELD_BACK', $repeat->fresh()->annual_status);
    }

    public function test_an_existing_matching_target_counts_as_done_without_a_second_row(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        // a target the legacy hook (or an interrupted earlier attempt) already created for exactly this plan
        $existing = app(EnrollmentLedger::class)->createFollowUp($promoted, $this->level(2)->id, 'REGULAR', $this->yearBId);

        $run = $this->started();

        $this->assertSame($existing->id, $this->item($promoted)->target_enrollment_id);
        $this->assertSame(1, StudentEnrollment::withoutGlobalScopes()->where('student_id', $promoted->student_id)->where('academic_year_id', $this->yearBId)->count());
        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->status);
    }

    public function test_a_source_changed_after_the_plan_is_not_rolled_silently(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        $run = $this->plan();
        app(EnrollmentLedger::class)->changeStatus($promoted, 'SUSPENDED', 'إيقاف قيد بعد التخطيط');

        $this->startRun($run);   // start refreshes the plan: the student is now DEFER, nothing is created
        $this->finish($run);

        $this->assertSame('DEFER', $this->item($promoted)->outcome);
        $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $promoted->id)->count());
    }

    public function test_the_executor_refuses_a_run_that_is_not_running(): void
    {
        $this->cohortWorld();
        $run = $this->plan();

        $this->expectException(\App\Exceptions\Results\ResultsException::class);
        app(RolloverExecutor::class)->advance($run);
    }
}
