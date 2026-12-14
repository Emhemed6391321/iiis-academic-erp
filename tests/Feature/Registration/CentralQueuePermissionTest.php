<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeRequest;
use App\Models\Permission;
use App\Models\User;
use App\Services\AdministrativeRequestService;
use App\Services\AdminRequests\DecisionIssuer;
use PHPUnit\Framework\Attributes\Test;

/**
 * US6 / FR-036..FR-038 (SC-007): who may decide each central case is read from the permission matrix (D6),
 * the strictest holder decides a multi-reason request, and refusals name the permissions that are missing.
 */
class CentralQueuePermissionTest extends RegistrationTestCase
{
    private function pending(string $type, string $nid, array $extra = []): AdministrativeRequest
    {
        $request = $this->makePendingRequest($this->branchA, $type, $nid);

        return $extra ? tap($request)->update($extra) : $request;
    }

    #[Test]
    public function the_studies_director_decides_the_office_types_but_not_the_age_exception(): void
    {
        $director = User::find($this->director->id);

        foreach ([
            'GRADE_LEVEL_ENROLLMENT', 'LATE_REGISTRATION', 'NON_LIBYAN_REGISTRATION', 'CORE_DATA_CHANGE',
            'ENROLLMENT_TYPE_CHANGE', 'ENROLLMENT_STATUS_CHANGE', 'TRANSFER', 'EXCEPTIONAL_YEAR',
        ] as $i => $type) {
            $request = $this->pending($type, '9991000' . str_pad((string) $i, 3, '0', STR_PAD_LEFT));
            $this->assertTrue(AdministrativeRequestService::canDecide($request, $director), "{$type} is decided by the studies director (INTEGRATION 3.2).");
        }

        $age = $this->pending('AGE_EXCEPTION', '9992000001');
        $this->assertFalse(AdministrativeRequestService::canDecide($age, $director), 'AGE_EXCEPTION stays with super_admin (+ the legacy DIR_GEN clause).');
        $this->assertTrue(AdministrativeRequestService::canDecide($age, User::find($this->gm->id)));
    }

    #[Test]
    public function the_strictest_decider_needs_the_permission_of_every_reason(): void
    {
        $user = $this->hqUserWithoutDecidePermission();
        $request = $this->pending('NON_LIBYAN_REGISTRATION', '9993000001', [
            'reasons' => ['NON_LIBYAN_REGISTRATION', 'GRADE_LEVEL_ENROLLMENT'],
        ]);

        $this->grant($user, 'admin_requests.decide.non_libyan');
        $this->assertFalse(AdministrativeRequestService::canDecide($request->fresh(), User::find($user->id)), 'One reason is not enough.');

        $this->grant($user, 'admin_requests.decide.grade_level');
        $this->assertTrue(AdministrativeRequestService::canDecide($request->fresh(), User::find($user->id)), 'Holding every reason decides it once (FR-038).');
    }

    #[Test]
    public function the_permission_matrix_grants_and_revokes_a_type_without_a_deploy(): void
    {
        $user = $this->hqUserWithoutDecidePermission();
        $role = $user->role;
        $request = $this->pending('LATE_REGISTRATION', '9994000001');
        $permission = Permission::where('code', 'admin_requests.decide.late_registration')->firstOrFail();

        $role->permissions()->detach($permission->id);
        $this->assertFalse(AdministrativeRequestService::canDecide($request, User::find($user->id)));

        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $this->assertTrue(AdministrativeRequestService::canDecide($request, User::find($user->id)), 'D6: a grant in the matrix applies at once.');

        $role->permissions()->detach($permission->id);
        $this->assertFalse(AdministrativeRequestService::canDecide($request, User::find($user->id)), 'D6: a revoke applies at once.');
    }

    #[Test]
    public function the_types_list_marks_the_later_placeholders_as_not_enabled(): void
    {
        $res = $this->actingAs($this->gm)->getJson('/api/v1/admin-requests/types')->assertOk();
        $types = collect($res->json('types'))->keyBy('type');

        $this->assertFalse($types['GRADE_UNLOCK']['enabled_in_ui']);
        $this->assertFalse($types['RESULTS_APPROVAL']['enabled_in_ui']);
        $this->assertSame('marks.unlock_decide', $types['GRADE_UNLOCK']['decide_permission']);
        $this->assertSame('results.approve_release', $types['RESULTS_APPROVAL']['decide_permission']);
        $this->assertTrue($types['LATE_REGISTRATION']['enabled_in_ui']);
        $this->assertTrue($types['LATE_REGISTRATION']['can_decide'], 'The list tells the screen which buttons to show.');

        $branch = $this->actingAs($this->managerA)->getJson('/api/v1/admin-requests/types')->assertOk();
        $this->assertFalse(collect($branch->json('types'))->keyBy('type')['LATE_REGISTRATION']['can_decide']);
    }

    #[Test]
    public function a_branch_can_create_an_enabled_type_but_not_a_disabled_or_workflow_managed_one(): void
    {
        $this->actingAs($this->managerA)->postJson('/api/v1/admin-requests', [
            'request_type' => 'LATE_REGISTRATION',
            'subject_name' => 'طالب تجريبي',
            'national_id' => '999500000001',
            'justification' => 'سبب كافٍ للطلب المتأخر',
        ])->assertCreated();

        foreach (['GRADE_UNLOCK', 'RESULTS_APPROVAL', 'TRANSFER', 'ENROLLMENT_STATUS_CHANGE', 'ENROLLMENT_TYPE_CHANGE'] as $type) {
            $this->actingAs($this->managerA)->postJson('/api/v1/admin-requests', [
                'request_type' => $type,
                'subject_name' => 'طالب تجريبي',
                'national_id' => '999500000002',
                'justification' => 'محاولة إنشاء نوع غير مفتوح',
            ])->assertStatus(422);
        }

        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->where('national_id', '999500000002')->count(), 'Refused types create no request.');
    }

    #[Test]
    public function a_decision_of_a_workflow_managed_request_is_refused_with_its_code(): void
    {
        app(DecisionIssuer::class)->issue('TRANSFER', [
            'type' => 'student_transfers', 'id' => 77, 'student' => $this->studentA,
            'branch_id' => $this->branchA->id, 'summary' => 'نقل مكتمل في مساره',
        ], 'APPROVED', $this->gm, 'اعتماد نهائي');

        $request = AdministrativeRequest::withoutGlobalScopes()->where('request_type', 'TRANSFER')->firstOrFail();

        $this->actingAs($this->gm)->postJson("/api/v1/admin-requests/{$request->id}/decide", [
            'outcome' => 'REJECTED', 'notes' => 'محاولة تعديل قرار صادر',
        ])->assertStatus(422)->assertJsonPath('code', 'WORKFLOW_MANAGED');

        $this->assertSame(1, \App\Models\AdministrativeDecision::withoutGlobalScopes()->count(), 'FR-026: an issued decision is not decided again.');
    }

    #[Test]
    public function a_refusal_to_decide_names_the_permissions_that_are_missing(): void
    {
        $user = $this->hqUserWithoutDecidePermission();
        $request = $this->pending('LATE_REGISTRATION', '9996000001');

        $this->actingAs(User::find($user->id))->postJson("/api/v1/admin-requests/{$request->id}/decide", [
            'outcome' => 'APPROVED',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'DECIDE_NOT_ALLOWED')
            ->assertJsonPath('required.0', 'admin_requests.decide.late_registration');

        $this->assertSame(AdministrativeRequest::STATUS_PENDING, $request->fresh()->status);
    }
}
