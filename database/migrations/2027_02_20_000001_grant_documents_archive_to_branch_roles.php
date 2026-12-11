<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2.18.3: a branch that issues a document must find it again to print it (owner request 2027-02-28). The archive is scoped by
 * branch (IssuedDocument uses BelongsToBranch), so a branch role only ever sees its own branch's documents.
 * Insert-only and idempotent; a rollback removes nothing.
 */
return new class extends Migration
{
    private const CODE = 'documents.archive.view';

    private const ROLES = ['branch_manager', 'branch_exams_officer'];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('role_permissions')) {
            return;
        }
        $permissionId = DB::table('permissions')->where('code', self::CODE)->value('id');
        if ($permissionId === null) {
            return;
        }
        foreach (self::ROLES as $role) {
            $roleId = DB::table('roles')->where('name', $role)->value('id');
            if ($roleId !== null && ! DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists()) {
                DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        // Grants are never removed by a rollback.
    }
};
