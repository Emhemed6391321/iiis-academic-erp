<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * صلاحيات التسجيل وطلبات الاعتماد (002) + دور مدير مكتب الدراسة والامتحانات.
 *  - 11 صلاحية جديدة بالضبط، وتُسند كلها إلى super_admin في هذا الترحيل نفسه (الدستور III).
 *  - students.approve_branch: لكل دور يملك students.create لحظة الترحيل (تبقى للمسجّل صلاحيته الحالية).
 *  - view_central + 8 صلاحيات بتّ: للأدوار العامة التي تملك students.approve_hq وللدور الجديد.
 *  - decide.age_exception: للمدير العام وحده.
 *  - الدور الجديد يُنشأ هنا فقط (003-008 تُسند له صلاحيات فقط)، ولا يُعاد تسمية أي دور قائم.
 * آمن للتكرار: insertOrIgnore + فحص وجود قبل كل إسناد، ولا يغيّر أي صف قائم.
 */
return new class extends Migration
{
    private const ROLE = 'hq_studies_exams_office_director';

    private const PERMISSIONS = [
        ['students.approve_branch', 'students', 'اعتماد التسجيل وتوليد رقم القيد من الفرع'],
        ['admin_requests.view_central', 'requests', 'عرض قائمة طلبات الاعتماد المركزي'],
        ['admin_requests.decide.age_exception', 'requests', 'البت في طلب السن الاستثنائي'],
        ['admin_requests.decide.grade_level', 'requests', 'البت في طلب التسجيل في الصف الثاني أو الثالث'],
        ['admin_requests.decide.late_registration', 'requests', 'البت في طلب التسجيل المتأخر'],
        ['admin_requests.decide.non_libyan', 'requests', 'البت في طلب تسجيل طالب غير ليبي'],
        ['admin_requests.decide.core_data_change', 'requests', 'البت في طلب تعديل البيانات الأساسية'],
        ['admin_requests.decide.enrollment_type_change', 'requests', 'البت في تغيير صفة القيد (نظامي/انتساب)'],
        ['admin_requests.decide.enrollment_status_change', 'requests', 'البت في تغيير حالة القيد (إيقاف/تجديد)'],
        ['admin_requests.decide.transfer', 'requests', 'البت في نقل طالب بين المعاهد'],
        ['admin_requests.decide.exceptional_year', 'requests', 'البت في طلب السنة الاستثنائية'],
    ];

    /** The eight type-decider permissions granted together with view_central. */
    private const DECIDERS = [
        'admin_requests.decide.grade_level', 'admin_requests.decide.late_registration', 'admin_requests.decide.non_libyan',
        'admin_requests.decide.core_data_change', 'admin_requests.decide.enrollment_type_change',
        'admin_requests.decide.enrollment_status_change', 'admin_requests.decide.transfer', 'admin_requests.decide.exceptional_year',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('role_permissions')) {
            return;
        }

        $now = now();

        foreach (self::PERMISSIONS as [$code, $module, $display]) {
            DB::table('permissions')->insertOrIgnore([
                'code' => $code, 'module' => $module, 'display_name' => $display,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $permId = DB::table('permissions')->whereIn('code', array_column(self::PERMISSIONS, 0))->pluck('id', 'code')->all();

        $directorId = $this->ensureDirectorRole($now);

        // 1. super_admin receives every new permission in this same migration.
        $superId = DB::table('roles')->where('name', 'super_admin')->value('id');
        if ($superId) {
            foreach ($permId as $pid) {
                $this->grant((int) $superId, (int) $pid);
            }
        }

        // 2. students.approve_branch -> every role holding students.create right now.
        $createId = DB::table('permissions')->where('code', 'students.create')->value('id');
        if ($createId) {
            $creators = DB::table('role_permissions')->where('permission_id', $createId)->pluck('role_id')->all();
            foreach ($creators as $rid) {
                $this->grant((int) $rid, (int) $permId['students.approve_branch']);
            }
        }

        // 3. view_central + the eight deciders -> GLOBAL roles holding students.approve_hq, and the new director role.
        $approveHqId = DB::table('permissions')->where('code', 'students.approve_hq')->value('id');
        $central = [];
        if ($approveHqId) {
            $central = DB::table('role_permissions')
                ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
                ->where('role_permissions.permission_id', $approveHqId)
                ->where('roles.scope_type', 'GLOBAL_SCOPE')
                ->pluck('roles.id')->all();
        }
        $central[] = $directorId;
        foreach (array_unique($central) as $rid) {
            $this->grant((int) $rid, (int) $permId['admin_requests.view_central']);
            foreach (self::DECIDERS as $code) {
                $this->grant((int) $rid, (int) $permId[$code]);
            }
        }
        // decide.age_exception stays with super_admin only (granted in step 1).
    }

    private function ensureDirectorRole($now): int
    {
        $role = DB::table('roles')->where('name', self::ROLE)->first();
        if (! $role) {
            DB::table('roles')->insert([
                'name' => self::ROLE,
                'display_name' => 'مدير مكتب الدراسة والامتحانات',
                'scope_type' => 'GLOBAL_SCOPE',
                'description' => 'الإشراف المركزي على الدراسة والامتحانات واعتماد الطلبات الاستثنائية للتسجيل',
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $role = DB::table('roles')->where('name', self::ROLE)->first();
        }

        if (Schema::hasTable('job_positions') && Schema::hasColumn('job_positions', 'role_id')
            && ! DB::table('job_positions')->where('role_id', $role->id)->exists()) {
            $code = 'ROLE_HQ_STUDIES_EXAMS_OFFICE_DIRECTOR';
            $existing = DB::table('job_positions')->where('code', $code)->first();
            if ($existing) {
                DB::table('job_positions')->where('id', $existing->id)->update(['role_id' => $role->id, 'updated_at' => $now]);
            } else {
                DB::table('job_positions')->insert([
                    'code' => $code,
                    'role_id' => $role->id,
                    'title' => $role->display_name,
                    'organizational_unit_id' => null,
                    'level_order' => 1,
                    'is_active' => true,
                    'description' => $role->description,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        return (int) $role->id;
    }

    private function grant(int $roleId, int $permissionId): void
    {
        $exists = DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists();
        if (! $exists) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }

    public function down(): void
    {
        // Permissions and roles are never removed by a rollback (audit trail and assignments depend on them).
    }
};
