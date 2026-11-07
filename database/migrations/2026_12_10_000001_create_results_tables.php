<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 005 / data-model: derived, recomputable results. Nothing here is typed by a person (Principle V): both tables
 * are written by the computation service from approved 004 marks and the 003 rule engine.
 *
 * Additive and repeat-safe (hasTable guards); every foreign key restricts deletion; statuses are plain strings validated
 * in PHP (Constitution VIII). rule_set_version_id, engine_version and inputs_hash are NULLABLE and `source` defaults to
 * COMPUTED because feature 007 stores imported official results as issued (IMPORTED_OFFICIAL, Q-007a).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subject_results')) {
            Schema::create('subject_results', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
                $table->foreignId('subject_id')->constrained('subjects')->restrictOnDelete();
                $table->string('round', 12);
                $table->foreignId('rule_set_version_id')->nullable()->constrained('rule_set_versions')->restrictOnDelete();
                $table->string('engine_version', 20)->nullable();
                $table->char('inputs_hash', 64)->nullable();
                $table->string('source', 20)->default('COMPUTED');
                $table->string('state', 12)->default('COMPUTED');
                $table->string('outcome', 16);
                $table->json('detail')->nullable();
                $table->dateTime('computed_at')->nullable();
                $table->timestamps();

                $table->unique(['enrollment_id', 'subject_id', 'round'], 'uk_subject_result');
                $table->index(['branch_id', 'round', 'outcome'], 'idx_subject_result_branch_round');
            });
        }

        if (! Schema::hasTable('enrollment_results')) {
            Schema::create('enrollment_results', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->foreignId('enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
                $table->string('round', 12); // FIRST | SECOND | SPECIAL | SUPPLEMENTARY | FINAL (the consolidated row used by rollover)
                $table->foreignId('rule_set_version_id')->nullable()->constrained('rule_set_versions')->restrictOnDelete();
                $table->string('engine_version', 20)->nullable();
                $table->char('inputs_hash', 64)->nullable();
                $table->string('source', 20)->default('COMPUTED');
                $table->string('state', 12)->default('COMPUTED');
                $table->string('outcome', 16);
                $table->unsignedInteger('unexcused_absences')->default(0);
                $table->decimal('percentage', 5, 2)->nullable();
                $table->string('grade_band', 32)->nullable();
                $table->json('detail')->nullable();
                $table->json('missing_subjects')->nullable();
                $table->dateTime('computed_at')->nullable();
                $table->timestamps();

                $table->unique(['enrollment_id', 'round'], 'uk_enrollment_result');
                $table->index(['branch_id', 'academic_year_id', 'outcome'], 'idx_enrollment_result_branch_year');
            });
        }
    }

    public function down(): void
    {
        foreach (['enrollment_results', 'subject_results'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع: الجدول {$table} يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.");
            }
        }
        Schema::dropIfExists('enrollment_results');
        Schema::dropIfExists('subject_results');
    }
};
