<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Institute decision 2026-12-11: the first-semester report card (years 1-2) and the first-period report card (year 3) are official
 * branch documents signed by the institute director alone, the same signatory row as the transfer pass form. They need approved
 * mark sheets only, never a result release. Insert-only and idempotent: an existing type or template is never changed.
 */
return new class extends Migration
{
    /** code => [prefix, name] */
    private const TYPES = [
        'S1_REPORT_CARD' => ['SRC', 'صحيفة الفصل الدراسي الأول'],
        'P1_REPORT_CARD' => ['PRC', 'صحيفة الفترة الأولى'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('document_types') || ! Schema::hasTable('document_templates')) {
            return;
        }
        $now = now();
        foreach (self::TYPES as $code => [$prefix, $name]) {
            $typeId = DB::table('document_types')->where('code', $code)->value('id');
            if ($typeId === null) {
                $typeId = DB::table('document_types')->insertGetId([
                    'code' => $code, 'serial_prefix' => $prefix, 'name_ar' => $name, 'scope' => 'BRANCH',
                    'signatory_document_code' => 'transfer_pass_form',
                    'requires_results_approval' => false, 'requires_central_approval' => false,
                    'requires_signatories' => json_encode(['approved_by']), 'template_view' => 'documents.term_report_card',
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            if (! DB::table('document_templates')->where('document_type_id', $typeId)->whereNull('academic_year_id')->exists()) {
                DB::table('document_templates')->insert([
                    'document_type_id' => $typeId, 'academic_year_id' => null, 'version' => 1, 'status' => 'PUBLISHED',
                    'config' => json_encode([
                        'header' => [
                            'gov_line' => 'دولة ليبيا',
                            'ministry_line' => 'وزارة الأوقاف والشؤون الإسلامية',
                            'department_line' => 'الإدارة العامة للمعاهد الدينية',
                            'institute_line_template' => 'المعهد التخصصي للدراسات الإسلامية - {branch_name}',
                            'show_logos' => true,
                        ],
                        'title' => $name,
                        'show_fields' => ['academic_number', 'mother_name', 'nationality', 'birth_date', 'national_or_passport', 'seat_no', 'branch', 'section'],
                        'signature_slots' => [['slot_key' => 'approved_by', 'required' => true]],
                        'footer_text' => '',
                    ], JSON_UNESCAPED_UNICODE),
                    'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Reference data is never removed by a rollback (issued documents point at it).
    }
};
