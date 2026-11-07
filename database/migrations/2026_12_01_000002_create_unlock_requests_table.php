<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 004 / data-model: single-cell unlock requests. The request type GRADE_UNLOCK is a string constant registered in
 * config/admin_requests.php (no schema change). open_key equals mark_id while a request is PENDING or APPROVED and is
 * NULL afterwards, so the unique key uk_unlock_open allows at most one open request per cell on any database.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('unlock_requests')) {
            Schema::create('unlock_requests', function (Blueprint $table): void {
                $table->id();
                $table->string('request_number', 20)->unique();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('mark_sheet_id')->constrained('mark_sheets')->restrictOnDelete();
                $table->foreignId('mark_id')->constrained('marks')->restrictOnDelete();
                $table->foreignId('enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
                $table->foreignId('subject_id')->constrained('subjects')->restrictOnDelete();
                $table->decimal('current_value', 6, 2)->nullable();
                $table->string('current_status', 18)->nullable();
                $table->decimal('requested_value', 6, 2)->nullable();
                $table->string('requested_status', 18)->nullable();
                $table->text('reason');
                $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
                $table->string('status', 12)->default('PENDING');
                $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('decided_at')->nullable();
                $table->text('decision_notes')->nullable();
                $table->foreignId('administrative_request_id')->nullable()->constrained('administrative_requests')->restrictOnDelete();
                $table->string('origin_type', 16)->default('BRANCH');
                $table->unsignedBigInteger('origin_id')->nullable();
                $table->unsignedBigInteger('open_key')->nullable();
                $table->dateTime('consumed_at')->nullable();
                $table->timestamps();

                $table->unique('open_key', 'uk_unlock_open');
                $table->index(['branch_id', 'status'], 'idx_unlock_branch_status');
                $table->index('status', 'idx_unlock_status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('unlock_requests') && DB::table('unlock_requests')->exists()) {
            throw new RuntimeException('لا يمكن التراجع: الجدول unlock_requests يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.');
        }
        Schema::dropIfExists('unlock_requests');
    }
};
