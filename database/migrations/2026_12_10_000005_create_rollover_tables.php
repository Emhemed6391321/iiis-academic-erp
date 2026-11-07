<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 005 / data-model: insert-only yearly rollover. One run per (branch, from year, to year); one item per source
 * enrollment, and a target enrollment can belong to one item only, so a repeated or resumed run can never create a second
 * follow-up enrollment. source_fingerprint hashes the immutable source fields at plan time (student, year, level, type,
 * branch) so a changed source is detected before anything is written.
 * backup_ref points at the verified backup record used as the precondition (plain id: the ledger may be pruned).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rollover_runs')) {
            Schema::create('rollover_runs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('from_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->foreignId('to_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->string('status', 24)->default('PLANNED'); // PLANNED | RUNNING | PAUSED | COMPLETED | COMPLETED_WITH_ERRORS | CANCELLED | REVERTED
                $table->dateTime('window_start_at')->nullable();
                $table->dateTime('deadline_at')->nullable();
                $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('administrative_decision_id')->nullable()->constrained('administrative_decisions')->restrictOnDelete();
                $table->unsignedBigInteger('backup_ref')->nullable();
                $table->char('backup_sha256', 64)->nullable();
                $table->dateTime('backup_verified_at')->nullable();
                $table->json('plan_summary')->nullable();
                $table->json('reconciliation')->nullable();
                $table->dateTime('last_warned_at')->nullable();
                $table->dateTime('started_at')->nullable();
                $table->dateTime('completed_at')->nullable();
                $table->timestamps();

                $table->unique(['branch_id', 'from_year_id', 'to_year_id'], 'uk_rollover_run');
                $table->index('status', 'idx_rollover_run_status');
            });
        }

        if (! Schema::hasTable('rollover_items')) {
            Schema::create('rollover_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('run_id')->constrained('rollover_runs')->restrictOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('source_enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
                $table->string('outcome', 16);
                $table->string('status', 12)->default('PENDING'); // PENDING | DONE | ERROR | SKIPPED | REVERTED
                $table->string('block_reason', 64)->nullable();
                $table->foreignId('target_enrollment_id')->nullable()->constrained('student_enrollments')->restrictOnDelete();
                $table->char('source_fingerprint', 64);
                $table->text('error')->nullable();
                $table->dateTime('processed_at')->nullable();
                $table->timestamps();

                $table->unique('source_enrollment_id', 'uk_rollover_item_source');
                $table->unique('target_enrollment_id', 'uk_rollover_item_target');
                $table->index(['run_id', 'status'], 'idx_rollover_item_run_status');
            });
        }
    }

    public function down(): void
    {
        foreach (['rollover_items', 'rollover_runs'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع: الجدول {$table} يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.");
            }
        }
        Schema::dropIfExists('rollover_items');
        Schema::dropIfExists('rollover_runs');
    }
};
