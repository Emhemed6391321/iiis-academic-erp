<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Decision M-6 (INTEGRATION 14): the cap of ONE periodic assessment of grade 3 is a per-subject, per-year rule field
 * set by the head of studies and exams. Additive and guarded: a nullable decimal column, no data is read or changed,
 * every existing rule keeps NULL (= fall back to the coursework maximum, with a validator warning). A NULL cap is
 * left out of the snapshot content, so every stored snapshot hash stays valid. The legacy grade tables are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subject_rules') && ! Schema::hasColumn('subject_rules', 'max_period')) {
            Schema::table('subject_rules', function (Blueprint $table): void {
                $table->decimal('max_period', 7, 2)->nullable()->after('max_exam');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('subject_rules') && Schema::hasColumn('subject_rules', 'max_period')) {
            Schema::table('subject_rules', function (Blueprint $table): void {
                $table->dropColumn('max_period');
            });
        }
    }
};
