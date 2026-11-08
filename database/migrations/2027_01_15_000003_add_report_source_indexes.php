<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 008: additive indexes on the 005 result tables for the live reports (named lists, top students, per-subject
 * drill-down). No data change; guarded so a second run (or a table that does not exist yet) is a no-op.
 * Column names are the confirmed 005 ones (specs/008-reports-statistics/research.md R11).
 */
return new class extends Migration
{
    private const INDEXES = [
        'enrollment_results' => [
            'idx_rep_enrollment_results_slice' => ['academic_year_id', 'branch_id', 'round', 'outcome', 'percentage'],
            'idx_rep_enrollment_results_source' => ['academic_year_id', 'round', 'source'],
        ],
        'subject_results' => [
            'idx_rep_subject_results_subject' => ['subject_id', 'round', 'outcome'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($indexes as $name => $columns) {
                if (Schema::hasIndex($table, $name) || ! Schema::hasColumns($table, $columns)) {
                    continue;
                }
                Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (array_keys($indexes) as $name) {
                if (Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
                }
            }
        }
    }
};
