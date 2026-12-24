<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 012: the books.* permissions and the signature slots of the store's printed sheets. The central store is granted to the
 * general manager only (owner decision 2026-12-24: the owner grants it to whoever keeps the store); a branch manager keeps the
 * branch's own store. Insert-only and idempotent; a rollback removes nothing.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'books.view' => 'عرض مخزن الكتب وتقاريره',
        'books.central' => 'المخزن المركزي للكتب: القائمة والتوريد والصرف للفروع والجرد',
        'books.branch' => 'مخزن كتب الفرع: الاستلام والتسليم للطلبة والجرد',
    ];

    private const GRANTS = ['super_admin' => ['books.view', 'books.central', 'books.branch'], 'branch_manager' => ['books.view', 'books.branch']];

    private const SLOTS = [
        ['books_issue', 'issued_by', 'صرف / أمين المخزن المركزي', 'أمين المخزن المركزي'],
        ['books_issue', 'approved_by', 'يعتمد / الإدارة العامة', 'مدير الشؤون الإدارية والمالية'],
        ['books_issue', 'received_by', 'المستلم / مندوب المعهد', 'المستلم عن المعهد'],
        ['books_sheet', 'prepared_by', 'إعداد / أمين المخزن', 'أمين المخزن'],
        ['books_sheet', 'approved_by', 'يعتمد / مدير المعهد', 'مدير المعهد'],
        ['books_sheet', 'central_approved_by', 'الاعتماد المركزي', 'مدير الشؤون الإدارية والمالية'],
    ];

    public function up(): void
    {
        $now = now();
        if (Schema::hasTable('permissions') && Schema::hasTable('role_permissions')) {
            foreach (self::PERMISSIONS as $code => $display) {
                if (! DB::table('permissions')->where('code', $code)->exists()) {
                    DB::table('permissions')->insert(['code' => $code, 'module' => 'books', 'display_name' => $display, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
            foreach (self::GRANTS as $role => $codes) {
                $roleId = DB::table('roles')->where('name', $role)->value('id');
                foreach ($roleId === null ? [] : DB::table('permissions')->whereIn('code', $codes)->pluck('id') as $id) {
                    DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $id]);
                }
            }
        }
        if (Schema::hasTable('official_document_signatories')) {
            // the institute director of the branch signs by name: the slot follows the branch manager's position
            $director = DB::table('job_positions')->where('role_id', DB::table('roles')->where('name', 'branch_manager')->value('id') ?? 0)->value('id');
            foreach (self::SLOTS as [$code, $slot, $label, $title]) {
                if (! DB::table('official_document_signatories')->where('document_code', $code)->where('slot_key', $slot)->exists()) {
                    DB::table('official_document_signatories')->insert([
                        'document_code' => $code, 'slot_key' => $slot, 'slot_label' => $label, 'custom_title_override' => $title,
                        'job_position_id' => $code === 'books_sheet' && $slot === 'approved_by' ? $director : null,
                        'is_active' => true, 'show_name' => true, 'show_title' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Permissions, grants and signature slots are data people edit; a rollback removes nothing.
    }
};
