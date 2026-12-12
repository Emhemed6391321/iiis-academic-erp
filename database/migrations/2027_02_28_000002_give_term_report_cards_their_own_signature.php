<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2.18.5: the S1 and P1 report cards borrowed the «approved_by» slot of «استمارة نجاح سنوات النقل», so the settings screen had no
 * entry named after them. They get their own directory «term_report_card» with one slot «approved_by». The new slot starts from
 * the borrowed slot's position, person and names, switched on and showing its title, so issuing keeps working. The pass form's own
 * slot is not touched. Insert and repoint only; a rollback changes nothing.
 */
return new class extends Migration
{
    private const CODE = 'term_report_card';

    public function up(): void
    {
        if (! Schema::hasTable('official_document_signatories') || ! Schema::hasTable('document_types')) {
            return;
        }

        if (! DB::table('official_document_signatories')->where('document_code', self::CODE)->where('slot_key', 'approved_by')->exists()) {
            $source = DB::table('official_document_signatories')->where('document_code', 'transfer_pass_form')->where('slot_key', 'approved_by')->first();
            $title = trim((string) ($source->custom_title_override ?? ''));
            if ($title === '' && empty($source->job_position_id)) {
                $title = 'مدير المعهد';
            }
            $now = now();
            $row = [
                'document_code' => self::CODE,
                'slot_key' => 'approved_by',
                'slot_label' => 'يعتمد / مدير المعهد',
                'job_position_id' => $source->job_position_id ?? null,
                'user_id' => $source->user_id ?? null,
                'custom_title_override' => $title !== '' ? $title : null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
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

        DB::table('document_types')
            ->whereIn('code', ['S1_REPORT_CARD', 'P1_REPORT_CARD'])
            ->where('signatory_document_code', 'transfer_pass_form')
            ->update(['signatory_document_code' => self::CODE, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Signature slots are data that people edit; a rollback removes nothing.
    }
};
