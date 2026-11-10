<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client decision 2026-11-10: the pass criteria of the second round are rule values of each subject, per year, level and enrollment
 * type. NULL means the first-round criteria apply, so nothing changes until the head of studies enters a value.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subject_rules')) {
            return;
        }
        Schema::table('subject_rules', function (Blueprint $table): void {
            if (! Schema::hasColumn('subject_rules', 'second_round_min_mark')) {
                $table->decimal('second_round_min_mark', 7, 2)->nullable()->after('second_round_max_exam');
            }
            if (! Schema::hasColumn('subject_rules', 'second_round_exam_min')) {
                $table->decimal('second_round_exam_min', 7, 2)->nullable()->after('second_round_min_mark');
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('subject_rules', 'second_round_exam_min')) {
            Schema::table('subject_rules', fn (Blueprint $table) => $table->dropColumn(['second_round_min_mark', 'second_round_exam_min']));
        }
    }
};
