<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «دخول قسم الدراسة والامتحانات»: one row in the permission matrix that decides which roles see the department while its
 * screens are behind the password (owner request 2026-11-27). A holder sees the department button and may type the password;
 * what they can do inside is still decided by the detailed permissions (marks.*, results.*, ...).
 * Granted to super_admin only: the general manager ticks the other roles in the matrix. Insert-only and idempotent; a rollback
 * removes nothing.
 */
return new class extends Migration
{
    private const CODE = 'studies.access';

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('role_permissions')) {
            return;
        }

        $now = now();
        if (! DB::table('permissions')->where('code', self::CODE)->exists()) {
            DB::table('permissions')->insert([
                'code' => self::CODE, 'module' => 'studies_department', 'display_name' => 'دخول قسم الدراسة والامتحانات (بكلمة السر)',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $permissionId = DB::table('permissions')->where('code', self::CODE)->value('id');

        $roleId = DB::table('roles')->where('name', 'super_admin')->value('id');
        if ($roleId !== null && ! DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists()) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }

    public function down(): void
    {
        // Permissions and grants are never removed by a rollback.
    }
};
