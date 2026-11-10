<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The student ID letter of the documents service reads its signatories under the code `student_id_letter`, whose two slots were
 * created with a title and no person; the same letter was printed before under the code `enrollment_cert`, where the office had already chosen who signs.
 * An empty new slot takes the choice of the old slot with the same key. A slot the office has already filled is never touched,
 * nothing is deleted, and running it again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('official_document_signatories')) {
            return;
        }
        $columns = ['job_position_id', 'user_id', 'custom_title_override'];
        foreach (['custom_name_override', 'show_name', 'show_title'] as $optional) {
            if (Schema::hasColumn('official_document_signatories', $optional)) {
                $columns[] = $optional;
            }
        }
        // a slot is unfilled while nobody is chosen for it (a seeded title alone names no signatory)
        $filled = array_values(array_intersect($columns, ['job_position_id', 'user_id', 'custom_name_override']));

        $targets = DB::table('official_document_signatories')->where('document_code', 'student_id_letter')->get();
        foreach ($targets as $target) {
            $empty = true;
            foreach ($filled as $column) {
                if ($target->{$column} !== null && $target->{$column} !== '') {
                    $empty = false;
                }
            }
            if (! $empty) {
                continue;
            }
            $source = DB::table('official_document_signatories')
                ->where('document_code', 'enrollment_cert')->where('slot_key', $target->slot_key)->where('is_active', true)->first();
            if ($source === null) {
                continue;
            }
            $values = ['updated_at' => now()];
            foreach ($columns as $column) {
                $values[$column] = $source->{$column};
            }
            DB::table('official_document_signatories')->where('id', $target->id)->update($values);
        }
    }

    public function down(): void
    {
        // The office edits these slots afterwards; a rollback never clears a signatory.
    }
};
