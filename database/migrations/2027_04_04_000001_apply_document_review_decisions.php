<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner review of the printed documents (2026-12-23). Five types are no longer issued: the transfer pass form and general transcript
 * (the marks card of the transfer years replaces them), the grade-3 transcript and statement, and the diploma general transcript.
 * They are switched off, never deleted: what was issued keeps its archived file, its reprint and its verification.
 * The transfer transcript is renamed, the diploma statement is signed from the documents unit (right) to the general administration
 * (left), and the term marks list gets signature slots of its own, starting from the people of the year-end sheet.
 */
return new class extends Migration
{
    private const CANCELLED = ['TRANSFER_PASS_FORM', 'TRANSFER_GENERAL_TRANSCRIPT', 'GRADE3_TRANSCRIPT', 'GRADE3_PASS_STATEMENT', 'DIPLOMA_GENERAL_TRANSCRIPT'];

    private const STATEMENT_ORDER = ['prepared_by', 'approved_by', 'third_signatory'];

    /** slot => shown from the start; the other two are switched on in the signatures page */
    private const SLOTS = ['prepared_by' => true, 'approved_by' => true, 'central_approved_by' => false, 'general_manager' => false];

    public function up(): void
    {
        $now = now();
        if (Schema::hasTable('document_types')) {
            DB::table('document_types')->whereIn('code', self::CANCELLED)->update(['is_active' => false, 'updated_at' => $now]);
            DB::table('document_types')->where('code', 'TRANSFER_TRANSCRIPT')->update(['name_ar' => 'بطاقة تقدير درجات سنوات النقل', 'updated_at' => $now]);
            $this->rewriteTemplates('TRANSFER_TRANSCRIPT', function (array $config) {
                $config['title'] = str_replace('كشف درجات', 'بطاقة تقدير الدرجات', (string) ($config['title'] ?? ''));

                return $config;
            });
            $this->rewriteTemplates('DIPLOMA_PASS_FORM', fn (array $config) => ['title' => 'استمارة نجاح بشهادة إتمام مرحلة الدبلوم'] + $config); // the year and the system are printed in the sheet
            DB::table('document_types')->where('code', 'DIPLOMA_PASS_STATEMENT')->update(['requires_signatories' => json_encode(self::STATEMENT_ORDER), 'updated_at' => $now]);
            $this->rewriteTemplates('DIPLOMA_PASS_STATEMENT', function (array $config) {
                $slots = array_column((array) ($config['signature_slots'] ?? []), null, 'slot_key');
                $config['signature_slots'] = array_values(array_merge(array_intersect_key(array_flip(self::STATEMENT_ORDER), $slots), $slots));

                return $config;
            });
        }

        if (Schema::hasTable('official_document_signatories')) {
            foreach (self::SLOTS as $slot => $active) {
                $source = DB::table('official_document_signatories')->where('document_code', 'year_results_sheet')->where('slot_key', $slot)->first();
                if ($source === null || DB::table('official_document_signatories')->where('document_code', 'term_marks_sheet')->where('slot_key', $slot)->exists()) {
                    continue;
                }
                $row = (array) $source;
                unset($row['id']);
                DB::table('official_document_signatories')->insert(['document_code' => 'term_marks_sheet', 'is_active' => $active, 'created_at' => $now, 'updated_at' => $now] + $row);
            }
        }
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $change */
    private function rewriteTemplates(string $code, callable $change): void
    {
        if (! Schema::hasTable('document_templates')) {
            return;
        }
        $templates = DB::table('document_templates')->whereIn('document_type_id', DB::table('document_types')->where('code', $code)->select('id'))->where('status', 'PUBLISHED')->get(['id', 'config']);
        foreach ($templates as $template) {
            $config = $change((array) json_decode((string) $template->config, true));
            DB::table('document_templates')->where('id', $template->id)->update(['config' => json_encode($config, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Data decision; a rollback changes nothing.
    }
};
