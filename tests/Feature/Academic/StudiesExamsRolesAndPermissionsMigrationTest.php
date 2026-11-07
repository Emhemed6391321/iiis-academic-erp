<?php

namespace Tests\Feature\Academic;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;

/** T008 / contracts/permissions.md: 9 academic permissions, matrix, insert-only, idempotent (Constitution III, risk R-10). */
class StudiesExamsRolesAndPermissionsMigrationTest extends AcademicTestCase
{
    private const MIGRATION = '2026_11_20_000013_add_studies_exams_roles_and_permissions';

    private const NEW_PERMISSIONS = [
        'academic_years.manage', 'periods.manage', 'catalog.manage', 'rules.view', 'rules.edit', 'rules.publish',
        'rules.impact_preview', 'branch_exam_codes.manage', 'enrollments.view',
    ];

    private const MATRIX = [
        'hq_studies_exams_office_director' => self::NEW_PERMISSIONS,
        'hq_exams_director' => ['rules.view', 'rules.edit', 'enrollments.view'],
        'branch_manager' => ['rules.view', 'enrollments.view'],
        'branch_exams_officer' => ['rules.view', 'enrollments.view'],
        'hq_documents_unit_head' => ['enrollments.view', 'reports.print_official'],
        'hq_student_affairs' => ['enrollments.view'],
        'hq_it_office' => [],
    ];

    public function test_nine_permissions_exist_in_the_academic_module(): void
    {
        foreach (self::NEW_PERMISSIONS as $code) {
            $permission = Permission::where('code', $code)->first();
            $this->assertNotNull($permission, "permission {$code} exists");
            $this->assertSame('academic', $permission->module, $code);
        }
    }

    public function test_super_admin_holds_every_permission_of_this_migration(): void
    {
        $super = Role::where('name', 'super_admin')->firstOrFail();

        foreach (self::NEW_PERMISSIONS as $code) {
            $this->assertTrue($super->permissions()->where('code', $code)->exists(), "super_admin holds {$code}");
        }
    }

    public function test_documents_head_role_is_created_with_its_job_position(): void
    {
        $role = Role::where('name', 'hq_documents_unit_head')->first();

        $this->assertNotNull($role);
        $this->assertSame('GLOBAL_SCOPE', $role->scope_type);
        $this->assertTrue(DB::table('job_positions')->where('code', 'ROLE_HQ_DOCUMENTS_UNIT_HEAD')->where('role_id', $role->id)->exists());
    }

    public function test_director_role_from_002_is_only_attached_to_and_never_created(): void
    {
        $this->assertSame(1, Role::where('name', 'hq_studies_exams_office_director')->count());
        $source = (string) file_get_contents(database_path('migrations/' . self::MIGRATION . '.php'));
        $this->assertStringContainsString("ModelNotFoundException", $source, 'a missing director role fails loudly');
        $this->assertSame(1, substr_count($source, "DB::table('roles')->insert("), 'only the documents head role is inserted');
    }

    public function test_matrix_matches_the_contract(): void
    {
        foreach (self::MATRIX as $roleName => $expected) {
            $role = Role::where('name', $roleName)->firstOrFail();
            $actual = $role->permissions()->whereIn('code', self::NEW_PERMISSIONS)->pluck('code')->sort()->values()->all();
            $want = collect($expected)->intersect(self::NEW_PERMISSIONS)->sort()->values()->all();

            $this->assertSame($want, $actual, $roleName);
        }
        $documents = Role::where('name', 'hq_documents_unit_head')->firstOrFail();
        $this->assertTrue($documents->permissions()->where('code', 'reports.print_official')->exists(), 'documents head keeps the printing right');
    }

    public function test_existing_role_permissions_are_unchanged_and_no_role_is_renamed(): void
    {
        $before = self::nonAcademicGrants();
        $roleNames = Role::orderBy('id')->pluck('name')->all();

        (require database_path('migrations/' . self::MIGRATION . '.php'))->up();

        $this->assertSame($before, self::nonAcademicGrants(), 'pre-existing grants are not touched');
        $this->assertSame($roleNames, Role::orderBy('id')->pluck('name')->all(), 'no role name changed');
    }

    public function test_second_run_changes_nothing(): void
    {
        $migration = require database_path('migrations/' . self::MIGRATION . '.php');
        $migration->up();
        $counts = [DB::table('role_permissions')->count(), DB::table('permissions')->count(), DB::table('roles')->count()];

        $migration->up();

        $this->assertSame($counts, [DB::table('role_permissions')->count(), DB::table('permissions')->count(), DB::table('roles')->count()]);
    }

    public function test_missing_director_role_fails_the_migration(): void
    {
        DB::table('role_permissions')->where('role_id', Role::where('name', 'hq_studies_exams_office_director')->value('id'))->delete();
        DB::table('users')->where('role_id', Role::where('name', 'hq_studies_exams_office_director')->value('id'))->update(['role_id' => null]);
        DB::table('roles')->where('name', 'hq_studies_exams_office_director')->delete();

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        (require database_path('migrations/' . self::MIGRATION . '.php'))->up();
    }

    /** @return array<string, string[]> role name => non-academic permission codes (sorted) */
    private static function nonAcademicGrants(): array
    {
        $rows = DB::table('role_permissions')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->whereNotIn('permissions.code', self::NEW_PERMISSIONS)
            ->select('roles.name as role', 'permissions.code as code')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[$row->role][] = $row->code;
        }
        foreach ($out as $role => $codes) {
            sort($out[$role]);
        }
        ksort($out);

        return $out;
    }
}
