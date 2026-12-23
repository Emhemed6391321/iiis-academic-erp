<?php

namespace Tests\Feature\Safety;

use App\Models\Role;
use App\Models\SystemAuditTrail;
use App\Models\User;
use Database\Seeders\AcademicSystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner decision 2026-12-24: the studies and exams office works with one role, hq_studies_exams_office_director. */
class ExamsOfficeRoleAdoptionTest extends TestCase
{
    use RefreshDatabase;

    private function migrate(): void
    {
        (require database_path('migrations/2027_04_07_000001_adopt_studies_exams_office_director_role.php'))->up();
    }

    public function test_the_office_moves_to_the_new_role_and_keeps_its_working_screens(): void
    {
        $this->seed(AcademicSystemSeeder::class);
        User::query()->update(['must_change_password' => false]);
        $office = User::where('email', 'exams.hq@iiis.sch.ly')->firstOrFail();
        $former = $office->role->permissions->pluck('code');
        $others = User::whereKeyNot($office->id)->orderBy('id')->pluck('role_id', 'id')->all();
        $oldRights = DB::table('role_permissions')->where('role_id', $office->role_id)->count();
        $personal = DB::table('permissions')->where('code', 'users.view')->value('id');
        DB::table('user_permissions')->insert(['user_id' => $office->id, 'permission_id' => $personal, 'is_granted' => true]);

        $this->migrate();
        $this->migrate(); // a second run changes nothing

        $office = User::findOrFail($office->id);
        $this->assertSame('hq_studies_exams_office_director', $office->role->name);
        $base = ['branches.view', 'windows.view', 'windows.manage', 'students.view', 'attendance.view', 'attendance.reports', 'grades.view', 'grades.approve_hq', 'grades.lock_archive', 'curriculum.view', 'audit.view', 'reports.print_official'];
        $this->assertSame([], $former->intersect($base)->reject(fn ($code) => $office->hasPermission($code))->values()->all());
        foreach (['academic_years.manage', 'periods.manage', 'rules.publish', 'students.transfer', 'users.view'] as $code) {
            $this->assertTrue($office->hasPermission($code), $code);
        }
        foreach (['users.manage', 'MANAGE_ROLES', 'permissions.manage', 'backups.manage', 'students.delete', 'admin_settings.manage'] as $code) {
            $this->assertFalse($office->role->permissions->contains('code', $code), "the office role must not hold {$code}");
        }

        $this->assertSame($others, User::whereKeyNot($office->id)->orderBy('id')->pluck('role_id', 'id')->all());
        $this->assertSame($oldRights, DB::table('role_permissions')->where('role_id', Role::where('name', 'hq_exams_director')->value('id'))->count());
        $entry = SystemAuditTrail::where('event_type', 'USER_ROLE_CHANGED')->get();
        $this->assertCount(1, $entry);
        $this->assertSame([$office->id], $entry[0]->payload['user_ids']);

        $this->actingAs($office)->getJson('/api/v1/students')->assertOk();
        $html = $this->actingAs($office)->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString("settingsTab = 'years'; loadSettingsData();", $html);
        $this->assertStringNotContainsString("settingsTab = 'windows'; loadOperationalWindows();", $html);
    }
}
