<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Feature 010: the signature slots of the teachers department's printed sheets, created only when missing (they are edited in the signatories settings). */
return new class extends Migration
{
    private const SLOTS = [
        ['prepared_by', 'إعداد / قسم شؤون المعلمين', 'رئيس قسم شؤون المعلمين'],
        ['approved_by', 'يعتمد / مدير المعهد', 'مدير المعهد'],
        ['central_approved_by', 'الاعتماد المركزي / الشؤون التعليمية', 'مدير مكتب الشؤون التعليمية'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('official_document_signatories')) {
            return;
        }
        $now = now();
        $visibility = Schema::hasColumn('official_document_signatories', 'show_name') ? ['show_name' => true, 'show_title' => true] : [];
        foreach (self::SLOTS as [$slot, $label, $title]) {
            if (! DB::table('official_document_signatories')->where('document_code', 'teachers_sheet')->where('slot_key', $slot)->exists()) {
                DB::table('official_document_signatories')->insert([
                    'document_code' => 'teachers_sheet', 'slot_key' => $slot, 'slot_label' => $label, 'job_position_id' => null, 'user_id' => null,
                    'custom_title_override' => $title, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ] + $visibility);
            }
        }
    }

    public function down(): void
    {
        // the slots are data that people edit; a rollback removes nothing
    }
};
