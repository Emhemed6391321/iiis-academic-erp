<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Assigning sections (شعب) to a user: the general administration only, written to the audit trail. */
class UserSectionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function user(string $role, ?Branch $branch = null): User
    {
        return User::factory()->create(['role_id' => Role::where('name', $role)->first()->id, 'branch_id' => $branch?->id, 'must_change_password' => false]);
    }

    private function body(User $u, array $extra): array
    {
        return $extra + ['name' => $u->name, 'email' => $u->email, 'role_id' => $u->role_id, 'branch_id' => $u->branch_id];
    }

    public function test_the_general_administration_assigns_sections_and_it_is_audited(): void
    {
        $branch = Branch::first();
        $target = $this->user('branch_manager', $branch);
        $a = Department::create(['name' => 'أ', 'code' => 'A1']);
        $b = Department::create(['name' => 'ب', 'code' => 'B1']);

        $this->actingAs($this->user('super_admin'))->putJson("/api/v1/users/{$target->id}", $this->body($target, ['section_ids' => [$a->id, $b->id]]))->assertOk();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], DB::table('user_sections')->where('user_id', $target->id)->pluck('department_id')->all());

        $row = DB::table('system_audit_trails')->where('event_type', 'USER_SECTIONS_CHANGED')->first();
        $this->assertNotNull($row);
        $payload = json_decode($row->payload, true);
        $this->assertSame([], $payload['old_section_ids']);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $payload['new_section_ids']);

        $this->actingAs($this->user('super_admin'))->putJson("/api/v1/users/{$target->id}", $this->body($target, ['section_ids' => []]))->assertOk();
        $this->assertSame(0, DB::table('user_sections')->where('user_id', $target->id)->count());
    }

    public function test_a_branch_manager_cannot_assign_sections(): void
    {
        $branch = Branch::first();
        $manager = $this->user('branch_manager', $branch);
        $target = $this->user('branch_manager', $branch);
        $a = Department::create(['name' => 'أ', 'code' => 'A1']);
        Role::where('name', 'branch_manager')->first()->permissions()->syncWithoutDetaching([\App\Models\Permission::where('code', 'users.manage')->firstOrFail()->id]);

        $this->actingAs($manager)->putJson("/api/v1/users/{$target->id}", $this->body($target, ['section_ids' => [$a->id]]))->assertOk();
        $this->assertSame(0, DB::table('user_sections')->count());
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'USER_SECTIONS_CHANGED')->count());
    }

    public function test_an_unknown_or_inactive_section_is_refused(): void
    {
        $target = $this->user('branch_manager', Branch::first());
        $off = Department::create(['name' => 'ج', 'code' => 'C1', 'is_active' => false]);

        $this->actingAs($this->user('super_admin'))->putJson("/api/v1/users/{$target->id}", $this->body($target, ['section_ids' => [$off->id]]))->assertStatus(422);
        $this->actingAs($this->user('super_admin'))->putJson("/api/v1/users/{$target->id}", $this->body($target, ['section_ids' => [999999]]))->assertStatus(422);
        $this->assertSame(0, DB::table('user_sections')->count());
    }

    public function test_the_users_list_gives_the_sections_only_to_the_general_administration(): void
    {
        $a = Department::create(['name' => 'أ', 'code' => 'A1']);
        $this->assertContains($a->id, array_column($this->actingAs($this->user('super_admin'))->getJson('/api/v1/users')->json('sections'), 'id'));
        Role::where('name', 'branch_manager')->first()->permissions()->syncWithoutDetaching([\App\Models\Permission::where('code', 'users.manage')->firstOrFail()->id]);
        $this->assertSame([], $this->actingAs($this->user('branch_manager', Branch::first()))->getJson('/api/v1/users')->json('sections'));
    }
}
