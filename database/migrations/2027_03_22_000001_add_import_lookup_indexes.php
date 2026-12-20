<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the historical import, measured with 49,000 enrollments: the numbering phase looks up every row's open issue, the
 * validator looks up every person by ministry number and reads its rows in person order. Without them each lookup scanned the whole
 * batch or the whole students table. Additive and repeat-safe; no data changes.
 */
return new class extends Migration
{
    private const INDEXES = [
        'import_issues' => ['idx_import_issues_row', ['import_row_id']],
        'import_rows' => ['idx_import_rows_person', ['import_batch_id', 'status', 'identity_key', 'id']],
        'students' => ['idx_students_ministry_student_id', ['ministry_student_id']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => [$name, $columns]) {
            if (Schema::hasTable($table) && ! Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => [$name]) {
            if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
            }
        }
    }
};
