<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * import_voided_at is NULL on almost every row, but SQLite (no statistics) believed «import_voided_at IS NULL» was selective and used
 * its index instead of the right one: opening one mark sheet walked the marks of every year (80 ms instead of 1.4 ms with 416,000
 * marks). The index now holds the voided rows only, so it cannot answer IS NULL. Approving a sheet
 * also looks for the same subject in other branches, which read every mark for lack of an index on the sheets (85 ms, now 7.5 ms).
 * Repeat-safe; no data changes.
 */
return new class extends Migration
{
    private const TABLES = ['students', 'student_enrollments', 'mark_sheets', 'marks', 'enrollment_results', 'subject_results'];

    private const SUBJECT_INDEX = 'idx_sheet_year_subject';

    public function up(): void
    {
        $this->rebuild(' where "import_voided_at" is not null');
        if (Schema::hasTable('mark_sheets') && ! Schema::hasIndex('mark_sheets', self::SUBJECT_INDEX)) {
            Schema::table('mark_sheets', fn (Blueprint $t) => $t->index(['academic_year_id', 'study_level_id', 'subject_id', 'period_key', 'round'], self::SUBJECT_INDEX));
        }
    }

    public function down(): void
    {
        $this->rebuild('');
        if (Schema::hasTable('mark_sheets') && Schema::hasIndex('mark_sheets', self::SUBJECT_INDEX)) {
            Schema::table('mark_sheets', fn (Blueprint $t) => $t->dropIndex(self::SUBJECT_INDEX));
        }
    }

    private function rebuild(string $where): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'import_voided_at')) {
                continue;
            }
            // same name: migration 2027_01_05_000002 keeps finding its index and never adds the wide one again
            $index = "idx_{$table}_import_voided";
            DB::statement("drop index if exists \"{$index}\"");
            DB::statement("create index \"{$index}\" on \"{$table}\" (\"import_voided_at\"){$where}");
        }
    }
};
