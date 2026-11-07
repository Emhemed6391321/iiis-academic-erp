<?php

use App\Services\Safety\AppendOnlyGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 004 / data-model: mark sheets, the raw marks inside them and the append-only approval events.
 * Additive and repeat-safe (hasTable guards); every foreign key restricts deletion; statuses are plain strings validated
 * in PHP (Constitution VIII); no derived value (total, percentage, band, result) is ever stored.
 *
 * marks.unlock_request_id and mark_approval_events.unlock_request_id point at unlock_requests, which is created by the
 * next migration (unlock_requests itself points back at marks). The columns are created here without a database
 * foreign key: the pairing is enforced by UnlockRequestService and by the unique key uk_unlock_open.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mark_sheets')) {
            Schema::create('mark_sheets', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->foreignId('study_level_id')->constrained('study_years')->restrictOnDelete();
                $table->foreignId('subject_id')->constrained('subjects')->restrictOnDelete();
                $table->string('period_key', 30);
                $table->foreignId('operational_window_id')->nullable()->constrained('operational_windows')->restrictOnDelete();
                $table->string('source', 10)->default('ENTRY');
                $table->string('round', 12)->default('FIRST');
                $table->string('component', 14);
                $table->foreignId('rule_set_version_id')->nullable()->constrained('rule_set_versions')->restrictOnDelete();
                $table->boolean('requires_central')->default(false);
                $table->string('status', 20)->default('draft');
                $table->string('teacher_name', 120)->nullable();
                $table->foreignId('branch_approved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('branch_approved_at')->nullable();
                $table->foreignId('central_approved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('central_approved_at')->nullable();
                $table->foreignId('returned_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('returned_at')->nullable();
                $table->text('return_reason')->nullable();
                $table->boolean('reapproval')->default(false);
                $table->unsignedInteger('version')->default(1);
                $table->timestamps();

                $table->unique(['branch_id', 'academic_year_id', 'study_level_id', 'subject_id', 'period_key', 'round'], 'uk_sheet');
                $table->index(['status', 'requires_central'], 'idx_sheet_queue');
                $table->index(['branch_id', 'academic_year_id', 'status'], 'idx_sheet_branch_year_status');
            });
        }

        if (! Schema::hasTable('marks')) {
            Schema::create('marks', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('mark_sheet_id')->constrained('mark_sheets')->restrictOnDelete();
                $table->foreignId('enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->decimal('raw_value', 6, 2)->nullable();
                $table->string('entry_status', 18)->default('EMPTY');
                $table->boolean('is_required')->default(true);
                $table->decimal('max_value', 6, 2)->nullable();
                $table->decimal('min_value', 6, 2)->nullable();
                $table->string('roster_state', 10)->default('ACTIVE');
                $table->unsignedBigInteger('unlock_request_id')->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->char('last_batch_uuid', 36)->nullable();
                $table->foreignId('entered_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['mark_sheet_id', 'enrollment_id'], 'uk_mark');
                $table->index('enrollment_id', 'idx_mark_enrollment');
                $table->index(['branch_id', 'mark_sheet_id'], 'idx_mark_branch_sheet');
                $table->index('unlock_request_id', 'idx_mark_unlock');
            });
        }

        if (! Schema::hasTable('mark_approval_events')) {
            Schema::create('mark_approval_events', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('mark_sheet_id')->constrained('mark_sheets')->restrictOnDelete();
                $table->string('action', 16);
                $table->string('from_status', 20)->nullable();
                $table->string('to_status', 20)->nullable();
                $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $table->text('note')->nullable();
                $table->unsignedBigInteger('unlock_request_id')->nullable();
                $table->dateTime('created_at')->nullable();

                $table->index(['mark_sheet_id', 'id'], 'idx_mark_event_sheet');
            });
        }

        // Triggers last: the only place with trigger DDL is AppendOnlyGuard (registered in AppServiceProvider).
        app(AppendOnlyGuard::class)->install(['mark_approval_events']);
    }

    public function down(): void
    {
        foreach (['mark_approval_events', 'marks', 'mark_sheets'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع: الجدول {$table} يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.");
            }
        }
        app(AppendOnlyGuard::class)->remove(['mark_approval_events']);
        Schema::dropIfExists('mark_approval_events');
        Schema::dropIfExists('marks');
        Schema::dropIfExists('mark_sheets');
    }
};
