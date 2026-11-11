<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manual change of a student's annual status by the head of the studies and exams office, with a written reason.
 * Granted to hq_studies_exams_office_director and super_admin only. Insert-only and idempotent; a rollback removes nothing.
 */
return new class extends Migration
{
    private const CODE = 'enrollments.change_status';

    private const ROLES = ['hq_studies_exams_office_director', 'super_admin'];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('role_permissions')) {
            return;
        }

        $now = now();
        if (! DB::table('permissions')->where('code', self::CODE)->exists()) {
            DB::table('permissions')->insert([
                'code' => self::CODE, 'module' => 'enrollments', 'display_name' => 'تغيير الحالة السنوية',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $permissionId = DB::table('permissions')->where('code', self::CODE)->value('id');

        foreach (self::ROLES as $roleName) {
            $roleId = DB::table('roles')->where('name', $roleName)->value('id');
            if ($roleId === null) {
                continue;
            }
            $exists = DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists();
            if (! $exists) {
                DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        // Permissions and grants are never removed by a rollback.
    }
};
