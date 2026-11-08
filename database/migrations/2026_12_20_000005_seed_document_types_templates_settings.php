<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 006 / data-model: the 11 document types, one PUBLISHED default template per type (academic_year_id NULL, config valid
 * against contracts/template-config.schema.json) and the settings documents.renderer / documents.use_new_issuance.
 * Insert-only and idempotent: a type, a template or a setting that exists (possibly edited on the server) is never changed.
 * The renderer setting starts as config('documents.renderer'), which is `html` until the production spike passes (research R14).
 */
return new class extends Migration
{
    private const RESULT_COLUMNS = ['no', 'subject', 'max', 'min', 'coursework', 'round1', 'round2', 'total'];

    private const STUDENT_FIELDS = ['academic_number', 'mother_name', 'nationality', 'birth_date', 'national_or_passport', 'seat_no', 'branch', 'section'];

    /**
     * code => [prefix, name_ar, scope, signatory code, results approval, central approval, required slots, view, title, columns?]
     *
     * @return array<string, array<string, mixed>>
     */
    private function types(): array
    {
        return [
            'TRANSFER_GENERAL_TRANSCRIPT' => ['TGT', 'الكشف العام لسنوات النقل', 'BRANCH', 'transfer_general_transcript', true, true, ['prepared_by', 'approved_by', 'central_approved_by'], 'كشف الدرجات العام لسنوات النقل - {level} - العام الدراسي {year_hijri} هـ / {year_gregorian} م', true],
            'TRANSFER_PASS_FORM' => ['TPF', 'استمارة نجاح سنوات النقل', 'BRANCH', 'transfer_pass_form', true, false, ['prepared_by', 'approved_by'], 'استمارة نجاح - {level} - العام الدراسي {year_hijri} هـ / {year_gregorian} م', true],
            'CONDUCT_CERTIFICATE' => ['CCT', 'شهادة حسن السيرة والسلوك', 'BRANCH', 'conduct_cert', false, false, ['prepared_by', 'approved_by'], 'شهادة حسن سيرة وسلوك', false],
            'STUDENT_ID_LETTER' => ['SIL', 'تعريف بطالب', 'BRANCH', 'student_id_letter', false, false, ['prepared_by', 'approved_by'], 'تعريف بطالب', false],
            'SEAT_NUMBERS_LIST' => ['SNL', 'قائمة أرقام الجلوس', 'BRANCH', 'seat_numbers_list', false, false, ['prepared_by', 'approved_by'], 'قائمة أرقام الجلوس - {level} - {branch_name}', false],
            'MARK_SHEET' => ['MKS', 'كشف رصد الدرجات', 'BRANCH', 'mark_sheet', false, false, ['prepared_by', 'approved_by'], 'كشف رصد الدرجات - {level} - {branch_name}', true],
            'DIPLOMA_GENERAL_TRANSCRIPT' => ['DGT', 'الكشف العام للدبلوم', 'CENTRAL', 'diploma_general_transcript', true, false, ['prepared_by', 'approved_by'], 'الكشف العام للدبلوم - العام الدراسي {year_hijri} هـ / {year_gregorian} م', true],
            'DIPLOMA_PASS_STATEMENT' => ['DPS', 'إفادة نجاح الدبلوم', 'CENTRAL', 'diploma_pass_statement', true, false, ['prepared_by', 'approved_by'], 'إفادة نجاح', false],
            'DIPLOMA_PASS_FORM' => ['DPF', 'استمارة نجاح الدبلوم', 'CENTRAL', 'diploma_pass_form', true, false, ['prepared_by', 'approved_by'], 'استمارة نجاح الدبلوم - العام الدراسي {year_hijri} هـ / {year_gregorian} م', true],
            'GRADE3_PASS_STATEMENT' => ['G3S', 'إفادة نجاح الصف الثالث', 'CENTRAL', 'grade3_pass_statement', true, false, ['prepared_by', 'approved_by'], 'إفادة نجاح الصف الثالث', false],
            'GRADE3_TRANSCRIPT' => ['G3T', 'كشف درجات الصف الثالث', 'CENTRAL', 'grade3_transcript', true, false, ['prepared_by', 'approved_by'], 'كشف درجات الصف الثالث - العام الدراسي {year_hijri} هـ / {year_gregorian} م', true],
        ];
    }

    public function up(): void
    {
        if (Schema::hasTable('document_types') && Schema::hasTable('document_templates')) {
            $now = now();
            foreach ($this->types() as $code => [$prefix, $name, $scope, $signatoryCode, $needsResults, $needsCentral, $slots, $title, $tabular]) {
                $typeId = DB::table('document_types')->where('code', $code)->value('id');
                if ($typeId === null) {
                    $typeId = DB::table('document_types')->insertGetId([
                        'code' => $code, 'serial_prefix' => $prefix, 'name_ar' => $name, 'scope' => $scope,
                        'signatory_document_code' => $signatoryCode,
                        'requires_results_approval' => $needsResults, 'requires_central_approval' => $needsCentral,
                        'requires_signatories' => json_encode($slots), 'template_view' => 'documents.generic',
                        'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                if (! DB::table('document_templates')->where('document_type_id', $typeId)->whereNull('academic_year_id')->exists()) {
                    DB::table('document_templates')->insert([
                        'document_type_id' => $typeId, 'academic_year_id' => null, 'version' => 1, 'status' => 'PUBLISHED',
                        'config' => json_encode($this->config($title, $slots, $tabular), JSON_UNESCAPED_UNICODE),
                        'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }

        if (Schema::hasTable('administrative_settings')) {
            $this->setting('documents.renderer', (string) config('documents.renderer', 'html'), 'string', 'محرك توليد الوثائق (mpdf أو html)');
            $this->setting('documents.use_new_issuance', 'false', 'boolean', 'تفعيل خدمة الإصدار الجديدة بدل مسارات الطباعة القديمة');
        }
    }

    public function down(): void
    {
        // Seeded reference data and settings are never removed by a rollback (issued documents point at them).
    }

    /** @param  string[]  $slots */
    private function config(string $title, array $slots, bool $tabular): array
    {
        $config = [
            'header' => [
                'gov_line' => 'دولة ليبيا',
                'ministry_line' => 'وزارة الأوقاف والشؤون الإسلامية',
                'department_line' => 'الإدارة العامة للمعاهد الدينية',
                'institute_line_template' => 'المعهد التخصصي للدراسات الإسلامية - {branch_name}',
                'show_logos' => true,
            ],
            'title' => $title,
            'show_fields' => self::STUDENT_FIELDS,
            'signature_slots' => array_map(fn (string $slot) => ['slot_key' => $slot, 'required' => true], $slots),
            'footer_text' => '',
        ];
        if ($tabular) {
            $config['visible_columns'] = self::RESULT_COLUMNS;
            $config['unit_word'] = 'قسم';
        }

        return $config;
    }

    private function setting(string $key, string $value, string $type, string $label): void
    {
        if (! DB::table('administrative_settings')->where('key', $key)->exists()) {
            DB::table('administrative_settings')->insert([
                'setting_group' => 'documents', 'key' => $key, 'value' => $value, 'type' => $type, 'label' => $label,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
};
