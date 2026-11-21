<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Institute decision 2026-11-21: the conduct certificate, the student ID letter, the seat numbers list (and the names list that shares
 * its type), the mark sheet and the transfer pass form carry only the institute director; the diploma general transcript carries the
 * minister, the study office director and the general administration director. Additive and idempotent: directory rows are kept
 * (only the template and the required list change), and issued documents keep their own snapshot and archived file.
 */
return new class extends Migration
{
    private const MINISTER = 'minister_signatory';

    private const DIRECTOR_ONLY = ['CONDUCT_CERTIFICATE', 'STUDENT_ID_LETTER', 'SEAT_NUMBERS_LIST', 'MARK_SHEET', 'TRANSFER_PASS_FORM'];

    public function up(): void
    {
        if (Schema::hasTable('official_document_signatories') && ! DB::table('official_document_signatories')
            ->where('document_code', 'diploma_general_transcript')->where('slot_key', self::MINISTER)->exists()) {
            $row = [
                'document_code' => 'diploma_general_transcript', 'slot_key' => self::MINISTER, 'slot_label' => 'وزير الأوقاف والشؤون الإسلامية',
                'job_position_id' => null, 'user_id' => null, 'custom_title_override' => 'وزير الأوقاف والشؤون الإسلامية',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ];
            if (Schema::hasColumn('official_document_signatories', 'show_name')) {
                $row += ['show_name' => true, 'show_title' => true];
            }
            DB::table('official_document_signatories')->insert($row);
        }

        if (! Schema::hasTable('document_types')) {
            return;
        }
        foreach (self::DIRECTOR_ONLY as $code) {
            $this->rewrite($code, fn (array $keys) => ['approved_by']);
        }
        // printed order follows the institute email: general administration director, study office director, documents unit head
        $this->rewrite('DIPLOMA_PASS_STATEMENT', fn (array $keys) => ['third_signatory', 'approved_by', 'prepared_by']);
        $this->rewrite('DIPLOMA_GENERAL_TRANSCRIPT', fn (array $keys) => [self::MINISTER, 'approved_by', 'third_signatory']);
    }

    /** @param  callable(array<int,string>):array<int,string>  $order */
    private function rewrite(string $typeCode, callable $order): void
    {
        $type = DB::table('document_types')->where('code', $typeCode)->first();
        if ($type === null) {
            return;
        }
        $required = array_values((array) json_decode((string) $type->requires_signatories, true));
        $wanted = $order($required);
        if ($required !== $wanted) {
            DB::table('document_types')->where('id', $type->id)->update(['requires_signatories' => json_encode($wanted), 'updated_at' => now()]);
        }
        if (! Schema::hasTable('document_templates')) {
            return;
        }
        foreach (DB::table('document_templates')->where('document_type_id', $type->id)->where('status', 'PUBLISHED')->get() as $template) {
            $config = (array) json_decode((string) $template->config, true);
            $slots = (array) ($config['signature_slots'] ?? []);
            $current = array_column($slots, 'slot_key');
            if ($current === $wanted) {
                continue;
            }
            $byKey = array_column($slots, null, 'slot_key');
            $config['signature_slots'] = array_map(fn (string $k) => $byKey[$k] ?? ['slot_key' => $k, 'required' => true], $wanted);
            DB::table('document_templates')->where('id', $template->id)->update(['config' => json_encode($config, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Data decision; a rollback removes nothing.
    }
};
