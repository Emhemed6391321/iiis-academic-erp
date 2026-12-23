<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 010: the teachers.* permissions, the two staff roles of the department and the default grants. Insert-only and idempotent:
 * no grant is removed, a role that does not exist is skipped, and a rollback removes nothing.
 */
return new class extends Migration
{
    /** code => Arabic display name */
    private const PERMISSIONS = [
        'teachers.view' => 'عرض ملفات المعلمين',
        'teachers.manage' => 'إضافة المعلمين وتعديل ملفاتهم ومستنداتهم',
        'teachers.archive' => 'إنهاء خدمة المعلم وإعادته',
        'teachers.verify' => 'توثيق ملف المعلم',
        'teachers.notes' => 'ملاحظات المعلمين الإدارية',
        'teachers.timetable.view' => 'عرض جداول الحصص',
        'teachers.timetable.manage' => 'الفصول والإسناد وجداول الحصص والاحتياط',
        'teachers.attendance' => 'حضور المعلمين وتكليف الاحتياط',
        'teachers.transfers.request' => 'طلب نقل المعلمين وقبول المنقولين إلى الفرع',
        'teachers.transfers.decide' => 'البت في نقل المعلمين (الإدارة العامة)',
        'teachers.reports' => 'تقارير المعلمين',
        'teachers.settings' => 'إعدادات قسم شؤون المعلمين',
    ];

    private const BRANCH_CODES = [
        'teachers.view', 'teachers.manage', 'teachers.notes', 'teachers.timetable.view', 'teachers.timetable.manage',
        'teachers.attendance', 'teachers.transfers.request', 'teachers.reports',
    ];

    private const READ_CODES = ['teachers.view', 'teachers.timetable.view', 'teachers.reports'];

    /** name => [display name, scope, description] */
    private const ROLES = [
        'hq_teachers_affairs' => ['رئيس قسم شؤون المعلمين (الإدارة المركزية)', 'GLOBAL_SCOPE', 'ملفات المعلمين ونقلهم وجداولهم وتقاريرهم في كل الفروع'],
        'branch_teachers_affairs' => ['قسم شؤون المعلمين بالفرع', 'BRANCH_SCOPE', 'ملفات معلمي الفرع وجداول الحصص والحضور والاحتياط'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('role_permissions')) {
            return;
        }

        $now = now();
        foreach (self::PERMISSIONS as $code => $display) {
            if (! DB::table('permissions')->where('code', $code)->exists()) {
                DB::table('permissions')->insert(['code' => $code, 'module' => 'teachers', 'display_name' => $display, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach (self::ROLES as $name => [$display, $scope, $description]) {
            $this->ensureRole($name, $display, $scope, $description, $now);
        }

        $ids = DB::table('permissions')->whereIn('code', array_keys(self::PERMISSIONS))->pluck('id', 'code')->all();
        $all = array_keys(self::PERMISSIONS);
        $matrix = [
            'super_admin' => $all,
            'hq_teachers_affairs' => $all,
            'hq_educational_affairs' => $all,
            'hq_educational_guidance' => self::READ_CODES,
            'branches_director' => self::READ_CODES,
            'branch_manager' => self::BRANCH_CODES,
            'branch_teachers_affairs' => self::BRANCH_CODES,
        ];
        foreach ($matrix as $roleName => $codes) {
            $roleId = DB::table('roles')->where('name', $roleName)->value('id');
            if ($roleId === null) {
                continue;
            }
            foreach ($codes as $code) {
                if (! DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $ids[$code])->exists()) {
                    DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $ids[$code]]);
                }
            }
        }
    }

    private function ensureRole(string $name, string $display, string $scope, string $description, $now): void
    {
        if (! DB::table('roles')->where('name', $name)->exists()) {
            DB::table('roles')->insert(['name' => $name, 'display_name' => $display, 'scope_type' => $scope, 'description' => $description, 'created_at' => $now, 'updated_at' => $now]);
        }
        $roleId = DB::table('roles')->where('name', $name)->value('id');
        if (Schema::hasTable('job_positions') && Schema::hasColumn('job_positions', 'role_id')
            && ! DB::table('job_positions')->where('role_id', $roleId)->orWhere('code', 'ROLE_' . strtoupper($name))->exists()) {
            DB::table('job_positions')->insert([
                'code' => 'ROLE_' . strtoupper($name), 'role_id' => $roleId, 'title' => $display, 'organizational_unit_id' => null,
                'level_order' => 1, 'is_active' => true, 'description' => $description, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Permissions, roles and grants are never removed by a rollback.
    }
};
