<?php

namespace Tests\Feature\Safety;

use App\Support\Modules\TestGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\AcademicTestCase;

class StudiesTestGateTest extends AcademicTestCase
{
    private const PASSWORD = 'correct-horse-battery';

    private ?\App\Models\User $admin = null;

    /** superAdmin() builds a new user on every call; the gate is per user, so a test needs one stable account. */
    private function admin(): \App\Models\User
    {
        return $this->admin ??= $this->superAdmin();
    }

    private function closeGate(string $password = self::PASSWORD): void
    {
        config(['test_gate.enabled' => true, 'test_gate.password_hash' => $password === '' ? '' : password_hash($password, PASSWORD_BCRYPT)]);
        RateLimiter::clear('studies-test-gate:' . $this->admin()->id . ':127.0.0.1');
    }

    private function unlock(string $password = self::PASSWORD)
    {
        return $this->actingAs($this->admin(), 'web')->post('/studies-test-access', ['password' => $password]);
    }

    private function years()
    {
        return $this->actingAs($this->admin(), 'web')->getJson('/api/v1/academic/years');
    }

    public function test_with_the_gate_off_the_screens_answer_and_the_page_does_not_exist(): void
    {
        config(['test_gate.enabled' => false]);

        $this->years()->assertOk();
        $this->actingAs($this->admin(), 'web')->get('/studies-test-access')->assertNotFound();
    }

    public function test_a_locked_session_gets_423_even_as_super_admin(): void
    {
        $this->closeGate();

        $this->years()->assertStatus(423)->assertJsonPath('code', 'MODULE_CLOSED');
    }

    public function test_the_wrong_password_keeps_it_closed(): void
    {
        $this->closeGate();

        $this->unlock('wrong-password-here')->assertSessionHasErrors('password');
        $this->years()->assertStatus(423);
    }

    public function test_the_right_password_opens_it_for_this_session_and_is_audited(): void
    {
        $this->closeGate();
        $before = DB::table('system_audit_trails')->count();

        $this->unlock()->assertRedirect('/?section=studies_hub');

        $this->years()->assertOk();
        $this->assertSame($before + 1, DB::table('system_audit_trails')->count());
    }

    public function test_an_unset_password_can_never_unlock(): void
    {
        $this->closeGate('');

        $this->unlock('')->assertSessionHasErrors('password');
        $this->years()->assertStatus(423);
    }

    public function test_the_unlock_belongs_to_the_user_who_entered_the_password(): void
    {
        $this->closeGate();
        $this->unlock()->assertRedirect('/?section=studies_hub');
        $this->years()->assertOk();

        $this->actingAs($this->superAdmin(), 'web')->getJson('/api/v1/academic/years')->assertStatus(423);
    }

    public function test_the_unlock_expires(): void
    {
        $this->closeGate();
        config(['test_gate.ttl_hours' => 8]);

        $this->withSession([TestGate::SESSION_KEY => ['user_id' => $this->admin()->id, 'at' => time() - 8 * 3600 - 1]]);
        $this->years()->assertStatus(423);
    }

    public function test_repeated_wrong_passwords_block_even_the_right_one(): void
    {
        $this->closeGate();
        for ($i = 0; $i < 5; $i++) {
            $this->unlock('wrong-password-here');
        }

        $this->unlock()->assertSessionHasErrors('password');
        $this->years()->assertStatus(423);
    }

    public function test_ending_the_test_closes_it_again(): void
    {
        $this->closeGate();
        $this->unlock();

        $this->actingAs($this->admin(), 'web')->post('/studies-test-access/end')->assertRedirect('/');
        $this->years()->assertStatus(423);
    }

    public function test_a_closed_module_opens_only_for_the_session_that_unlocked(): void
    {
        $this->closeGate();
        // 2.18.5: the general manager always sees a closed module, so the proof runs with a holder of studies.access who is not the general manager
        $user = $this->userWithRole('hq_exams_director');
        DB::table('role_permissions')->insert(['role_id' => $user->role_id, 'permission_id' => (int) DB::table('permissions')->where('code', TestGate::ACCESS_PERMISSION)->value('id')]);
        $this->actingAs($user, 'web')->get('/marks/sheets')->assertStatus(423);

        $this->actingAs($user, 'web')->post('/studies-test-access', ['password' => self::PASSWORD])->assertRedirect('/?section=studies_hub');

        $this->actingAs($user->fresh(), 'web')->get('/marks/sheets')->assertOk();
        $this->assertFalse(\App\Support\Modules\FeatureSwitch::state()['marks_entry']);
        $this->actingAs($this->userWithRole('hq_exams_director'), 'web')->get('/marks/sheets')->assertStatus(423);
        // 2.18.5: the general manager sees a closed module to prepare it
        $this->actingAs($this->superAdmin(), 'web')->get('/marks/sheets')->assertOk();
    }

    /** Owner request 2026-11-27: the department is one row of the permission matrix; only a holder may type the password. */
    public function test_only_a_role_holding_the_department_permission_may_type_the_password(): void
    {
        $this->closeGate();
        $officer = $this->userWithRole('branch_exams_officer', $this->branchA);
        $roleId = (int) $officer->role_id;
        $permissionId = (int) DB::table('permissions')->where('code', TestGate::ACCESS_PERMISSION)->value('id');
        $this->assertGreaterThan(0, $permissionId, 'the migration adds the matrix row');
        $this->assertFalse(DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists(), 'granted to the general manager only');

        $this->actingAs($officer, 'web')->get('/studies-test-access')->assertForbidden();
        $this->actingAs($officer, 'web')->post('/studies-test-access', ['password' => self::PASSWORD])->assertForbidden();
        $this->actingAs($officer, 'web')->get('/')->assertOk()->assertSee('var mayEnter = false', false)->assertDontSee('data-studies-hub-locked', false);

        // the general manager ticks the role in the matrix
        $this->actingAs($this->admin(), 'web')->postJson('/api/v1/permissions/toggle', ['role_id' => $roleId, 'permission_id' => $permissionId, 'enabled' => true])->assertOk();
        $officer = $officer->fresh();
        $this->actingAs($officer, 'web')->get('/')->assertOk()->assertSee('var mayEnter = true', false)->assertSee('data-studies-hub-locked', false);
        $this->actingAs($officer, 'web')->get('/marks/sheets')->assertStatus(423);
        $this->actingAs($officer, 'web')->post('/studies-test-access', ['password' => self::PASSWORD])->assertRedirect('/?section=studies_hub');
        $this->actingAs($officer, 'web')->get('/marks/sheets')->assertOk();

        // unticking it closes the open session at once
        $this->actingAs($this->admin(), 'web')->postJson('/api/v1/permissions/toggle', ['role_id' => $roleId, 'permission_id' => $permissionId, 'enabled' => false])->assertOk();
        $this->actingAs($officer->fresh(), 'web')->get('/marks/sheets')->assertStatus(423);
    }

    public function test_opening_a_module_while_unlocked_audits_its_stored_state(): void
    {
        $this->closeGate();
        $this->unlock()->assertRedirect('/?section=studies_hub');

        $this->actingAs($this->admin(), 'web')->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => true, 'reason' => 'بعد القبول'])->assertOk();

        $row = DB::table('system_audit_trails')->orderByDesc('id')->first();
        $this->assertStringContainsString('"open":false', stripslashes((string) json_encode($row)));
    }

    public function test_the_department_page_says_how_to_unlock_until_it_is_unlocked(): void
    {
        $this->closeGate();

        $this->actingAs($this->admin(), 'web')->get('/')->assertSee('data-studies-hub-locked', false);
        $this->unlock();
        $this->actingAs($this->admin(), 'web')->get('/')->assertDontSee('data-studies-hub-locked', false);
    }

    public function test_the_sidebar_group_appears_only_after_unlocking(): void
    {
        $this->closeGate();

        $this->actingAs($this->admin(), 'web')->get('/')->assertDontSee('data-ac-sidebar-group', false);
        $this->unlock();
        $this->actingAs($this->admin(), 'web')->get('/')->assertSee('data-ac-sidebar-group', false);
    }

    public function test_the_matrix_row_says_it_no_longer_works_once_the_password_is_lifted(): void
    {
        DB::table('permissions')->where('code', 'studies.access')->update(['display_name' => 'دخول قسم الدراسة والامتحانات (بكلمة السر)']);
        $migration = require database_path('migrations/2027_02_28_000001_rename_studies_access_after_gate_lift.php');
        $migration->up();
        $migration->up();

        $this->assertSame('دخول قسم الدراسة بكلمة السر (لا يعمل بعد إلغاء كلمة السر)', DB::table('permissions')->where('code', 'studies.access')->value('display_name'));
    }
}
