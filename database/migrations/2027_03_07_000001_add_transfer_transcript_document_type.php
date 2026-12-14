<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Administration decision 2026-12-14 (phase-3 item 9): the institute issues a per-student transcript for years 1-2 «كشف درجات
 * سنوات النقل», printed from the approved result like the grade-3 transcript, signed by the institute's head of studies and exams
 * and the institute director. Its own signature directory «transfer_transcript» starts from the pass form's two slots (person,
 * names, position), so issuing works at once. Insert-only and idempotent; a rollback removes nothing.
 */
return new class extends Migration
{
    private const CODE = 'TRANSFER_TRANSCRIPT';

    private const DIRECTORY = 'transfer_transcript';

    private const SLOTS = [
        'prepared_by' => ['إعداد / رئيس قسم الدراسة والامتحانات', 'رئيس قسم الدراسة والامتحانات'],
        'approved_by' => ['يعتمد / مدير المعهد', 'مدير المعهد'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('document_types') || ! Schema::hasTable('document_templates') || ! Schema::hasTable('official_document_signatories')) {
            return;
        }
        $now = now();

        foreach (self::SLOTS as $slot => [$label, $title]) {
            if (DB::table('official_document_signatories')->where('document_code', self::DIRECTORY)->where('slot_key', $slot)->exists()) {
                continue;
            }
            $source = DB::table('official_document_signatories')->where('document_code', 'transfer_pass_form')->where('slot_key', $slot)->first();
            $row = [
                'document_code' => self::DIRECTORY, 'slot_key' => $slot, 'slot_label' => $label,
                'job_position_id' => $source->job_position_id ?? null, 'user_id' => $source->user_id ?? null,
                'custom_title_override' => trim((string) ($source->custom_title_override ?? '')) !== '' ? $source->custom_title_override : $title,
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ];
            if (Schema::hasColumn('official_document_signatories', 'show_name')) {
                $row['show_name'] = (bool) ($source->show_name ?? false);
                $row['show_title'] = true;
            }
            if (Schema::hasColumn('official_document_signatories', 'custom_name_override')) {
                $row['custom_name_override'] = $source->custom_name_override ?? null;
            }
            DB::table('official_document_signatories')->insert($row);
        }

        $typeId = DB::table('document_types')->where('code', self::CODE)->value('id');
        if ($typeId === null) {
            $typeId = DB::table('document_types')->insertGetId([
                'code' => self::CODE, 'serial_prefix' => 'TTR', 'name_ar' => 'كشف درجات سنوات النقل', 'scope' => 'BRANCH',
                'signatory_document_code' => self::DIRECTORY,
                'requires_results_approval' => true, 'requires_central_approval' => false,
                'requires_signatories' => json_encode(array_keys(self::SLOTS)), 'template_view' => 'documents.transfer_transcript',
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        if (DB::table('document_templates')->where('document_type_id', $typeId)->whereNull('academic_year_id')->exists()) {
            return;
        }
        // same header and student fields as the pass form the branch already prints
        $passFormId = DB::table('document_types')->where('code', 'TRANSFER_PASS_FORM')->value('id');
        $base = $passFormId === null ? null : DB::table('document_templates')->where('document_type_id', $passFormId)->whereNull('academic_year_id')
            ->where('status', 'PUBLISHED')->orderByDesc('version')->value('config');
        $config = (array) json_decode((string) $base, true) + [
            'header' => [
                'gov_line' => 'دولة ليبيا', 'ministry_line' => 'وزارة الأوقاف والشؤون الإسلامية', 'department_line' => 'الإدارة العامة للمعاهد الدينية',
                'institute_line_template' => 'المعهد التخصصي للدراسات الإسلامية - {branch_name}', 'show_logos' => true,
            ],
            'show_fields' => ['academic_number', 'mother_name', 'nationality', 'birth_date', 'national_or_passport', 'seat_no', 'branch', 'section'],
            'footer_text' => '',
        ];
        $config['title'] = 'كشف درجات - {level} - العام الدراسي {year_hijri} هـ / {year_gregorian} م';
        $config['signature_slots'] = array_map(fn (string $slot) => ['slot_key' => $slot, 'required' => true], array_keys(self::SLOTS));
        DB::table('document_templates')->insert([
            'document_type_id' => $typeId, 'academic_year_id' => null, 'version' => 1, 'status' => 'PUBLISHED',
            'config' => json_encode($config, JSON_UNESCAPED_UNICODE),
            'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        // Reference data is never removed by a rollback (issued documents point at it).
    }
};
