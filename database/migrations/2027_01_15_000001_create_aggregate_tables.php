<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 008 / data-model: DERIVED aggregate tables, rebuildable from ResultsReadModel at any time (never an academic
 * record). Additive and repeat-safe (hasTable guards); every foreign key restricts deletion; statuses are plain strings
 * validated in PHP (Constitution VIII). Rebuilds upsert and zero stale keys: no row is ever deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('aggregate_slices')) {
            Schema::create('aggregate_slices', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('study_level_id')->constrained('study_years')->restrictOnDelete();
                $table->string('round', 16);
                $table->string('approval_state', 14)->default('NONE'); // APPROVED | PRELIMINARY | NONE
                $table->unsignedInteger('generation')->default(0);
                $table->string('source_fingerprint', 64)->nullable();
                $table->boolean('is_partial')->default(false);
                $table->dateTime('built_at')->nullable();
                $table->foreignId('built_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->string('status', 12)->default('STALE'); // OK | STALE | BUILDING | FAILED
                $table->text('error')->nullable();
                $table->timestamps();

                $table->unique(['academic_year_id', 'branch_id', 'study_level_id', 'round'], 'uk_aggregate_slice');
                $table->index(['status'], 'idx_aggregate_slice_status');
            });
        }

        if (! Schema::hasTable('result_aggregates')) {
            Schema::create('result_aggregates', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('slice_id')->constrained('aggregate_slices')->restrictOnDelete();
                $table->unsignedBigInteger('academic_year_id');
                $table->unsignedBigInteger('branch_id');
                $table->unsignedBigInteger('study_level_id');
                $table->string('round', 16);
                $table->string('approval_state', 14);
                $table->string('gender', 8);
                $table->string('enrollment_type', 12);
                $table->boolean('is_blind')->default(false);
                $table->string('band_code', 32)->default('NONE');
                $table->string('outcome', 20);
                $table->unsignedInteger('students_count')->default(0);
                $table->decimal('sum_percentage', 14, 4)->default(0);
                $table->decimal('sum_exam_total', 14, 2)->default(0);
                $table->timestamps();

                $table->unique(['slice_id', 'gender', 'enrollment_type', 'is_blind', 'band_code', 'outcome'], 'uk_result_aggregate');
                $table->index(['academic_year_id', 'approval_state', 'branch_id', 'study_level_id', 'round'], 'idx_result_aggregate_scope');
                $table->index(['branch_id', 'academic_year_id'], 'idx_result_aggregate_branch_year');
            });
        }

        if (! Schema::hasTable('subject_result_aggregates')) {
            Schema::create('subject_result_aggregates', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('slice_id')->constrained('aggregate_slices')->restrictOnDelete();
                $table->unsignedBigInteger('academic_year_id');
                $table->unsignedBigInteger('branch_id');
                $table->unsignedBigInteger('study_level_id');
                $table->string('round', 16);
                $table->string('approval_state', 14);
                $table->foreignId('subject_id')->constrained('subjects')->restrictOnDelete();
                $table->string('gender', 8);
                $table->string('enrollment_type', 12);
                $table->unsignedInteger('entered_count')->default(0);
                $table->unsignedInteger('passed_count')->default(0);
                $table->unsignedInteger('failed_count')->default(0);
                $table->unsignedInteger('absent_count')->default(0);
                $table->unsignedInteger('absent_excused_count')->default(0);
                $table->decimal('sum_mark_pct', 14, 4)->default(0);
                $table->timestamps();

                $table->unique(['slice_id', 'subject_id', 'gender', 'enrollment_type'], 'uk_subject_result_aggregate');
                $table->index(['academic_year_id', 'subject_id', 'approval_state'], 'idx_subject_aggregate_subject');
                $table->index(['branch_id', 'academic_year_id', 'study_level_id'], 'idx_subject_aggregate_branch');
            });
        }
    }

    public function down(): void
    {
        foreach (['subject_result_aggregates', 'result_aggregates', 'aggregate_slices'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع: الجدول {$table} يحتوي بيانات. تُعاد بناؤه بالأمر reports:rebuild-aggregates أو تُستعاد النسخة الاحتياطية.");
            }
        }
        Schema::dropIfExists('subject_result_aggregates');
        Schema::dropIfExists('result_aggregates');
        Schema::dropIfExists('aggregate_slices');
    }
};
