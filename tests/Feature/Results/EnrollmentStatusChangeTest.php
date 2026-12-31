<?php

namespace Tests\Feature\Results;

use App\Services\StudentStateMachineService;
use App\Models\Student;
use App\Models\Permission;
use App\Models\StudentEnrollment;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\EnrollmentLedger;
use Illuminate\Support\Facades\DB;

/** Manual change of the annual status by the head of the studies and exams office: reason, audit entry and every guard. */
class EnrollmentStatusChangeTest extends EnrollmentChangeTestCase
{
    private const PERM = 'enrollments.change_status';

    private function officeHead(): \App\Models\User
    {
        return $this->central([self::PERM]);
    }

    protected function setStatus(int $id, string $status = 'DISCONTINUED', string $reason = 'انقطع الطالب عن الدراسة', ?\App\Models\User $by = null)
    {
        return $this->actingAs($by ?? $this->officeHead())->postJson("/api/v1/enrollment-status/{$id}", ['status' => $status, 'reason' => $reason]);
    }

    private function statusOf(StudentEnrollment $e): string
    {
        return (string) StudentEnrollment::withoutGlobalScopes()->findOrFail($e->id)->annual_status;
    }

    public function test_the_permission_is_granted_to_the_office_head_and_super_admin_only(): void
    {
        $code = Permission::where('code', self::PERM)->first();
        $this->assertNotNull($code);
        $this->assertSame('تغيير الحالة السنوية', $code->display_name);
        $roles = DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->where('role_permissions.permission_id', $code->id)->pluck('roles.name')->sort()->values()->all();
        $this->assertSame(['hq_studies_exams_office_director', 'super_admin'], $roles);
    }

    public function test_the_change_is_saved_and_the_audit_trail_has_old_new_reason_and_user(): void
    {
        $e = $this->fresh();
        $user = $this->officeHead();

        $this->setStatus($e->id, 'SUSPENDED', 'إيقاف بقرار إداري مؤقت', $user)->assertOk()->assertJsonPath('data.status', 'SUSPENDED');

        $this->assertSame('SUSPENDED', $this->statusOf($e));
        $row = DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_STATUS_CHANGED')->where('entity_id', $e->id)->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertSame($user->id, (int) $row->user_id);
        $this->assertStringContainsString('إيقاف بقرار إداري مؤقت', (string) $row->reason);
        $this->assertStringContainsString('ENROLLED', json_encode($row, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('SUSPENDED', json_encode($row, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, DB::table('enrollment_status_changes')->where('enrollment_id', $e->id)->where('from_status', 'ENROLLED')->where('to_status', 'SUSPENDED')->count());
    }

    public function test_the_office_director_role_and_super_admin_can_use_it(): void
    {
        $this->setStatus($this->fresh()->id, 'DISCONTINUED', 'انقطع الطالب عن الدراسة', $this->director())->assertOk();
        $this->setStatus($this->fresh()->id, 'DISCONTINUED', 'انقطع الطالب عن الدراسة', $this->superAdmin())->assertOk();
    }

    public function test_a_user_without_the_permission_is_refused_and_nothing_changes(): void
    {
        $e = $this->fresh();
        $this->setStatus($e->id, 'DISCONTINUED', 'انقطع الطالب عن الدراسة', $this->manager())->assertForbidden();
        $this->actingAs($this->manager())->getJson("/api/v1/enrollment-status/{$e->id}")->assertForbidden();
        $this->assertSame('ENROLLED', $this->statusOf($e));
    }

    public function test_validation_reason_and_status(): void
    {
        $e = $this->fresh();
        $this->setStatus($e->id, 'DISCONTINUED', '')->assertStatus(422);
        $this->setStatus($e->id, 'DISCONTINUED', 'abc')->assertStatus(422);
        $this->setStatus($e->id, 'GRADUATED')->assertStatus(422);
        $this->setStatus($e->id, 'TRANSFERRED')->assertStatus(422);
        $this->setStatus($e->id, 'NOPE')->assertStatus(422);
        $this->actingAs($this->officeHead())->postJson("/api/v1/enrollment-status/{$e->id}", ['reason' => 'سبب كاف للتغيير'])->assertStatus(422);
        $this->setStatus($e->id, 'ENROLLED')->assertStatus(409); // already the current status
        $this->assertSame('ENROLLED', $this->statusOf($e));
        $this->assertSame(0, DB::table('enrollment_status_changes')->where('enrollment_id', $e->id)->count());
    }

    public function test_a_branch_user_never_reaches_another_branchs_enrollment(): void
    {
        $foreign = $this->enrollIn($this->yearId, $this->branchB);
        $own = $this->enrollIn($this->yearId, $this->branchA);
        $branchUser = $this->userWithPermissions([self::PERM], $this->branchA);

        $this->setStatus($foreign->id, 'DISCONTINUED', 'انقطع الطالب عن الدراسة', $branchUser)->assertNotFound();
        $this->actingAs($branchUser)->getJson("/api/v1/enrollment-status/{$foreign->id}")->assertNotFound();
        $this->assertSame('ENROLLED', $this->statusOf($foreign));

        $this->setStatus($own->id, 'DISCONTINUED', 'انقطع الطالب عن الدراسة', $branchUser)->assertOk();
    }

    public function test_a_voided_enrollment_is_refused(): void
    {
        $e = $this->fresh();
        app(EnrollmentLedger::class)->void($e, 'قيد خاطئ', $this->superAdmin()->id);
        $this->setStatus($e->id)->assertStatus(409);
    }

    public function test_an_outcome_status_is_not_changed_by_hand(): void
    {
        $e = $this->fresh();
        app(EnrollmentLedger::class)->changeStatus($e, 'PROMOTED', 'ترحيل سنوي', $this->superAdmin()->id);
        $this->setStatus($e->id, 'ENROLLED')->assertStatus(409);
        $this->assertSame('PROMOTED', $this->statusOf($e));
    }

    public function test_a_closed_year_is_refused(): void
    {
        $e = $this->fresh();
        DB::table('academic_years')->where('id', $this->yearId)->update(['lifecycle' => 'CLOSED']);
        $this->setStatus($e->id)->assertStatus(422)->assertJsonPath('code', 'year_closed');
        $this->assertSame('ENROLLED', $this->statusOf($e));
    }

    public function test_a_computed_result_is_never_contradicted(): void
    {
        $e = $this->fresh();
        $this->storeResult($e, 'PROMOTED', 'FIRST', 'COMPUTED');
        $this->setStatus($e->id)->assertStatus(422)->assertJsonPath('code', 'has_result');
        $this->assertSame('ENROLLED', $this->statusOf($e));
    }

    public function test_an_approved_or_announced_release_freezes_the_branch_year(): void
    {
        $e = $this->fresh();
        $this->release($this->branchA, $this->yearId, 'FIRST', 'ANNOUNCED');
        $this->setStatus($e->id)->assertStatus(422)->assertJsonPath('code', 'results_frozen');
        $this->assertSame('ENROLLED', $this->statusOf($e));
    }

    public function test_an_enrollment_with_a_follow_up_row_is_refused(): void
    {
        $e = $this->fresh();
        app(EnrollmentLedger::class)->createFollowUp($e, (int) $e->study_year_id, 'REGULAR', $this->yearBId);
        $this->setStatus($e->id)->assertStatus(422)->assertJsonPath('code', 'rollover');
    }

    public function test_the_movement_lock_before_rollover_is_respected(): void
    {
        $e = $this->fresh();
        app(AcademicYearLifecycleService::class)->activate($this->yearB());
        $this->setStatus($e->id)->assertStatus(422)->assertJsonPath('code', 'blocked');
        $this->assertSame('ENROLLED', $this->statusOf($e));
    }

    public function test_an_open_change_request_blocks_the_manual_change(): void
    {
        $e = $this->fresh();
        $this->submit('WITHDRAWAL', $e)->assertStatus(201);
        $this->setStatus($e->id)->assertStatus(422)->assertJsonPath('code', 'open_request');
        $this->assertSame('ENROLLED', $this->statusOf($e));
    }

    public function test_the_read_lists_every_year_with_the_reason_a_row_is_locked(): void
    {
        $e = $this->fresh();
        $this->storeResult($e, 'PROMOTED', 'FIRST', 'COMPUTED');

        $json = $this->actingAs($this->officeHead())->getJson("/api/v1/enrollment-status/{$e->id}")->assertOk()->json('data');
        $this->assertSame(['ENROLLED', 'SUSPENDED', 'DISCONTINUED'], array_keys($json['targets']));
        $row = collect($json['rows'])->firstWhere('enrollment_id', $e->id);
        $this->assertSame('مقيد', $row['status_label']);
        $this->assertFalse($row['can_change']);
        $this->assertNotEmpty($row['block_reason']);
    }

    public function test_the_student_file_follows_the_return_to_enrolled_after_a_suspended_step(): void
    {
        $e = $this->fresh();
        DB::table('students')->where('id', $e->student_id)->update(['academic_status' => 'ENROLLED_ACTIVE']);

        foreach (['DISCONTINUED', 'SUSPENDED', 'ENROLLED'] as $to) {
            $this->setStatus($e->id, $to, 'تصحيح حالة القيد من المكتب')->assertOk();
        }

        $this->assertSame('ENROLLED_ACTIVE', DB::table('students')->where('id', $e->student_id)->value('academic_status'));
    }

    public function test_a_suspension_from_the_student_file_is_not_lifted_by_the_office_screen(): void
    {
        $e = $this->fresh();
        DB::table('students')->where('id', $e->student_id)->update(['academic_status' => 'ENROLLED_ACTIVE']);
        $student = Student::withoutGlobalScopes()->findOrFail($e->student_id);
        app(StudentStateMachineService::class)->transition($student, 'SUSPENDED', 'إيقاف قيد بطلب رسمي', null, $this->superAdmin());

        $this->setStatus($e->id, 'SUSPENDED', 'تصحيح حالة القيد من المكتب')->assertOk();
        $this->setStatus($e->id, 'ENROLLED', 'تصحيح حالة القيد من المكتب')->assertOk();

        $this->assertSame('SUSPENDED', DB::table('students')->where('id', $e->student_id)->value('academic_status'));
    }
}
