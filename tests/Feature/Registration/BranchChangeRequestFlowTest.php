<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeDecision;
use App\Models\EnrollmentStatusRequest;
use App\Models\StudyTypeChangeRequest;
use PHPUnit\Framework\Attributes\Test;

/**
 * R-3 (client decision, INTEGRATION.md section 12; tasks T059/T062): a BRANCH direct change of enrollment status or
 * study type goes through a central request. The endpoint refuses it with 403 USE_REQUEST_FLOW (carrying the request
 * the screen must file), and the request is filed with the reason the user typed. HQ keeps deciding directly with a
 * numbered decision. R-4 (placement) is unchanged: a branch placement change stays direct and needs no decision type.
 */
class BranchChangeRequestFlowTest extends RegistrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The buttons sfChangeStatus / sfChangeStudyType are visible only to users holding CHANGE_STUDENT_STATUS.
        $this->grant($this->managerA, 'CHANGE_STUDENT_STATUS');
        $this->managerA = $this->managerA->fresh();
    }

    #[Test]
    public function a_branch_status_change_is_refused_with_use_request_flow_and_nothing_changes_r3(): void
    {
        $this->actingAs($this->managerA)->postJson("/api/v1/students/{$this->studentA->id}/file/change-status", [
            'new_status' => 'SUSPENDED', 'reason' => 'إيقاف القيد بناءً على طلب ولي الأمر',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'USE_REQUEST_FLOW')
            ->assertJsonPath('flow', 'status-request')
            ->assertJsonPath('central_request.track', 'status')
            ->assertJsonPath('central_request.request_type', 'PAUSE');

        $this->assertSame('ENROLLED_ACTIVE', $this->studentA->fresh()->academic_status);
        $this->assertSame(0, AdministrativeDecision::withoutGlobalScopes()->count(), 'A refused change is not numbered.');
    }

    #[Test]
    public function a_branch_study_type_change_is_refused_with_use_request_flow_and_nothing_changes_r3(): void
    {
        $this->actingAs($this->managerA)->postJson("/api/v1/students/{$this->studentA->id}/file/change-study-type", [
            'new_type' => 'INTISAB', 'reason' => 'تغيير صفة القيد بناءً على طلب الطالب',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'USE_REQUEST_FLOW')
            ->assertJsonPath('flow', 'study-type-request')
            ->assertJsonPath('central_request.track', 'system')
            ->assertJsonPath('central_request.new_type', 'INTISAB');

        $this->assertSame('REGULAR', $this->studentA->fresh()->study_type);
        $this->assertSame(0, AdministrativeDecision::withoutGlobalScopes()->count());
    }

    #[Test]
    public function a_status_with_no_central_track_is_refused_with_use_request_flow_without_a_track_r3(): void
    {
        $this->actingAs($this->managerA)->postJson("/api/v1/students/{$this->studentA->id}/file/change-status", [
            'new_status' => 'EXPELLED', 'reason' => 'فصل الطالب بناءً على لائحة الانضباط',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'USE_REQUEST_FLOW')
            ->assertJsonPath('central_request', null);
        $this->assertSame('ENROLLED_ACTIVE', $this->studentA->fresh()->academic_status);
    }

    #[Test]
    public function the_typed_reason_is_filed_as_a_central_study_type_request_r3(): void
    {
        $reason = 'تغيير صفة القيد بناءً على طلب الطالب';

        $this->actingAs($this->managerA)->postJson('/api/v1/student-workflow/submit', [
            'track' => 'system', 'student_id' => $this->studentA->id, 'new_type' => 'INTISAB', 'reason' => $reason,
        ])->assertOk()->assertJsonPath('status', 'success');

        $req = StudyTypeChangeRequest::withoutGlobalScopes()->where('student_id', $this->studentA->id)->latest('id')->firstOrFail();
        $this->assertSame('INTISAB', $req->new_type);
        $this->assertSame($reason, $req->reason);
        $this->assertSame('PENDING', $req->final_status, 'Filed for HQ; nothing is applied yet.');
        $this->assertSame('REGULAR', $this->studentA->fresh()->study_type);
    }

    #[Test]
    public function the_typed_reason_is_filed_as_a_central_pause_request_r3(): void
    {
        $this->actingAs($this->managerA)->postJson('/api/v1/student-workflow/submit', [
            'track' => 'status', 'student_id' => $this->studentA->id, 'request_type' => 'PAUSE',
            'reason' => 'إيقاف القيد بناءً على طلب ولي الأمر',
        ])->assertOk()->assertJsonPath('status', 'success');

        $req = EnrollmentStatusRequest::withoutGlobalScopes()->where('student_id', $this->studentA->id)->latest('id')->firstOrFail();
        $this->assertSame('PAUSE', $req->request_type);
        $this->assertSame('PENDING', $req->final_status);
        $this->assertSame('ENROLLED_ACTIVE', $this->studentA->fresh()->academic_status);
    }

    #[Test]
    public function a_branch_placement_change_stays_direct_r4(): void
    {
        // R-4: placement needs no decision type and is not routed; the branch change is applied as before.
        $year = $this->studentA->currentStudyYear()->first() ?? \App\Models\StudyYear::orderBy('level_order')->first();
        $dept = \App\Models\Department::firstOrFail();

        $this->actingAs($this->managerA)->postJson("/api/v1/students/{$this->studentA->id}/file/change-placement", [
            'current_study_year_id' => $year->id, 'department_id' => $dept->id, 'reason' => 'تنسيب الطالب في القسم المناسب',
        ])->assertOk()->assertJsonPath('success', true);
    }

    #[Test]
    public function hq_keeps_deciding_directly_with_a_numbered_decision_r3(): void
    {
        $this->actingAs($this->gm)->postJson("/api/v1/students/{$this->studentA->id}/file/change-status", [
            'new_status' => 'SUSPENDED', 'reason' => 'إيقاف القيد بقرار مباشر من الإدارة العامة',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertSame('SUSPENDED', $this->studentA->fresh()->academic_status);
        $this->assertSame(1, AdministrativeDecision::withoutGlobalScopes()->count());
    }
}
