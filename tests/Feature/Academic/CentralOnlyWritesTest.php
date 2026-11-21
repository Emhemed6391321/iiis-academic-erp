<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Tests\Support\AcademicTestCase;

/** A branch user who somehow holds a central permission still cannot write years or the subject catalogue. */
class CentralOnlyWritesTest extends AcademicTestCase
{
    private function branchUserWith(array $codes): User
    {
        $role = Role::create(['name' => 'probe_branch', 'display_name' => 'probe', 'scope_type' => 'BRANCH_SCOPE', 'description' => 'probe']);
        $role->permissions()->sync(Permission::whereIn('code', $codes)->pluck('id')->all());

        return User::factory()->create(['role_id' => $role->id, 'branch_id' => $this->branchA->id, 'must_change_password' => false]);
    }

    public function test_branch_user_cannot_write_academic_years(): void
    {
        $user = $this->branchUserWith(['academic_years.manage']);
        $year = AcademicYear::query()->first();
        $this->actingAs($user);
        $this->postJson('/api/v1/academic/years', ['code' => 'Z-1', 'name' => 'x', 'start_date' => '2030-01-01', 'end_date' => '2031-01-01'])->assertStatus(403);
        $this->patchJson("/api/v1/academic/years/{$year->id}", ['code' => 'Z-2', 'name' => 'x'])->assertStatus(403);
        $this->postJson("/api/v1/academic/years/{$year->id}/activate", ['confirm' => true])->assertStatus(403);
        $this->postJson("/api/v1/academic/years/{$year->id}/close", ['reason' => 'سبب كاف للإغلاق'])->assertStatus(403);
        $this->deleteJson("/api/v1/academic/years/{$year->id}")->assertStatus(403);
    }

    public function test_branch_user_cannot_write_the_subject_catalogue(): void
    {
        $user = $this->branchUserWith(['catalog.manage']);
        $this->actingAs($user);
        $this->postJson('/api/v1/academic/subjects', ['name' => 'x', 'study_year_id' => 1, 'kind' => 'CURRENT'])->assertStatus(403);
        $this->patchJson('/api/v1/academic/subjects/1', ['name' => 'y'])->assertStatus(403);
        $this->putJson('/api/v1/academic/subjects/1/names/1', ['name' => 'y'])->assertStatus(403);
        $this->putJson('/api/v1/academic/subjects/1/equivalent', [])->assertStatus(403);
        $this->postJson('/api/v1/academic/sections', ['name' => 'x'])->assertStatus(403);
        $this->patchJson('/api/v1/academic/sections/1', ['name' => 'x'])->assertStatus(403);
        $this->postJson('/api/v1/academic/review-items/1/resolve', [])->assertStatus(403);
        $this->postJson('/api/v1/academic/courses/1/link-subject', [])->assertStatus(403);
    }
}
