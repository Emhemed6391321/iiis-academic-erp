<?php

use App\Services\Safety\AppendOnlyGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 003 / data-model 2.7-2.8 / INTEGRATION 4.1: the yearly enrollment ledger (student_enrollments) and its
 * append-only status-change chain. Structure only. Statuses and sources are plain strings validated in PHP
 * (constitution VIII), every foreign key to an academic record is RESTRICT, nothing is dropped by a rollback and the
 * migration is safe to run again.
 *
 * active_slot is 1 for a live row and NULL once voided, so the unique key (student, year, active_slot) allows
 * void-and-recreate while refusing a second live row for the same student and year.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('student_enrollments')) {
            Schema::create('student_enrollments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('student_id')->constrained('students')->restrictOnDelete();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->foreignId('study_year_id')->constrained('study_years')->restrictOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->string('enrollment_type', 10);
                $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
                $table->string('seat_number', 20)->nullable();
                $table->string('annual_status', 20)->default('ENROLLED');
                $table->string('source', 12);
                $table->foreignId('previous_enrollment_id')->nullable()->constrained('student_enrollments')->restrictOnDelete();
                $table->unsignedTinyInteger('active_slot')->nullable();
                $table->dateTime('voided_at')->nullable();
                $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->text('void_reason')->nullable();
                $table->dateTime('status_changed_at')->nullable();
                $table->boolean('is_exceptional_year')->default(false);
                $table->unsignedBigInteger('created_by_decision_id')->nullable();
                $table->timestamps();

                $table->unique(['student_id', 'academic_year_id', 'active_slot'], 'uq_enrollment_student_year_active');
                $table->unique(['academic_year_id', 'branch_id', 'study_year_id', 'seat_number'], 'uq_enrollment_seat');
                $table->index(['branch_id', 'academic_year_id'], 'idx_enrollments_branch_year');
                $table->index('previous_enrollment_id', 'idx_enrollments_previous');
            });
        }

        if (! Schema::hasTable('enrollment_status_changes')) {
            Schema::create('enrollment_status_changes', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
                $table->string('from_status', 20)->nullable();
                $table->string('to_status', 20);
                $table->text('reason')->nullable();
                $table->foreignId('changed_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('created_at')->nullable();

                $table->index('enrollment_id', 'idx_enrollment_changes_enrollment');
            });
        }

        // Triggers last: the only place with trigger DDL is AppendOnlyGuard (registered in AppServiceProvider).
        app(AppendOnlyGuard::class)->install(['enrollment_status_changes']);
    }

    public function down(): void
    {
        // Additive academic records: kept on rollback (restore the pre-deploy backup instead).
    }
};
