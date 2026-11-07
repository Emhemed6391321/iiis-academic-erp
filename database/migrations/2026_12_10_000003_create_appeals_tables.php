<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 005 / data-model: appeals (طعون) against announced results. open_key is enrollment_id * 10 + a round index while
 * the appeal is not DECIDED and NULL afterwards, so the unique key uk_appeal_open allows one open appeal per enrollment and
 * round on any database. appeal_subjects.unlock_request_id points at 004's single-cell unlock requests.
 * report_file_id is a plain id of the encrypted vault (the vault keeps no table of its own): no foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('appeals')) {
            Schema::create('appeals', function (Blueprint $table): void {
                $table->id();
                $table->string('appeal_number', 20)->unique();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
                $table->foreignId('release_id')->constrained('result_releases')->restrictOnDelete();
                $table->string('round', 12);
                $table->foreignId('filed_by')->constrained('users')->restrictOnDelete();
                $table->dateTime('filed_at');
                $table->dateTime('deadline_at')->nullable();
                $table->string('status', 12)->default('FILED'); // FILED | UNDER_REVIEW | ESCALATED | DECIDED
                $table->text('branch_report')->nullable();
                $table->unsignedBigInteger('report_file_id')->nullable();
                $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('decided_at')->nullable();
                $table->text('decision_notes')->nullable();
                $table->unsignedBigInteger('open_key')->nullable();
                $table->timestamps();

                $table->unique('open_key', 'uk_appeal_open');
                $table->index(['branch_id', 'status'], 'idx_appeal_branch_status');
                $table->index('enrollment_id', 'idx_appeal_enrollment');
            });
        }

        if (! Schema::hasTable('appeal_subjects')) {
            Schema::create('appeal_subjects', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('appeal_id')->constrained('appeals')->restrictOnDelete();
                $table->foreignId('subject_id')->constrained('subjects')->restrictOnDelete();
                $table->decimal('recorded_mark_snapshot', 6, 2)->nullable();
                $table->decimal('inside_paper_value', 6, 2)->nullable();
                $table->decimal('outside_paper_value', 6, 2)->nullable();
                $table->decimal('teacher_sheet_value', 6, 2)->nullable();
                $table->string('review_outcome', 12)->default('PENDING'); // PENDING | CONFIRMED | CORRECTION
                $table->decimal('corrected_value', 6, 2)->nullable();
                $table->foreignId('unlock_request_id')->nullable()->constrained('unlock_requests')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['appeal_id', 'subject_id'], 'uk_appeal_subject');
            });
        }
    }

    public function down(): void
    {
        foreach (['appeal_subjects', 'appeals'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع: الجدول {$table} يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.");
            }
        }
        Schema::dropIfExists('appeal_subjects');
        Schema::dropIfExists('appeals');
    }
};
