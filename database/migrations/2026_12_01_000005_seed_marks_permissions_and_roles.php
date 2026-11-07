<?php

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 004: the 11 marks.* permissions (INTEGRATION 3.2), granted to super_admin in this same migration
 * (Constitution III) and attached to the default roles.
 *  - the director role hq_studies_exams_office_director is created by feature 002; it is REQUIRED here (a missing role
 *    means 002 was not released: deploy gate G3) and is checked before anything is written;
 *  - the other roles are optional: a missing one is skipped with a log line;
 *  - hq_it_office never receives a write permission (separation of duties);
 *  - insert-only and idempotent: no role is renamed, no grant is removed, a rollback removes nothing.
 */
return new class extends Migration
{
    private const DIRECTOR_ROLE = 'hq_studies_exams_office_director';

    private const PERMISSIONS = [
        ['marks.view', 'عرض كشوف الدرجات'],
        ['marks.enter', 'رصد الدرجات الخام في كشوف الفرع'],
        ['marks.enter_diploma', 'رصد درجات الدبلوم مركزياً'],
        ['marks.approve_branch', 'اعتماد كشف الدرجات على مستوى الفرع'],
        ['marks.approve_central', 'الاعتماد المركزي لكشوف الدرجات أو إعادتها'],
        ['marks.unlock_request', 'طلب فك اعتماد درجة واحدة'],
        ['marks.unlock_decide', 'البت في طلبات فك اعتماد الدرجات'],
        ['marks.seats_branch', 'توليد أرقام الجلوس للفرع'],
        ['marks.seats_central', 'إدارة أرقام الجلوس المركزية للدبلوم'],
        ['marks.confidential_manage', 'إدارة الأرقام السرية'],
        ['marks.audit_view', 'عرض سجل تدقيق الدرجات'],
    ];

    /** Role => permission codes. super_admin receives every code and is handled separately. */
    private const MATRIX = [
        self::DIRECTOR_ROLE => [
            'marks.approve_central', 'marks.unlock_decide', 'marks.seats_branch', 'marks.seats_central',
            'marks.confidential_manage', 'marks.audit_view', 'marks.view', 'marks.approve_branch', 'marks.enter_diploma',
        ],
        'branch_manager' => ['marks.view', 'marks.enter', 'marks.approve_branch', 'marks.unlock_request', 'marks.seats_branch'],
        'branch_exams_officer' => ['marks.view', 'marks.enter', 'marks.approve_branch', 'marks.unlock_request', 'marks.seats_branch'],
        'hq_exams_director' => ['marks.approve_central', 'marks.enter_diploma', 'marks.view'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('role_permissions')) {
            return;
        }

        // Gate G3 first: nothing is written when the director role is missing.
        $directorId = DB::table('roles')->where('name', self::DIRECTOR_ROLE)->value('id');
        if ($directorId === null) {
            throw new ModelNotFoundException('الدور ' . self::DIRECTOR_ROLE . ' ينشئه ترحيل الميزة 002 ولم يُعثر عليه (بوابة النشر G3).');
        }

        $now = now();
        foreach (self::PERMISSIONS as [$code, $display]) {
            if (! DB::table('permissions')->where('code', $code)->exists()) {
                DB::table('permissions')->insert([
                    'code' => $code, 'module' => 'marks', 'display_name' => $display,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        $permissionIds = DB::table('permissions')->whereIn('code', array_column(self::PERMISSIONS, 0))->pluck('id', 'code')->all();

        $superId = DB::table('roles')->where('name', 'super_admin')->value('id');
        if ($superId !== null) {
            foreach ($permissionIds as $permissionId) {
                $this->grant((int) $superId, (int) $permissionId);
            }
        }

        foreach (self::MATRIX as $roleName => $codes) {
            $roleId = $roleName === self::DIRECTOR_ROLE ? (int) $directorId : DB::table('roles')->where('name', $roleName)->value('id');
            if ($roleId === null) {
                Log::info("marks permissions: الدور {$roleName} غير موجود فتم تخطيه.");

                continue;
            }
            foreach ($codes as $code) {
                $this->grant((int) $roleId, (int) $permissionIds[$code]);
            }
        }
    }

    public function down(): void
    {
        // Permissions, roles and grants are never removed by a rollback (audit trail and assignments depend on them).
    }

    private function grant(int $roleId, int $permissionId): void
    {
        $exists = DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists();
        if (! $exists) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }
};
