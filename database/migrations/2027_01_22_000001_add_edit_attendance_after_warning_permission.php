<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Attendance cannot be edited after an absence warning except by users holding this permission.
 * Granted to branch_manager and super_admin only. Insert-only and idempotent; a rollback removes nothing.
 */
return new class extends Migration
{
    private const CODE = 'attendance.edit_after_warning';

    private const ROLES = ['branch_manager', 'super_admin'];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('role_permissions')) {
            return;
        }

        $now = now();
        if (! DB::table('permissions')->where('code', self::CODE)->exists()) {
            DB::table('permissions')->insert([
                'code' => self::CODE, 'module' => 'attendance', 'display_name' => 'تعديل الغياب بعد الإنذار',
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
