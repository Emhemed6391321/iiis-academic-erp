<?php

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 008: the 12 reports.* permissions (INTEGRATION 3.2), granted to super_admin in this same migration
 * (Constitution III) and attached to the default roles.
 *  - the director role hq_studies_exams_office_director (created by 002) is REQUIRED and checked before anything is written;
 *  - hq_exams_director, hq_documents_unit_head, branch_manager and branch_exams_officer are optional (skipped with a log line);
 *  - branch roles never get comparison, view_preliminary or settings.manage;
 *  - insert-only and idempotent: no grant is removed and a rollback removes nothing.
 */
return new class extends Migration
{
    private const DIRECTOR_ROLE = 'hq_studies_exams_office_director';

    /** code => Arabic display name */
    private const PERMISSIONS = [
        'reports.stats.comparison' => 'تقارير المقارنة بين الفروع والأعوام والمقررات',
        'reports.stats.gender' => 'تقرير النجاح حسب الجنس',
        'reports.stats.subjects' => 'تقرير نسب النجاح في المقررات',
        'reports.stats.grades' => 'تقرير توزيع التقديرات',
        'reports.stats.top_students' => 'تقرير الأوائل',
        'reports.stats.lists' => 'قوائم الناجحين والراسبين والكشف العام للنتيجة',
        'reports.stats.admin' => 'التقارير الإدارية (غياب، أصفار، إكمال الرصد، شاذ، أعداد)',
        'reports.stats.periodic' => 'عرض التقرير الدوري للفروع',
        'reports.stats.periodic.submit' => 'تسجيل التقرير الدوري للفرع',
        'reports.export' => 'تصدير التقارير (Excel / PDF)',
        'reports.view_preliminary' => 'إظهار الأرقام الأولية (غير المعتمدة مركزياً)',
        'reports.settings.manage' => 'إدارة إعدادات التقارير',
    ];

    private const BRANCH_CODES = [
        'reports.stats.gender', 'reports.stats.subjects', 'reports.stats.grades', 'reports.stats.top_students', 'reports.stats.lists',
        'reports.stats.admin', 'reports.stats.periodic', 'reports.stats.periodic.submit', 'reports.export',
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
        foreach (self::PERMISSIONS as $code => $display) {
            if (! DB::table('permissions')->where('code', $code)->exists()) {
                DB::table('permissions')->insert(['code' => $code, 'module' => 'reports', 'display_name' => $display, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        $ids = DB::table('permissions')->whereIn('code', array_keys(self::PERMISSIONS))->pluck('id', 'code')->all();

        $allButSubmit = array_values(array_diff(array_keys(self::PERMISSIONS), ['reports.stats.periodic.submit']));
        $matrix = [
            'super_admin' => array_keys(self::PERMISSIONS),
            self::DIRECTOR_ROLE => $allButSubmit,
            'hq_exams_director' => $allButSubmit, // analysis.md: the exams director holds the same report rights as the director
            'hq_documents_unit_head' => ['reports.stats.lists', 'reports.export'],
            'branch_manager' => self::BRANCH_CODES,
            'branch_exams_officer' => self::BRANCH_CODES,
        ];

        foreach ($matrix as $roleName => $codes) {
            $roleId = DB::table('roles')->where('name', $roleName)->value('id');
            if ($roleId === null) {
                Log::info("reports permissions: الدور {$roleName} غير موجود فتم تخطيه.");

                continue;
            }
            foreach ($codes as $code) {
                $exists = DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $ids[$code])->exists();
                if (! $exists) {
                    DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $ids[$code]]);
                }
            }
        }
    }

    public function down(): void
    {
        // Permissions and grants are never removed by a rollback (audit trail and role assignments depend on them).
    }
};
