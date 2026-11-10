<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\EmployeePlacement;
use App\Models\JobPosition;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SystemAuditTrail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UsersAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function user(string $role, array $extra = []): User
    {
        return User::factory()->create(array_merge([
            'role_id' => Role::where('name', $role)->first()->id,
            'must_change_password' => false,
        ], $extra));
    }

    private function perm(string $code): Permission
    {
        return Permission::where('code', $code)->firstOrFail();
    }

    public function test_non_super_admin_cannot_change_own_role_permissions(): void
    {
        $it = $this->user('hq_it_office');
        $this->actingAs($it)->postJson('/api/v1/permissions/toggle', [
            'role_id' => $it->role_id, 'permission_id' => $this->perm('audit.view')->id, 'enabled' => false,
        ])->assertStatus(403);
        $this->assertTrue(Role::find($it->role_id)->permissions->contains('code', 'audit.view'));
    }

    public function test_non_super_admin_cannot_grant_a_permission_they_do_not_hold(): void
    {
        $it = $this->user('hq_it_office');
        $other = Role::where('name', 'hq_media_office')->first();

        $this->actingAs($it)->postJson('/api/v1/permissions/toggle', [
            'role_id' => $other->id, 'permission_id' => $this->perm('backups.manage')->id, 'enabled' => true,
        ])->assertOk();

        $notHeld = Permission::whereNotIn('id', $it->role->permissions->pluck('id'))->first();
        $this->actingAs($it)->postJson('/api/v1/permissions/toggle', [
            'role_id' => $other->id, 'permission_id' => $notHeld->id, 'enabled' => true,
        ])->assertStatus(403);
        $this->assertFalse($other->fresh()->permissions->contains('id', $notHeld->id));
    }

    public function test_non_super_admin_cannot_rename_super_admin_role(): void
    {
        $it = $this->user('hq_it_office');
        $role = Role::where('name', 'super_admin')->first();
        $this->actingAs($it)->putJson("/api/v1/permissions/roles/{$role->id}/title", ['display_name' => 'اسم آخر'])
            ->assertStatus(403);
        $this->assertSame('المدير العام', $role->fresh()->display_name);
    }

    public function test_user_overrides_follow_the_same_rules(): void
    {
        $it = $this->user('hq_it_office');
        $target = $this->user('hq_media_office');
        $notHeld = Permission::whereNotIn('id', $it->role->permissions->pluck('id'))->first();

        $this->actingAs($it)->postJson("/api/v1/users/{$target->id}/permissions", [
            'overrides' => [['permission_id' => $notHeld->id, 'override_type' => 'granted']],
        ])->assertStatus(403);

        $this->actingAs($it)->postJson("/api/v1/users/{$target->id}/permissions", [
            'overrides' => [['permission_id' => $this->perm('audit.view')->id, 'override_type' => 'granted']],
        ])->assertOk();

        $admin = $this->user('super_admin');
        $this->actingAs($it)->postJson("/api/v1/users/{$admin->id}/permissions", ['overrides' => []])->assertStatus(403);
        $this->actingAs($it)->getJson("/api/v1/users/{$admin->id}/permissions")->assertStatus(403);
    }

    public function test_branch_user_cannot_read_or_set_overrides_of_another_branch(): void
    {
        $branches = Branch::orderBy('id')->take(2)->get();
        $role = Role::create(['name' => 'tmp_branch_perm', 'display_name' => 'تجربة', 'scope_type' => 'BRANCH_SCOPE']);
        $role->permissions()->sync([$this->perm('MANAGE_USER_PERMISSIONS')->id]);
        $actor = User::factory()->create(['role_id' => $role->id, 'branch_id' => $branches[0]->id]);
        $target = User::factory()->create(['role_id' => $role->id, 'branch_id' => $branches[1]->id]);

        $this->actingAs($actor)->getJson("/api/v1/users/{$target->id}/permissions")->assertStatus(403);
        $this->actingAs($actor)->postJson("/api/v1/users/{$target->id}/permissions", ['overrides' => []])->assertStatus(403);
    }

    public function test_editing_user_with_inactive_position_still_works(): void
    {
        $admin = $this->user('super_admin');
        $target = $this->user('hq_media_office');
        $position = JobPosition::create(['code' => 'TMP-INACTIVE', 'title' => 'مسمى', 'is_active' => true]);
        EmployeePlacement::create([
            'user_id' => $target->id, 'job_position_id' => $position->id, 'start_date' => now(),
            'is_current' => true, 'status' => 'active',
        ]);
        $position->update(['is_active' => false]);

        $this->actingAs($admin)->putJson("/api/v1/users/{$target->id}", [
            'name' => 'اسم جديد', 'email' => $target->email, 'role_id' => $target->role_id,
            'job_position_id' => $position->id, 'is_active' => true,
        ])->assertOk();

        $other = JobPosition::create(['code' => 'TMP-OFF2', 'title' => 'آخر', 'is_active' => false]);
        $this->actingAs($admin)->putJson("/api/v1/users/{$target->id}", [
            'name' => 'اسم جديد', 'email' => $target->email, 'role_id' => $target->role_id,
            'job_position_id' => $other->id, 'is_active' => true,
        ])->assertStatus(422);
    }

    public function test_update_blocks_self_deactivation_and_losing_last_super_admin(): void
    {
        $admin = $this->user('super_admin');
        $this->actingAs($admin)->putJson("/api/v1/users/{$admin->id}", [
            'name' => $admin->name, 'email' => $admin->email, 'role_id' => $admin->role_id, 'is_active' => false,
        ])->assertStatus(422);

        User::where('id', '!=', $admin->id)->whereHas('role', fn ($q) => $q->where('name', 'super_admin'))
            ->update(['is_active' => false]);
        $media = Role::where('name', 'hq_media_office')->first();
        $this->actingAs($admin)->putJson("/api/v1/users/{$admin->id}", [
            'name' => $admin->name, 'email' => $admin->email, 'role_id' => $media->id, 'is_active' => true,
        ])->assertStatus(422);
        $this->assertSame('super_admin', $admin->fresh()->role->name);
    }

    public function test_password_via_update_forces_change_and_ends_sessions_and_toggle_ends_sessions(): void
    {
        $admin = $this->user('super_admin');
        $target = $this->user('hq_media_office');
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            'id' => 's1', 'user_id' => $target->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit', 'payload' => '', 'last_activity' => time(),
        ]);

        $this->actingAs($admin)->putJson("/api/v1/users/{$target->id}", [
            'name' => $target->name, 'email' => $target->email, 'role_id' => $target->role_id,
            'is_active' => true, 'password' => 'Str0ng#Pass1',
        ])->assertOk();
        $target->refresh();
        $this->assertTrue(Hash::check('Str0ng#Pass1', $target->password));
        $this->assertTrue((bool) $target->must_change_password);
        $this->assertDatabaseMissing('sessions', ['id' => 's1']);

        DB::table('sessions')->insert([
            'id' => 's2', 'user_id' => $target->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit', 'payload' => '', 'last_activity' => time(),
        ]);
        $this->actingAs($admin)->postJson("/api/v1/users/{$target->id}/toggle-status")->assertOk();
        $this->assertDatabaseMissing('sessions', ['id' => 's2']);
    }

    public function test_audit_lists_are_paged_and_branch_scoped(): void
    {
        $admin = $this->user('super_admin');
        for ($i = 0; $i < 55; $i++) {
            SystemAuditTrail::create(['event_type' => 'T', 'description' => "d{$i}", 'ip_address' => '1.1.1.1', 'payload' => []]);
        }
        $r = $this->actingAs($admin)->getJson('/api/v1/audit/system-trails')->assertOk();
        $this->assertCount(50, $r->json('trails'));
        $this->assertGreaterThanOrEqual(2, $r->json('meta.last_page'));
        $this->assertCount($r->json('meta.total') - 50, $this->actingAs($admin)->getJson('/api/v1/audit/system-trails?page=2')->json('trails'));

        $branches = Branch::orderBy('id')->take(2)->get();
        SystemAuditTrail::create(['event_type' => 'B1', 'description' => 'mine', 'ip_address' => '1.1.1.1', 'payload' => [], 'branch_id' => $branches[0]->id]);
        SystemAuditTrail::create(['event_type' => 'B2', 'description' => 'theirs', 'ip_address' => '1.1.1.1', 'payload' => [], 'branch_id' => $branches[1]->id]);
        $role = Role::create(['name' => 'tmp_branch_audit', 'display_name' => 'تجربة', 'scope_type' => 'BRANCH_SCOPE']);
        $role->permissions()->sync([$this->perm('audit.view')->id]);
        $manager = User::factory()->create(['role_id' => $role->id, 'branch_id' => $branches[0]->id]);
        $types = collect($this->actingAs($manager)->getJson('/api/v1/audit/system-trails')->assertOk()->json('trails'))->pluck('event_type');
        $this->assertTrue($types->contains('B1'));
        $this->assertFalse($types->contains('B2'));
        $this->assertFalse($types->contains('T'));
    }

    public function test_live_alert_title_uses_description(): void
    {
        $admin = $this->user('super_admin');
        SystemAuditTrail::create(['event_type' => 'X', 'description' => 'وصف الإجراء', 'ip_address' => '1.1.1.1', 'payload' => []]);
        $alerts = $this->actingAs($admin)->getJson('/api/v1/audit/live-notifications')->assertOk()->json('alerts');
        $this->assertTrue(collect($alerts)->pluck('title')->contains('وصف الإجراء'));
    }
}
