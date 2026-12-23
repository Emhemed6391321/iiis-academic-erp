<?php

use App\Models\SystemAuditTrail;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner decision 2026-12-24: hq_studies_exams_office_director is the one role of the studies and exams office.
 * It was built for the new modules only, so it first receives the working rights the old role hq_exams_director was defined with
 * (AcademicSystemSeeder); without them the office would lose the students, attendance and curriculum screens.
 * The holders of the old role then move to it. The old role, its rights and the personal rights of each user are left as they are.
 */
return new class extends Migration
{
    private const GRANTS = [
        'branches.view', 'windows.view', 'windows.manage', 'students.view', 'attendance.view', 'attendance.reports',
        'grades.view', 'grades.approve_hq', 'grades.lock_archive', 'curriculum.view', 'audit.view', 'reports.print_official',
        'students.transfer', // owner, 2026-12-24: the office reviews transfers between branches
    ];

    public function up(): void
    {
        $new = DB::table('roles')->where('name', 'hq_studies_exams_office_director')->value('id');
        if ($new === null) {
            return;
        }

        foreach (DB::table('permissions')->whereIn('code', self::GRANTS)->pluck('id') as $permissionId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $new, 'permission_id' => $permissionId]);
        }

        $old = DB::table('roles')->where('name', 'hq_exams_director')->value('id');
        $userIds = $old === null ? [] : DB::table('users')->where('role_id', $old)->pluck('id')->all();
        if ($userIds === []) {
            return;
        }
        DB::table('users')->whereIn('id', $userIds)->update(['role_id' => $new, 'updated_at' => now()]);
        SystemAuditTrail::log('USER_ROLE_CHANGED', 'اعتماد دور مدير مكتب الدراسة والامتحانات ونقل أصحاب الدور القديم إليه', ['user_ids' => $userIds, 'from_role_id' => $old, 'to_role_id' => $new]);
    }

    public function down(): void
    {
        // Rights are never removed by a rollback; the audit entry names the moved users and their former role.
    }
};
