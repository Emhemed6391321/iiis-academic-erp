<?php

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 007: the eight import.* permissions (INTEGRATION 3.2), granted to super_admin in this same migration
 * (Constitution III) and attached to the default roles:
 *   hq_it_office                       all eight
 *   hq_studies_exams_office_director   import.view, import.discrepancies.review (REQUIRED role, checked before anything
 *                                      is written: a missing role means feature 002 was not released, deploy gate G3)
 * No branch role holds any of them; the routes additionally reject any branch-scoped user (ImportPolicy).
 * Insert-only and idempotent: nothing is renamed, no grant is removed, down() removes nothing.
 */
return new class extends Migration
{
    private const DIRECTOR_ROLE = 'hq_studies_exams_office_director';

    /** code => [module, Arabic display name] */
    private const PERMISSIONS = [
        'import.view' => ['import', 'عرض دفعات الاستيراد والقوالب'],
        'import.upload' => ['import', 'رفع ملفات الاستيراد'],
        'import.codes.manage' => ['import', 'إدارة جداول رموز الاستيراد'],
        'import.matches.resolve' => ['import', 'حسم مطابقات الطلبة المعلقة'],
        'import.approve' => ['import', 'اعتماد أو رفض دفعة استيراد'],
        'import.execute' => ['import', 'تنفيذ دفعة استيراد معتمدة'],
        'import.rollback' => ['import', 'التراجع عن دفعة استيراد'],
        'import.discrepancies.review' => ['import', 'مراجعة فروق النتائج الرسمية والمحسوبة'],
    ];

    private const MATRIX = [
        'hq_it_office' => ['import.view', 'import.upload', 'import.codes.manage', 'import.matches.resolve', 'import.approve', 'import.execute', 'import.rollback', 'import.discrepancies.review'],
        self::DIRECTOR_ROLE => ['import.view', 'import.discrepancies.review'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('role_permissions')) {
            return;
        }

        $directorId = DB::table('roles')->where('name', self::DIRECTOR_ROLE)->value('id');
        if ($directorId === null) {
            throw new ModelNotFoundException('الدور ' . self::DIRECTOR_ROLE . ' ينشئه ترحيل الميزة 002 ولم يُعثر عليه (بوابة النشر G3).');
        }

        $now = now();
        foreach (self::PERMISSIONS as $code => [$module, $display]) {
            if (! DB::table('permissions')->where('code', $code)->exists()) {
                DB::table('permissions')->insert(['code' => $code, 'module' => $module, 'display_name' => $display, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        $ids = DB::table('permissions')->whereIn('code', array_keys(self::PERMISSIONS))->pluck('id', 'code')->all();

        $superId = DB::table('roles')->where('name', 'super_admin')->value('id');
        if ($superId !== null) {
            foreach ($ids as $permissionId) {
                $this->grant((int) $superId, (int) $permissionId);
            }
        }

        foreach (self::MATRIX as $roleName => $codes) {
            $roleId = $roleName === self::DIRECTOR_ROLE ? (int) $directorId : DB::table('roles')->where('name', $roleName)->value('id');
            if ($roleId === null) {
                Log::info("import permissions: الدور {$roleName} غير موجود فتم تخطيه.");

                continue;
            }
            foreach ($codes as $code) {
                $this->grant((int) $roleId, (int) $ids[$code]);
            }
        }
    }

    public function down(): void
    {
        // Permissions, roles and grants are never removed by a rollback (audit trail and assignments depend on them).
    }

    private function grant(int $roleId, int $permissionId): void
    {
        if (! DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists()) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }
};
