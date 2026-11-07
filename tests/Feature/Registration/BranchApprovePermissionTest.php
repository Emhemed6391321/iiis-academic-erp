<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Services\AdminSettingsService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registration\Concerns\SubmitsExceptionalRegistrations;

/**
 * T084 / US9 / SC-003: the branch approval permission `students.approve_branch`.
 *  - the migration grants it to every role that holds students.create (no behaviour change at release);
 *  - with registration.enforce_branch_approval_permission = 0 (release default) nothing changes;
 *  - with the flag = 1 a user without it saves drafts only: POST /students and the exceptional path answer 403 APPROVAL_NOT_ALLOWED;
 *  - an ordinary Libyan level-1 registration inside the window is enrolled at once, with no central request, and audited.
 */
class BranchApprovePermissionTest extends RegistrationTestCase
{
    use SubmitsExceptionalRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setRegistrationWindow('open');
    }

    /** Direct override: the user loses the approval permission although the role would give it. */
    private function revokeApprovalFrom(\App\Models\User $user): void
    {
        $perm = Permission::where('code', 'students.approve_branch')->firstOrFail();
        $user->directPermissions()->syncWithoutDetaching([$perm->id => ['is_granted' => false]]);
        $user->unsetRelation('directPermissions');
        $this->assertFalse($user->fresh()->hasPermission('students.approve_branch'));
    }

    private function setFlag(string $value): void
    {
        AdminSettingsService::setSetting('registration.enforce_branch_approval_permission', $value, 'registration', null, 'string', $this->gm->id);
        AdminSettingsService::clearCache();
    }

    public function test_every_role_that_holds_students_create_also_holds_approve_branch(): void
    {
        $createRoles = Role::whereHas('permissions', fn ($q) => $q->where('code', 'students.create'))->pluck('name')->all();
        $this->assertNotEmpty($createRoles);

        foreach ($createRoles as $name) {
            $codes = Role::where('name', $name)->firstOrFail()->permissions()->pluck('code')->all();
            $this->assertContains('students.approve_branch', $codes, "role {$name} must keep the registration right");
        }
    }

    public function test_release_default_flag_is_zero_and_a_user_without_the_permission_still_enrolls(): void
    {
        $this->assertSame('0', (string) AdminSettingsService::getSetting('registration.enforce_branch_approval_permission'));
        $this->revokeApprovalFrom($this->managerA);

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([], $this->branchA->id))
            ->assertCreated()->assertJsonPath('student.academic_status', 'ENROLLED_ACTIVE');
    }

    public function test_flag_on_refuses_a_direct_registration_without_the_permission(): void
    {
        $this->setFlag('1');
        $this->revokeApprovalFrom($this->managerA);
        $before = Student::withoutGlobalScopes()->count();

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([], $this->branchA->id))
            ->assertStatus(403)->assertJsonPath('code', 'APPROVAL_NOT_ALLOWED');

        $this->assertSame($before, Student::withoutGlobalScopes()->count(), 'nothing is enrolled and no number is issued');
        $this->assertSame(0, Student::withoutGlobalScopes()->where('national_id', '119912340001')->count());
    }

    public function test_flag_on_refuses_the_exceptional_submission_without_the_permission(): void
    {
        $this->setFlag('1');
        $this->revokeApprovalFrom($this->managerA);
        $before = Student::withoutGlobalScopes()->count();

        $this->postExceptional($this->exceptionalPayload())
            ->assertStatus(403)->assertJsonPath('code', 'APPROVAL_NOT_ALLOWED');

        $this->assertSame($before, Student::withoutGlobalScopes()->count());
        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->count());
    }

    public function test_flag_on_still_lets_a_user_with_the_permission_enroll(): void
    {
        $this->setFlag('1');

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([], $this->branchA->id))
            ->assertCreated()->assertJsonPath('student.academic_status', 'ENROLLED_ACTIVE');
    }

    public function test_the_wizard_is_told_whether_the_caller_may_approve(): void
    {
        $this->setFlag('1');
        $this->revokeApprovalFrom($this->managerA);
        $this->actingAs($this->managerA)->getJson('/api/v1/students/registration-requirements')
            ->assertOk()->assertJsonPath('approval.enforced', true)->assertJsonPath('approval.can_approve', false);

        $this->setFlag('0');
        $this->actingAs($this->managerA)->getJson('/api/v1/students/registration-requirements')
            ->assertOk()->assertJsonPath('approval.enforced', false)->assertJsonPath('approval.can_approve', true);
    }

    public function test_an_ordinary_libyan_level_one_registration_enrolls_at_once_with_no_central_request_and_is_audited(): void
    {
        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([], $this->branchA->id))
            ->assertCreated();

        $student = Student::withoutGlobalScopes()->where('national_id', '119912340001')->firstOrFail();
        $this->assertSame('ENROLLED_ACTIVE', $student->academic_status);
        $this->assertNotEmpty($student->academic_number);
        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->where('student_id', $student->id)->count());

        $audit = DB::table('system_audit_trails')->where('event_type', 'STUDENT_REGISTERED')->where('entity_id', (string) $student->id)->first();
        $this->assertNotNull($audit, 'the registration writes STUDENT_REGISTERED');
        $this->assertSame((int) $this->managerA->id, (int) $audit->user_id, 'the audit row names the registering user');
        $this->assertNotNull($audit->created_at);
    }
}
