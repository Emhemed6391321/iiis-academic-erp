<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client decision 2026-11-10: the yearly rollover stays with the general administration. The branch manager no longer holds
 * rollover.plan or rollover.run; the studies-and-exams director and super_admin keep them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions') || ! Schema::hasTable('role_permissions')) {
            return;
        }
        $roleId = DB::table('roles')->where('name', 'branch_manager')->value('id');
        if ($roleId === null) {
            return;
        }
        $permissionIds = DB::table('permissions')->whereIn('code', ['rollover.plan', 'rollover.run'])->pluck('id');
        DB::table('role_permissions')->where('role_id', $roleId)->whereIn('permission_id', $permissionIds)->delete();
    }

    /** Re-granting is a deliberate decision made from the permissions matrix, never a side effect of a rollback. */
    public function down(): void
    {
    }
};
