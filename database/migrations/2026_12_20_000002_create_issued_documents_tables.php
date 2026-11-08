<?php

use App\Services\Safety\AppendOnlyGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 006 / data-model: the archive of issued official documents, their immutable snapshots and their append-only events.
 * document_verifications is NOT touched (legacy documents keep verifying). hash_signature is nullable because the HMAC is only
 * known after the file and the snapshot exist (the row is created ISSUING first, contracts/services.md). Trigger DDL lives in
 * AppendOnlyGuard only (registered in AppServiceProvider).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('issued_documents')) {
            Schema::create('issued_documents', function (Blueprint $table): void {
                $table->id();
                $table->string('document_uuid', 36)->unique();
                $table->foreignId('document_type_id')->constrained('document_types')->restrictOnDelete();
                $table->unsignedSmallInteger('serial_year');
                $table->unsignedInteger('serial_no');
                $table->string('serial_label', 40)->unique();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('student_id')->constrained('students')->restrictOnDelete();
                $table->foreignId('enrollment_id')->nullable()->constrained('student_enrollments')->restrictOnDelete();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->string('round', 16)->nullable();
                $table->string('status', 20); // ISSUING | PENDING_CENTRAL | VALID | REVOKED | REISSUED | VOID
                $table->foreignId('supersedes_id')->nullable()->constrained('issued_documents')->restrictOnDelete();
                $table->string('result_label', 80)->nullable();
                $table->string('file_path', 255)->nullable();
                $table->string('file_sha256', 64)->nullable();
                $table->unsignedInteger('file_size')->nullable();
                $table->string('hash_signature', 64)->nullable();
                $table->foreignId('issued_by')->constrained('users')->restrictOnDelete();
                $table->dateTime('issued_at');
                $table->foreignId('approved_central_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('approved_central_at')->nullable();
                $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('revoked_at')->nullable();
                $table->text('revoke_reason')->nullable();
                $table->dateTime('source_changed_at')->nullable();
                $table->unsignedInteger('print_count')->default(0);
                $table->timestamps();

                $table->unique(['document_type_id', 'serial_year', 'serial_no'], 'uq_issued_serial');
                $table->index(['student_id', 'document_type_id', 'status'], 'idx_issued_student_type');
                $table->index(['branch_id', 'document_type_id', 'issued_at'], 'idx_issued_branch_type');
                $table->index('status', 'idx_issued_status');
            });
        }

        if (! Schema::hasTable('issued_document_snapshots')) {
            Schema::create('issued_document_snapshots', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('issued_document_id')->unique()->constrained('issued_documents')->restrictOnDelete();
                $table->longText('payload'); // JSON of the displayed data
                $table->json('signatories');
                $table->unsignedBigInteger('template_id');
                $table->unsignedInteger('template_version');
                $table->json('template_config');
                $table->unsignedBigInteger('rule_set_version_id')->nullable();
                $table->string('renderer', 12); // mpdf | html
                $table->string('renderer_version', 40)->nullable();
                $table->string('payload_sha256', 64);
                $table->dateTime('created_at');
            });
        }

        if (! Schema::hasTable('issued_document_events')) {
            Schema::create('issued_document_events', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('issued_document_id')->constrained('issued_documents')->restrictOnDelete();
                $table->string('event', 24); // ISSUED PRINTED DOWNLOADED CENTRAL_APPROVED REISSUED REVOKED VOIDED SOURCE_CHANGED INTEGRITY_FAILED
                $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->text('reason')->nullable();
                $table->string('request_no', 40)->nullable();
                $table->json('meta')->nullable();
                $table->unsignedBigInteger('audit_entry_id')->nullable();
                $table->dateTime('created_at');

                $table->index(['issued_document_id', 'created_at'], 'idx_doc_events_doc_time');
            });
        }

        app(AppendOnlyGuard::class)->install(['issued_document_snapshots', 'issued_document_events']);
    }

    public function down(): void
    {
        foreach (['issued_document_events', 'issued_document_snapshots', 'issued_documents'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع: الجدول {$table} يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.");
            }
        }
        app(AppendOnlyGuard::class)->remove(['issued_document_snapshots', 'issued_document_events']);
        Schema::dropIfExists('issued_document_events');
        Schema::dropIfExists('issued_document_snapshots');
        Schema::dropIfExists('issued_documents');
    }
};
