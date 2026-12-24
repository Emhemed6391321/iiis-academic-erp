<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner decision 2026-12-24: a third-year student who failed the year gets «وثيقة رسوب», printed from the approved result with the
 * marks of every subject. Issued centrally like the diploma documents. Its own signature directory starts from the people of the
 * diploma pass form. Insert-only and idempotent; a rollback removes nothing.
 */
return new class extends Migration
{
    private const CODE = 'GRADE3_FAIL_FORM';

    private const DIRECTORY = 'grade3_fail_form';

    private const SLOTS = [
        'prepared_by' => ['إعداد / رئيس وحدة الوثائق', 'رئيس وحدة الوثائق'],
        'approved_by' => ['يعتمد / مدير مكتب الدراسة والامتحانات', 'مدير مكتب الدراسة والامتحانات'],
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
            $row = (array) DB::table('official_document_signatories')->where('document_code', 'diploma_pass_form')->where('slot_key', $slot)->first();
            unset($row['id']);
            DB::table('official_document_signatories')->insert(['document_code' => self::DIRECTORY, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]
                + $row + ['slot_key' => $slot, 'slot_label' => $label, 'custom_title_override' => $title]);
        }

        $typeId = DB::table('document_types')->where('code', self::CODE)->value('id') ?? DB::table('document_types')->insertGetId([
            'code' => self::CODE, 'serial_prefix' => 'G3F', 'name_ar' => 'وثيقة رسوب', 'scope' => 'CENTRAL',
            'signatory_document_code' => self::DIRECTORY,
            'requires_results_approval' => true, 'requires_central_approval' => false,
            'requires_signatories' => json_encode(array_keys(self::SLOTS)), 'template_view' => 'documents.grade3_fail_form',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        if (DB::table('document_templates')->where('document_type_id', $typeId)->whereNull('academic_year_id')->exists()) {
            return;
        }
        // the header, fields and columns of the grade-3 transcript this document takes the place of
        $config = (array) json_decode((string) DB::table('document_templates')
            ->where('document_type_id', DB::table('document_types')->where('code', 'GRADE3_TRANSCRIPT')->value('id'))
            ->whereNull('academic_year_id')->where('status', 'PUBLISHED')->orderByDesc('version')->value('config'), true);
        $config['title'] = 'وثيقة رسوب - {level} - العام الدراسي {year_hijri} هـ / {year_gregorian} م';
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
