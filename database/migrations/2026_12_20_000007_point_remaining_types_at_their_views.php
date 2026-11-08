<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 006 US4/US5/US7: the remaining document types print from their own views instead of the generic stub. Additive and
 * guarded like 000006: only a row that still points at `documents.generic` is changed, so a view chosen on the server is never
 * overwritten, and nothing already issued is touched (issued documents keep their archived file and snapshot).
 */
return new class extends Migration
{
    private const VIEWS = [
        'DIPLOMA_GENERAL_TRANSCRIPT' => 'documents.diploma_general_transcript',
        'DIPLOMA_PASS_STATEMENT' => 'documents.diploma_pass_statement',
        'GRADE3_PASS_STATEMENT' => 'documents.grade3_pass_statement',
        'GRADE3_TRANSCRIPT' => 'documents.grade3_transcript',
        'TRANSFER_GENERAL_TRANSCRIPT' => 'documents.transfer_general_transcript',
        'CONDUCT_CERTIFICATE' => 'documents.conduct_certificate',
        'STUDENT_ID_LETTER' => 'documents.student_id_letter',
        'SEAT_NUMBERS_LIST' => 'documents.seat_numbers_list',
        'MARK_SHEET' => 'documents.mark_sheet',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('document_types')) {
            return;
        }
        foreach (self::VIEWS as $code => $view) {
            DB::table('document_types')->where('code', $code)->where('template_view', 'documents.generic')->update(['template_view' => $view]);
        }
    }

    public function down(): void
    {
        // Reference data is never rolled back once documents may point at it.
    }
};
