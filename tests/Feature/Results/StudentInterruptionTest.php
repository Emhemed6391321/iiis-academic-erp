<?php

namespace Tests\Feature\Results;

use App\Models\EnrollmentStatusRequest;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentStatusHistory;
use Illuminate\Support\Facades\DB;

/** «منقطع» from the student's file: the reason is required, kept in the file and the history, and the year's enrollment follows. */
class StudentInterruptionTest extends EnrollmentChangeTestCase
{
    private const REASON = 'سافر مع أسرته ولم يعد إلى الدراسة';

    private function toStatus(StudentEnrollment $e, string $status, string $reason = self::REASON, ?\App\Models\User $by = null)
    {
        return $this->actingAs($by ?? $this->superAdmin())->postJson("/api/v1/students/{$e->student_id}/file/change-status", ['new_status' => $status, 'reason' => $reason]);
    }

    private function assertStatuses(StudentEnrollment $e, string $student, string $annual): void
    {
        $this->assertSame($student, Student::withoutGlobalScopes()->findOrFail($e->student_id)->academic_status);
        $this->assertSame($annual, StudentEnrollment::withoutGlobalScopes()->findOrFail($e->id)->annual_status);
    }

    public function test_the_reason_is_required_and_is_kept_in_the_file_and_the_history(): void
    {
        $e = $this->fresh();
        foreach (['', '    ', 'سفر'] as $short) {
            $this->toStatus($e, 'DISCONTINUED', $short)->assertStatus(422);
        }
        $this->assertStatuses($e, 'ENROLLED_ACTIVE', 'ENROLLED');

        $this->toStatus($e, 'DISCONTINUED')->assertOk()->assertJsonPath('student.status_label', 'منقطع')->assertJsonPath('interruption.reason', self::REASON);
        $this->assertStatuses($e, 'DISCONTINUED', 'DISCONTINUED');

        $this->getJson("/api/v1/students/{$e->student_id}/file")->assertOk()
            ->assertJsonPath('interruption.reason', self::REASON)->assertJsonPath('interruption.date', now()->format('Y-m-d'));
        $this->getJson("/api/v1/students/{$e->student_id}/file/timeline")->assertOk()
            ->assertJsonPath('timeline.0.meta.label', 'انقطاع عن الدراسة')->assertJsonPath('timeline.0.new', 'منقطع')->assertJsonPath('timeline.0.reason', self::REASON);
        $this->assertSame(1, StudentStatusHistory::where('student_id', $e->student_id)->where('event_type', 'DISCONTINUED')->count(), 'One event, not one per record.');
    }

    public function test_the_return_restores_both_statuses_and_keeps_the_old_interruption_in_the_history(): void
    {
        $e = $this->fresh();
        $this->toStatus($e, 'DISCONTINUED')->assertOk();
        $this->toStatus($e, 'ENROLLED_ACTIVE', 'عاد الطالب إلى الدراسة')->assertOk()->assertJsonPath('interruption', null);
        StudentStatusHistory::create(['student_id' => $e->student_id, 'event_type' => 'SYSTEM_CHANGE', 'old_status' => 'INTISAB', 'new_status' => 'REGULAR', 'event_date' => now()->addDay()]);
        $this->getJson("/api/v1/students/{$e->student_id}/file/timeline")->assertJsonPath('timeline.0.new', 'REGULAR')->assertJsonPath('timeline.1.new', 'مقيد نشط');
        $this->assertStatuses($e, 'ENROLLED_ACTIVE', 'ENROLLED');
        $this->assertSame(1, StudentStatusHistory::where('student_id', $e->student_id)->where('event_type', 'DISCONTINUED')->count());
    }

    public function test_a_refused_enrollment_change_leaves_the_student_as_he_was(): void
    {
        $e = $this->fresh();
        $this->storeResult($e, 'PASS');
        $this->toStatus($e, 'DISCONTINUED')->assertStatus(422)->assertJsonPath('code', 'has_result');
        $this->assertStatuses($e, 'ENROLLED_ACTIVE', 'ENROLLED');
        $this->assertSame(0, StudentStatusHistory::where('student_id', $e->student_id)->where('event_type', 'DISCONTINUED')->count());
    }

    public function test_the_annual_status_screen_changes_the_student_file_too(): void
    {
        $e = $this->fresh();
        $head = $this->central(['enrollments.change_status']);
        $this->actingAs($head)->postJson("/api/v1/enrollment-status/{$e->id}", ['status' => 'DISCONTINUED', 'reason' => self::REASON])->assertOk();
        $this->assertStatuses($e, 'DISCONTINUED', 'DISCONTINUED');
        $this->assertSame(self::REASON, StudentStatusHistory::where('student_id', $e->student_id)->where('event_type', 'DISCONTINUED')->value('reason'));

        $this->actingAs($head)->postJson("/api/v1/enrollment-status/{$e->id}", ['status' => 'ENROLLED', 'reason' => 'عاد الطالب'])->assertOk();
        $this->assertStatuses($e, 'ENROLLED_ACTIVE', 'ENROLLED');
    }

    public function test_a_branch_files_a_request_and_the_approval_applies_it(): void
    {
        $e = $this->fresh();
        $branchUser = $this->userWithPermissions(['CHANGE_STUDENT_STATUS', 'students.view'], $this->branchA);

        $this->toStatus($e, 'DISCONTINUED', self::REASON, $branchUser)->assertForbidden()
            ->assertJsonPath('code', 'USE_REQUEST_FLOW')->assertJsonPath('central_request.request_type', 'DISCONTINUE');
        $submit = ['track' => 'status', 'student_id' => $e->student_id, 'request_type' => 'DISCONTINUE', 'reason' => self::REASON];
        $id = $this->postJson('/api/v1/student-workflow/submit', $submit)->assertOk()->json('data.id');
        $this->postJson('/api/v1/student-workflow/submit', $submit)->assertStatus(422);
        $this->assertStatuses($e, 'ENROLLED_ACTIVE', 'ENROLLED');

        $this->actingAs($this->superAdmin())->getJson('/api/v1/student-workflow/requests?track=status')->assertOk()->assertJsonPath('data.items.0.type_label', 'انقطاع عن الدراسة');
        $this->postJson("/api/v1/student-workflow/status-request/{$id}/action", ['action' => 'APPROVE', 'notes' => 'موافق'])->assertOk();
        $this->assertSame('APPROVED', EnrollmentStatusRequest::withoutGlobalScopes()->findOrFail($id)->final_status);
        $this->assertStatuses($e, 'DISCONTINUED', 'DISCONTINUED');
        $this->getJson("/api/v1/students/{$e->student_id}/file")->assertJsonPath('interruption.reason', self::REASON . ' - موافق');
    }

    public function test_the_migration_brings_earlier_interruptions_into_the_student_file(): void
    {
        $e = $this->fresh();
        $other = $this->fresh();
        app(\App\Services\Academic\EnrollmentLedger::class)->changeStatus($e, 'DISCONTINUED', 'تغيير يدوي من مكتب الدراسة والامتحانات: ' . self::REASON, $this->superAdmin()->id);
        // the state before this release: the enrollment is interrupted and the student's file does not say it
        DB::table('students')->where('id', $e->student_id)->update(['academic_status' => 'ENROLLED_ACTIVE']);
        StudentStatusHistory::where('student_id', $e->student_id)->delete();

        $migration = require database_path('migrations/2027_04_26_000001_student_interruption_status.php');
        $migration->up();
        $migration->up();

        $this->assertStatuses($e, 'DISCONTINUED', 'DISCONTINUED');
        $this->assertStatuses($other, 'ENROLLED_ACTIVE', 'ENROLLED');
        $this->assertSame([self::REASON], StudentStatusHistory::where('student_id', $e->student_id)->where('event_type', 'DISCONTINUED')->pluck('reason')->all());
    }
}
