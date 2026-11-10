<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client decision 2026-11-10: filing a student request (status, study type, transfer) needs its own permission instead of
 * the plain «students.view». Granted to the branch manager and, as every new permission, to super_admin.
 */
return new class extends Migration
{
    private const CODE = 'students.requests.submit';

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('role_permissions')) {
            return;
        }
        $id = DB::table('permissions')->where('code', self::CODE)->value('id')
            ?? DB::table('permissions')->insertGetId([
                'code' => self::CODE, 'module' => 'students', 'display_name' => 'تقديم طلبات الطلاب (إيقاف/تجديد قيد، تغيير صفة، نقل)',
                'created_at' => now(), 'updated_at' => now(),
            ]);

        foreach (['branch_manager', 'super_admin'] as $role) {
            $roleId = DB::table('roles')->where('name', $role)->value('id');
            if ($roleId && ! DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $id)->exists()) {
                DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $id]);
            }
        }
    }

    /** Removing a permission is a decision taken from the permissions matrix, never a side effect of a rollback. */
    public function down(): void
    {
    }
};
