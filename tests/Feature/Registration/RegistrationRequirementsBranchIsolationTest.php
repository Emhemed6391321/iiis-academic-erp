<?php

namespace Tests\Feature\Registration;

class RegistrationRequirementsBranchIsolationTest extends RegistrationTestCase
{
    public function test_resolve_for_a_foreign_branch_is_not_found_for_a_branch_user(): void
    {
        $this->actingAs($this->managerB)->postJson('/api/v1/students/registration-requirements/resolve', [
            'nationality_category' => 'LIBYAN', 'branch_id' => $this->branchA->id,
        ])->assertNotFound();

        $this->actingAs($this->managerB)->postJson('/api/v1/students/registration-requirements/resolve', [
            'nationality_category' => 'LIBYAN', 'branch_id' => $this->branchB->id,
        ])->assertOk();
    }

    public function test_central_user_may_resolve_for_any_branch(): void
    {
        $this->actingAs($this->gm)->postJson('/api/v1/students/registration-requirements/resolve', [
            'nationality_category' => 'LIBYAN', 'branch_id' => $this->branchA->id,
        ])->assertOk();
    }

    public function test_a_user_without_manage_permission_cannot_put_settings(): void
    {
        foreach (['registration-requirements' => ['requirements' => [], 'reason' => 'محاولة غير مصرح بها'], 'registration-core-fields' => ['fields' => ['birth_date'], 'reason' => 'محاولة غير مصرح بها']] as $path => $body) {
            $this->actingAs($this->managerA)->putJson("/api/v1/settings/{$path}", $body)->assertForbidden();
            $this->actingAs($this->managerB)->putJson("/api/v1/settings/{$path}", $body)->assertForbidden();
        }
    }
}
