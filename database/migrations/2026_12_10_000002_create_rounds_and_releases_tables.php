<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 005 / data-model: round assignments (second round, special exam, supplementary) and the release state machine
 * NONE -> BRANCH_READY -> CENTRAL_APPROVED -> ANNOUNCED (forward only, enforced in PHP). Additive, repeat-safe, restrictive.
 * Assignments are cancelled (status CANCELLED), never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('round_assignments')) {
            Schema::create('round_assignments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->string('round', 12); // SECOND | SPECIAL | SUPPLEMENTARY
                $table->string('reason', 24); // FAILED | EXCUSED_ABSENCE | POLICY_SUPPLEMENTARY
                $table->string('status', 12)->default('PROPOSED'); // PROPOSED | CONFIRMED | CANCELLED
                $table->foreignId('source_result_id')->nullable()->constrained('enrollment_results')->restrictOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete(); // NULL = proposed by the system
                $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('confirmed_at')->nullable();
                $table->text('cancelled_reason')->nullable();
                $table->timestamps();

                $table->unique(['enrollment_id', 'round'], 'uk_round_assignment');
                $table->index(['branch_id', 'academic_year_id', 'status'], 'idx_round_assignment_branch_year');
            });
        }

        if (! Schema::hasTable('round_assignment_subjects')) {
            Schema::create('round_assignment_subjects', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('round_assignment_id')->constrained('round_assignments')->restrictOnDelete();
                $table->foreignId('subject_id')->constrained('subjects')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['round_assignment_id', 'subject_id'], 'uk_round_assignment_subject');
            });
        }

        if (! Schema::hasTable('result_releases')) {
            Schema::create('result_releases', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->string('round', 12);
                $table->string('state', 16)->default('NONE'); // NONE | BRANCH_READY | CENTRAL_APPROVED | ANNOUNCED
                $table->dateTime('branch_ready_at')->nullable();
                $table->foreignId('branch_ready_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('observations_closed_at')->nullable();
                $table->foreignId('observations_closed_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('central_approved_at')->nullable();
                $table->foreignId('central_approved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('administrative_decision_id')->nullable()->constrained('administrative_decisions')->restrictOnDelete();
                $table->foreignId('rule_set_version_id')->nullable()->constrained('rule_set_versions')->restrictOnDelete(); // frozen at central approval
                $table->dateTime('announced_at')->nullable();
                $table->foreignId('announced_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('appeal_deadline_at')->nullable();
                $table->unsignedSmallInteger('appeal_days_snapshot')->nullable();
                $table->unsignedSmallInteger('appeal_max_subjects_snapshot')->nullable();
                $table->timestamps();

                $table->unique(['branch_id', 'academic_year_id', 'round'], 'uk_release');
                $table->index(['academic_year_id', 'state'], 'idx_release_year_state');
            });
        }
    }

    public function down(): void
    {
        foreach (['result_releases', 'round_assignment_subjects', 'round_assignments'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع: الجدول {$table} يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.");
            }
        }
        Schema::dropIfExists('result_releases');
        Schema::dropIfExists('round_assignment_subjects');
        Schema::dropIfExists('round_assignments');
    }
};
