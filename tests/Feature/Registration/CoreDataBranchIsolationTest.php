<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeRequest;
use App\Models\Permission;
use PHPUnit\Framework\Attributes\Test;

/**
 * T077 / Constitution III: core-change requests are branch-scoped, and submitting one needs students.approve_branch.
 */
class CoreDataBranchIsolationTest extends RegistrationTestCase
{
    private function submitFor($student, $user)
    {
        return $this->actingAs($user)->post("/api/v1/students/{$student->id}/core-change-requests", [
            'changes' => ['birth_place' => 'بنغازي'], 'reason' => 'تصحيح مكان الميلاد بعد مراجعة الوثيقة',
        ], ['Accept' => 'application/json']);
    }

    #[Test]
    public function another_branch_cannot_submit_a_core_change_request_for_my_student(): void
    {
        $this->submitFor($this->studentB, $this->managerA)->assertNotFound();
        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->count());
    }

    #[Test]
    public function another_branch_cannot_list_my_students_core_change_requests(): void
    {
        $this->actingAs($this->managerB)->getJson("/api/v1/students/{$this->studentA->id}/core-change-requests")->assertNotFound();
    }

    #[Test]
    public function a_branch_user_without_students_approve_branch_cannot_submit(): void
    {
        $perm = Permission::where('code', 'students.approve_branch')->firstOrFail();
        $this->managerB->directPermissions()->syncWithoutDetaching([$perm->id => ['is_granted' => false]]);
        $this->managerB->unsetRelation('directPermissions');

        $this->submitFor($this->studentB, $this->managerB)->assertForbidden();
        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->count());
    }

    #[Test]
    public function the_branch_owner_can_list_and_central_users_can_see_every_branch(): void
    {
        $this->submitFor($this->studentA, $this->managerA)->assertCreated();

        $this->actingAs($this->managerA)->getJson("/api/v1/students/{$this->studentA->id}/core-change-requests")
            ->assertOk()->assertJsonCount(1, 'requests');
        $this->actingAs($this->gm)->getJson("/api/v1/students/{$this->studentA->id}/core-change-requests")
            ->assertOk()->assertJsonCount(1, 'requests');
        $this->actingAs($this->gm)->getJson('/api/v1/admin-requests/central')->assertOk();
    }

    #[Test]
    public function a_foreign_branch_cannot_decide_a_core_change_request_by_branch_scope(): void
    {
        $this->submitFor($this->studentA, $this->managerA)->assertCreated();
        $request = AdministrativeRequest::withoutGlobalScopes()->where('request_type', 'CORE_DATA_CHANGE')->firstOrFail();

        $this->actingAs($this->managerB)->getJson("/api/v1/admin-requests/{$request->id}")->assertNotFound();
    }

    #[Test]
    public function the_generic_request_endpoint_refuses_core_data_changes(): void
    {
        $this->actingAs($this->managerA)->postJson('/api/v1/admin-requests', [
            'request_type' => 'CORE_DATA_CHANGE', 'student_id' => $this->studentA->id,
            'justification' => 'محاولة تعديل بيانات أساسية من المسار العام',
        ])->assertStatus(422)->assertJsonPath('code', 'USE_CORE_CHANGE_REQUEST');
        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->count());
    }
}
