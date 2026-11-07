<?php

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 005: the 17 results / appeals / enrollment-change / rollover / year-close permissions (INTEGRATION 3.2), granted
 * to super_admin in this same migration (Constitution III) and attached to the default roles; plus the setting rollover_v2.
 *  - the director role hq_studies_exams_office_director is created by feature 002; it is REQUIRED here (a missing role means
 *    002 was not released: deploy gate G3) and is checked before anything is written;
 *  - the other roles are optional: a missing one is skipped with a log line;
 *  - hq_it_office and hq_student_affairs hold none (separation of duties);
 *  - insert-only and idempotent: no role is renamed, no grant is removed, a rollback removes nothing;
 *  - rollover_v2 is seeded ON ('1') only when the row is missing: from deploy day the legacy yearly rollover answers 410
 *    (the guard itself is a later task) and a value edited later is never overwritten.
 */
return new class extends Migration
{
    private const DIRECTOR_ROLE = 'hq_studies_exams_office_director';

    /** code => [module, Arabic display name] */
    private const PERMISSIONS = [
        'results.view' => ['results', 'عرض النتائج'],
        'results.compute' => ['results', 'احتساب النتائج'],
        'results.request_release' => ['results', 'طلب اعتماد النتائج مركزياً (جاهزية الفرع)'],
        'results.approve_release' => ['results', 'الاعتماد المركزي للنتائج'],
        'results.announce' => ['results', 'إعلان النتائج'],
        'appeals.file' => ['appeals', 'تقديم الطعون'],
        'appeals.review' => ['appeals', 'مراجعة الطعون في الفرع'],
        'appeals.decide' => ['appeals', 'البت في الطعون'],
        'enrollment_changes.request' => ['enrollment_changes', 'طلب تغيير في القيد (عام استثنائي، إيقاف، استئناف، سحب ملف، تغيير الصفة)'],
        'enrollment_changes.apply_suspension' => ['enrollment_changes', 'تنفيذ إيقاف القيد في الفرع'],
        'enrollment_changes.decide' => ['enrollment_changes', 'البت في طلبات تغيير القيد'],
        'rollover.plan' => ['rollover', 'تخطيط الترحيل السنوي ومعاينته'],
        'rollover.run' => ['rollover', 'تنفيذ الترحيل السنوي'],
        'rollover.override' => ['rollover', 'تجاوز المنع في الترحيل بقرار مكتوب'],
        'year.close' => ['year', 'إغلاق العام الدراسي وإعادة فتحه'],
        'results.recompute_request' => ['results', 'طلب إعادة احتساب النتائج'],
        'results.recompute_approve' => ['results', 'اعتماد إعادة احتساب النتائج'],
    ];

    /** Role => permission codes. super_admin receives every code and is handled separately. */
    private const MATRIX = [
        self::DIRECTOR_ROLE => [
            'results.view', 'results.compute', 'results.request_release', 'results.announce', 'results.approve_release',
            'appeals.review', 'appeals.decide', 'enrollment_changes.decide',
            'rollover.plan', 'rollover.run', 'rollover.override', 'year.close', 'results.recompute_request', 'results.recompute_approve',
        ],
        'branch_manager' => ['results.view', 'results.request_release', 'results.announce', 'appeals.file', 'enrollment_changes.request', 'rollover.plan', 'rollover.run'],
        'branch_exams_officer' => ['results.view', 'results.compute', 'appeals.file', 'appeals.review', 'enrollment_changes.request', 'enrollment_changes.apply_suspension'],
        'hq_exams_director' => ['results.view', 'results.approve_release', 'appeals.decide'],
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
        foreach (self::PERMISSIONS as $code => [$module, $display]) {
            if (! DB::table('permissions')->where('code', $code)->exists()) {
                DB::table('permissions')->insert([
                    'code' => $code, 'module' => $module, 'display_name' => $display,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        $permissionIds = DB::table('permissions')->whereIn('code', array_keys(self::PERMISSIONS))->pluck('id', 'code')->all();

        $superId = DB::table('roles')->where('name', 'super_admin')->value('id');
        if ($superId !== null) {
            foreach ($permissionIds as $permissionId) {
                $this->grant((int) $superId, (int) $permissionId);
            }
        }

        foreach (self::MATRIX as $roleName => $codes) {
            $roleId = $roleName === self::DIRECTOR_ROLE ? (int) $directorId : DB::table('roles')->where('name', $roleName)->value('id');
            if ($roleId === null) {
                Log::info("results permissions: الدور {$roleName} غير موجود فتم تخطيه.");

                continue;
            }
            foreach ($codes as $code) {
                $this->grant((int) $roleId, (int) $permissionIds[$code]);
            }
        }

        if (Schema::hasTable('system_central_settings')
            && ! DB::table('system_central_settings')->where('setting_key', 'rollover_v2')->exists()) {
            DB::table('system_central_settings')->insert(['setting_key' => 'rollover_v2', 'setting_value' => '1', 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        // Permissions, roles, grants and settings are never removed by a rollback (audit trail and assignments depend on them).
    }

    private function grant(int $roleId, int $permissionId): void
    {
        $exists = DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists();
        if (! $exists) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }
};
