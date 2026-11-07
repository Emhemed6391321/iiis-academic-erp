<?php

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 003: academic structure and rules permissions (contracts/permissions.md, INTEGRATION 3.2).
 *  - 9 new permissions (module academic), granted to super_admin in this same migration (Constitution III).
 *  - creates ONLY the role hq_documents_unit_head (+ its job position). The director role
 *    hq_studies_exams_office_director is created by feature 002 (2026_11_12_000003); here it is only attached to.
 *  - insert-only: no role is renamed, no existing grant is removed, rollbacks never delete anything.
 *  - idempotent: every insert is preceded by an existence check, so a second run changes nothing.
 */
return new class extends Migration
{
    private const DIRECTOR_ROLE = 'hq_studies_exams_office_director';
    private const DOCUMENTS_ROLE = 'hq_documents_unit_head';

    private const PERMISSIONS = [
        ['academic_years.manage', 'إدارة الأعوام الدراسية وتسمياتها وتفعيلها وإغلاقها'],
        ['periods.manage', 'ضبط تواريخ الفترات العشر وتمديدها لفرع'],
        ['catalog.manage', 'إدارة الكتالوج والأسماء والشُّعب وربط المقررات'],
        ['rules.view', 'عرض حزم القواعد والمعاينة والمقارنة'],
        ['rules.edit', 'تحرير مسودات القواعد وإنشاء الإصدارات'],
        ['rules.publish', 'نشر وسحب إصدارات القواعد'],
        ['rules.impact_preview', 'معاينة أثر إصدار جديد على النتائج المخزنة'],
        ['branch_exam_codes.manage', 'تعيين الرموز الامتحانية للفروع'],
        ['enrollments.view', 'عرض سجلات القيد السنوي (ضمن نطاق الفرع)'],
    ];

    /** Role => permission codes granted to it (super_admin and the director receive every new code). */
    private const MATRIX = [
        'hq_exams_director' => ['rules.view', 'rules.edit', 'enrollments.view'],
        'branch_manager' => ['rules.view', 'enrollments.view'],
        'branch_exams_officer' => ['rules.view', 'enrollments.view'],
        'hq_student_affairs' => ['enrollments.view'],
        self::DOCUMENTS_ROLE => ['enrollments.view', 'reports.print_official'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('role_permissions')) {
            return;
        }

        $now = now();
        $codes = array_column(self::PERMISSIONS, 0);
        foreach (self::PERMISSIONS as [$code, $display]) {
            if (! DB::table('permissions')->where('code', $code)->exists()) {
                DB::table('permissions')->insert([
                    'code' => $code, 'module' => 'academic', 'display_name' => $display,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        $permissionIds = DB::table('permissions')->whereIn('code', $codes)->pluck('id', 'code')->all();

        $documentsRoleId = $this->ensureDocumentsRole($now);
        $directorRoleId = $this->directorRoleId();

        $superId = DB::table('roles')->where('name', 'super_admin')->value('id');
        if ($superId !== null) {
            foreach ($permissionIds as $permissionId) {
                $this->grant((int) $superId, (int) $permissionId);
            }
        }
        foreach ($permissionIds as $permissionId) {
            $this->grant($directorRoleId, (int) $permissionId);
        }

        $roleIds = DB::table('roles')->whereIn('name', array_keys(self::MATRIX))->pluck('id', 'name')->all();
        $roleIds[self::DOCUMENTS_ROLE] = $documentsRoleId;
        foreach (self::MATRIX as $roleName => $permissionCodes) {
            if (! isset($roleIds[$roleName])) {
                continue;
            }
            foreach ($permissionCodes as $code) {
                $permissionId = $permissionIds[$code] ?? DB::table('permissions')->where('code', $code)->value('id');
                if ($permissionId !== null) {
                    $this->grant((int) $roleIds[$roleName], (int) $permissionId);
                }
            }
        }
    }

    public function down(): void
    {
        // Permissions, roles and grants are never removed by a rollback (audit trail and assignments depend on them).
    }

    private function directorRoleId(): int
    {
        $id = DB::table('roles')->where('name', self::DIRECTOR_ROLE)->value('id');
        if ($id === null) {
            throw new ModelNotFoundException('الدور ' . self::DIRECTOR_ROLE . ' ينشئه ترحيل الميزة 002 ولم يُعثر عليه.');
        }

        return (int) $id;
    }

    private function ensureDocumentsRole($now): int
    {
        $existing = DB::table('roles')->where('name', self::DOCUMENTS_ROLE)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        $description = 'الإشراف على الوثائق والشهادات الرسمية المركزية وإعادة طباعتها';
        DB::table('roles')->insert([
            'name' => self::DOCUMENTS_ROLE,
            'display_name' => 'رئيس وحدة الوثائق',
            'scope_type' => 'GLOBAL_SCOPE',
            'description' => $description,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $roleId = (int) DB::table('roles')->where('name', self::DOCUMENTS_ROLE)->value('id');

        if (Schema::hasTable('job_positions') && Schema::hasColumn('job_positions', 'role_id')
            && ! DB::table('job_positions')->where('role_id', $roleId)->exists()) {
            $code = 'ROLE_HQ_DOCUMENTS_UNIT_HEAD';
            if (DB::table('job_positions')->where('code', $code)->exists()) {
                DB::table('job_positions')->where('code', $code)->update(['role_id' => $roleId, 'updated_at' => $now]);
            } else {
                DB::table('job_positions')->insert([
                    'code' => $code, 'role_id' => $roleId, 'title' => 'رئيس وحدة الوثائق',
                    'organizational_unit_id' => null, 'level_order' => 1, 'is_active' => true,
                    'description' => $description, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        return $roleId;
    }

    private function grant(int $roleId, int $permissionId): void
    {
        $exists = DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists();
        if (! $exists) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }
};
