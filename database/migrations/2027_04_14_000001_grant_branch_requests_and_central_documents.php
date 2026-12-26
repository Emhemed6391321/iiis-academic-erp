<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contract audit, 2026-12-26. The institute accounts could not send the needs of their branch: branches.view also opens the branches
 * directory, contracts and central finance, so sending requests gets its own permission. The studies and exams office could not issue
 * a central document (diploma), nor print one: the first print also needs documents.reprint. Insert-only and idempotent.
 */
return new class extends Migration
{
    private const GRANTS = [
        'branches.requests' => ['super_admin', 'branch_exams_officer'], // the other roles send requests through branches.view
        'documents.issue_central' => ['hq_studies_exams_office_director'],
        'documents.reprint' => ['hq_studies_exams_office_director'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_permissions')) {
            return;
        }
        DB::table('permissions')->insertOrIgnore([
            'code' => 'branches.requests', 'module' => 'branches', 'display_name' => 'إرسال طلبات الصيانة والاحتياجات للفرع ومتابعتها',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (self::GRANTS as $code => $roles) {
            $id = DB::table('permissions')->where('code', $code)->value('id');
            if ($id !== null) {
                DB::table('role_permissions')->insertOrIgnore(DB::table('roles')->whereIn('name', $roles)->pluck('id')
                    ->map(fn ($role) => ['role_id' => $role, 'permission_id' => $id])->all());
            }
        }
    }

    public function down(): void
    {
        // Permissions and grants are data people edit; a rollback removes nothing.
    }
};
