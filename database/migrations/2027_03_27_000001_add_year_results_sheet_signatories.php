<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2.26.0: the signature slots of the year-end results sheet (first and second round), created only when missing, so a slot edited
 * on the server is never changed. Titles are defaults, editable in the signatories settings.
 */
return new class extends Migration
{
    private const SLOTS = [
        ['prepared_by', 'إعداد / رئيس قسم الدراسة والامتحانات', 'رئيس قسم الدراسة والامتحانات'],
        ['approved_by', 'يعتمد / مدير المعهد', 'مدير المعهد'],
        ['central_approved_by', 'الاعتماد المركزي / مدير مكتب الدراسة والامتحانات', 'مدير مكتب الدراسة والامتحانات'],
        ['general_manager', 'المدير العام', 'المدير العام'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('official_document_signatories')) {
            return;
        }
        $now = now();
        $hasVisibility = Schema::hasColumn('official_document_signatories', 'show_name');
        foreach (self::SLOTS as [$slotKey, $label, $title]) {
            if (DB::table('official_document_signatories')->where('document_code', 'year_results_sheet')->where('slot_key', $slotKey)->exists()) {
                continue;
            }
            DB::table('official_document_signatories')->insert(array_merge([
                'document_code' => 'year_results_sheet', 'slot_key' => $slotKey, 'slot_label' => $label,
                'job_position_id' => null, 'user_id' => null, 'custom_title_override' => $title,
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ], $hasVisibility ? ['show_name' => true, 'show_title' => true] : []));
        }
    }

    public function down(): void
    {
        // the slots are data that people edit; a rollback removes nothing
    }
};
