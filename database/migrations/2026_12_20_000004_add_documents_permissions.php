<?php

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 006: the 8 documents.* permissions (INTEGRATION 3.2), granted to super_admin in this same migration (Constitution III)
 * and attached to the default roles.
 *  - hq_studies_exams_office_director (feature 002) is REQUIRED (deploy gate G3) and checked before anything is written;
 *  - the other roles are optional: a missing one is skipped with a log line (hq_documents_unit_head comes from feature 003);
 *  - N-3: hq_documents_unit_head holds documents.reprint for CENTRAL documents; the route layer enforces the scope.
 *  - insert-only and idempotent; a rollback removes nothing.
 */
return new class extends Migration
{
    private const DIRECTOR_ROLE = 'hq_studies_exams_office_director';

    /** code => [module, Arabic display name] */
    private const PERMISSIONS = [
        'documents.issue_branch' => ['documents', 'إصدار وثائق الفرع الرسمية'],
        'documents.issue_central' => ['documents', 'إصدار الوثائق المركزية الرسمية'],
        'documents.reprint' => ['documents', 'إعادة طباعة وثيقة صادرة'],
        'documents.reissue' => ['documents', 'إعادة إصدار وثيقة برقم جديد'],
        'documents.revoke' => ['documents', 'إلغاء وثيقة صادرة'],
        'documents.approve_central' => ['documents', 'الاعتماد المركزي لوثيقة (كشف سنوات النقل)'],
        'documents.templates.manage' => ['documents', 'إدارة قوالب الوثائق'],
        'documents.archive.view' => ['documents', 'عرض أرشيف الوثائق الصادرة'],
    ];

    /** Role => permission codes. super_admin receives every code and is handled separately. */
    private const MATRIX = [
        self::DIRECTOR_ROLE => ['documents.approve_central', 'documents.revoke', 'documents.templates.manage', 'documents.archive.view'],
        'hq_documents_unit_head' => ['documents.issue_branch', 'documents.issue_central', 'documents.reprint', 'documents.reissue', 'documents.archive.view'],
        'branch_manager' => ['documents.issue_branch', 'documents.reprint'],
        'branch_exams_officer' => ['documents.issue_branch', 'documents.reprint'],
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
                DB::table('permissions')->insert(['code' => $code, 'module' => $module, 'display_name' => $display, 'created_at' => $now, 'updated_at' => $now]);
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
                Log::info("documents permissions: الدور {$roleName} غير موجود فتم تخطيه (hq_documents_unit_head).");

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
        if (! DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists()) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }
};
