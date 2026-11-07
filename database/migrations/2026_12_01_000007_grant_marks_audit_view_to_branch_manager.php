<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Decision M-10 (INTEGRATION 14): branch managers get marks.audit_view. The endpoint already confines a branch user to
 * the own branch (a foreign sheet or enrollment is a 404), so this only adds the role grant.
 * Additive, insert-only and idempotent: a second run inserts nothing, nothing is removed, a rollback removes nothing.
 * It writes only when both the permission (created by 2026_12_01_000005) and the role exist; otherwise it logs and skips.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('role_permissions')) {
            return;
        }
        $permissionId = DB::table('permissions')->where('code', 'marks.audit_view')->value('id');
        $roleId = DB::table('roles')->where('name', 'branch_manager')->value('id');
        if ($permissionId === null || $roleId === null) {
            Log::info('marks.audit_view for branch_manager skipped: permission or role not found.');

            return;
        }
        $exists = DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists();
        if (! $exists) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }

    public function down(): void
    {
        // Grants are never removed by a rollback (assignments and the audit trail depend on them).
    }
};
