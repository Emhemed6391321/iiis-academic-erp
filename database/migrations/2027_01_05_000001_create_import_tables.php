<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 007 / data-model section 1: staging, review and provenance tables of the historical import.
 *
 * Additive and repeat-safe (hasTable guards); every foreign key restricts deletion; statuses and vocabularies are plain
 * strings validated in PHP (Constitution VIII); nothing here touches an existing table. The tables are empty until a
 * central user uploads a file, and down() refuses while any of them holds a row (an import is rolled back by the
 * rollback command, never by dropping its audit trail).
 */
return new class extends Migration
{
    private const TABLES = [
        'import_runtime_locks', 'import_field_changes', 'import_discrepancies', 'legacy_study_numbers', 'import_code_maps',
        'import_row_keys', 'import_issues', 'import_rows', 'import_batches',
    ];

    public function up(): void
    {
        foreach (['users', 'students', 'student_enrollments', 'academic_years', 'subjects', 'rule_set_versions'] as $required) {
            if (! Schema::hasTable($required)) {
                throw new RuntimeException("ترحيل 007 يحتاج الجدول {$required} (يلزم نشر الميزات 003 و004 و005 قبل الاستيراد).");
            }
        }

        if (! Schema::hasTable('import_batches')) {
            Schema::create('import_batches', function (Blueprint $table): void {
                $table->id();
                $table->string('public_no', 20)->unique();
                $table->string('status', 20); // uploaded|parsing|parsed|validating|validated|needs_review|approved|executing|executed|failed|rejected|rolling_back|rolled_back
                $table->string('template_type', 20); // students|enrollments|marks
                $table->unsignedSmallInteger('template_version')->default(1);
                $table->string('original_file_path')->nullable();
                $table->string('original_file_name')->nullable();
                $table->char('file_sha256', 64)->nullable();
                $table->string('spool_path')->nullable();
                $table->unsignedInteger('rows_total')->default(0);
                $table->text('years_json')->nullable();
                $table->text('result_mode_json')->nullable(); // year => official_with_parallel|computed
                $table->string('phase', 20)->nullable(); // students|legacy|enrollments|marks|results|numbering|discrepancy|done
                $table->unsignedBigInteger('cursor_row_id')->nullable();
                $table->unsignedInteger('committed_count')->default(0);
                $table->unsignedInteger('error_count')->default(0);
                $table->unsignedInteger('warning_count')->default(0);
                $table->foreignId('parent_batch_id')->nullable()->constrained('import_batches')->restrictOnDelete();
                $table->foreignId('uploaded_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('approved_at')->nullable();
                $table->text('approval_note')->nullable();
                $table->dateTime('warnings_ack_at')->nullable();
                $table->text('rejected_reason')->nullable();
                $table->unsignedBigInteger('backup_ledger_id')->nullable();
                $table->string('failed_phase', 20)->nullable();
                $table->text('last_error')->nullable();
                $table->dateTime('started_at')->nullable();
                $table->dateTime('finished_at')->nullable();
                $table->foreignId('rolled_back_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('rolled_back_at')->nullable();
                $table->text('rolled_back_reason')->nullable();
                $table->timestamps();

                $table->index('status', 'idx_import_batches_status');
                $table->index('file_sha256', 'idx_import_batches_sha');
                $table->index(['phase', 'cursor_row_id'], 'idx_import_batches_phase_cursor');
            });
        }

        if (! Schema::hasTable('import_rows')) {
            Schema::create('import_rows', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('import_batch_id')->constrained('import_batches')->restrictOnDelete();
                $table->string('row_type', 20);
                $table->unsignedInteger('file_row_no');
                $table->longText('raw_json');
                $table->char('row_hash', 64)->nullable();
                $table->string('status', 20)->default('pending');
                $table->string('planned_action', 10)->nullable(); // create|link|skip|hold
                $table->string('match_status', 14)->default('none'); // none|exact|needs_review|conflict|resolved
                $table->foreignId('matched_student_id')->nullable()->constrained('students')->restrictOnDelete();
                $table->string('identity_key', 64)->nullable();
                $table->string('live_table', 40)->nullable();
                $table->unsignedBigInteger('live_id')->nullable();
                $table->timestamps();

                $table->unique(['import_batch_id', 'file_row_no'], 'uk_import_rows_file_row');
                $table->index(['import_batch_id', 'status', 'id'], 'idx_import_rows_status');
                $table->index(['import_batch_id', 'row_type', 'id'], 'idx_import_rows_type');
                $table->index('identity_key', 'idx_import_rows_identity');
            });
        }

        if (! Schema::hasTable('import_issues')) {
            Schema::create('import_issues', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('import_batch_id')->constrained('import_batches')->restrictOnDelete();
                $table->foreignId('import_row_id')->nullable()->constrained('import_rows')->restrictOnDelete();
                $table->string('column_name', 80)->nullable();
                $table->string('code', 40);
                $table->string('severity', 10); // blocker|warning
                $table->text('message_ar')->nullable();
                $table->text('value')->nullable();
                $table->dateTime('resolved_at')->nullable();
                $table->timestamps();

                $table->index(['import_batch_id', 'severity', 'code'], 'idx_import_issues_severity');
            });
        }

        if (! Schema::hasTable('import_row_keys')) {
            // Per-batch scratch table for duplicate detection; emptied after validation.
            Schema::create('import_row_keys', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('import_batch_id')->constrained('import_batches')->restrictOnDelete();
                $table->char('natural_key', 64);
                $table->unsignedBigInteger('import_row_id');

                $table->unique(['import_batch_id', 'natural_key'], 'uk_import_row_keys');
            });
        }

        if (! Schema::hasTable('import_code_maps')) {
            Schema::create('import_code_maps', function (Blueprint $table): void {
                $table->id();
                $table->string('map_type', 20); // branch|subject|enrollment_type|gender|section|year
                $table->string('external_code', 20)->nullable();
                $table->string('historical_name')->nullable();
                // Plain reference, no foreign key: a code-table line only SCOPES a code to a year and must never stop a year from being removed.
                $table->unsignedBigInteger('academic_year_id')->nullable();
                $table->string('target_type', 30)->nullable();
                $table->unsignedBigInteger('target_id')->nullable();
                $table->string('internal_code', 30)->nullable(); // H-xxxxx for subjects that exist only in old files
                $table->unsignedSmallInteger('hijri_year')->nullable();
                $table->unsignedSmallInteger('gregorian_year')->nullable();
                $table->boolean('is_active')->default(true);
                $table->text('note')->nullable();
                $table->timestamps();

                $table->unique(['map_type', 'external_code', 'academic_year_id'], 'uk_import_code_maps');
                $table->index(['map_type', 'is_active'], 'idx_import_code_maps_type');
            });
        }

        if (! Schema::hasTable('legacy_study_numbers')) {
            Schema::create('legacy_study_numbers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('student_id')->constrained('students')->restrictOnDelete();
                $table->string('number', 30); // text: the leading zeros are part of the number
                $table->string('format', 8)->nullable(); // 9|8|other
                $table->string('source', 10)->default('import'); // import|manual
                $table->foreignId('first_seen_year_id')->nullable()->constrained('academic_years')->restrictOnDelete();
                $table->foreignId('import_batch_id')->nullable()->constrained('import_batches')->restrictOnDelete();
                $table->unsignedBigInteger('import_row_id')->nullable()->unique('uk_legacy_study_numbers_row');
                $table->dateTime('import_voided_at')->nullable();
                $table->timestamps();

                $table->unique(['student_id', 'number'], 'uk_legacy_study_numbers_student_number');
                $table->index('number', 'idx_legacy_study_numbers_number');
            });
        }

        if (! Schema::hasTable('import_discrepancies')) {
            Schema::create('import_discrepancies', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('import_batch_id')->constrained('import_batches')->restrictOnDelete();
                $table->foreignId('student_enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
                $table->foreignId('subject_id')->nullable()->constrained('subjects')->restrictOnDelete();
                $table->string('kind', 30);
                $table->string('official_value')->nullable();
                $table->string('computed_value')->nullable();
                $table->foreignId('rule_set_version_id')->nullable()->constrained('rule_set_versions')->restrictOnDelete();
                $table->string('review_status', 20)->default('open'); // open|accepted_official|escalated
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('reviewed_at')->nullable();
                $table->text('note')->nullable();
                $table->timestamps();

                $table->index(['import_batch_id', 'review_status', 'kind'], 'idx_import_discrepancies_review');
            });
        }

        if (! Schema::hasTable('import_field_changes')) {
            Schema::create('import_field_changes', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('import_batch_id')->constrained('import_batches')->restrictOnDelete();
                $table->foreignId('import_row_id')->nullable()->constrained('import_rows')->restrictOnDelete();
                $table->foreignId('student_id')->constrained('students')->restrictOnDelete();
                $table->string('field', 60);
                $table->text('old_value')->nullable();
                $table->text('new_value')->nullable();
                $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('reverted_at')->nullable();
                $table->boolean('revert_conflict')->default(false);
                $table->timestamps();

                $table->index(['import_batch_id', 'student_id'], 'idx_import_field_changes_student');
            });
        }

        if (! Schema::hasTable('import_runtime_locks')) {
            Schema::create('import_runtime_locks', function (Blueprint $table): void {
                $table->string('key', 20)->primary();
                $table->string('token', 64)->nullable();
                $table->unsignedBigInteger('batch_id')->nullable();
                $table->dateTime('heartbeat_at')->nullable();
                $table->string('holder', 60)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع عن ترحيل الاستيراد: الجدول {$table} يحوي بيانات (يتم التراجع عن الدفعات بأمر الاستيراد لا بحذف الجداول).");
            }
        }
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }
};
