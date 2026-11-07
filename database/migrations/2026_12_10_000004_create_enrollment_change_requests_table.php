<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 005 / data-model: enrollment change requests (exceptional year, suspension, resume, withdrawal, next-year type
 * change). Two unique keys keep the rules true on any database:
 *  - open_key = "{student_id}:{type}" while the request is SUGGESTED, PENDING_HQ or APPROVED (NULL afterwards): no duplicate
 *    open request of a type per student;
 *  - suspension_once_key = student_id for a SUSPENSION that is neither REJECTED nor CANCELLED: one suspension ever.
 * administrative_request_id is NULL only while the row is SUGGESTED (an automatic suggestion has no HQ request yet).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('enrollment_change_requests')) {
            return;
        }

        Schema::create('enrollment_change_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('request_number', 20)->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('student_id')->constrained('students')->restrictOnDelete();
            $table->foreignId('enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
            $table->string('type', 20); // EXCEPTIONAL_YEAR | SUSPENSION | RESUME | WITHDRAWAL | TYPE_CHANGE
            $table->string('origin', 16)->default('MANUAL'); // MANUAL | AUTO_SUGGESTED
            $table->string('status', 12)->default('SUGGESTED'); // SUGGESTED | PENDING_HQ | APPROVED | APPLIED | REJECTED | CANCELLED
            $table->json('payload')->nullable();
            $table->foreignId('administrative_request_id')->nullable()->constrained('administrative_requests')->restrictOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('branch_head_applied_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('branch_head_applied_at')->nullable();
            $table->dateTime('applied_at')->nullable();
            $table->foreignId('resulting_enrollment_id')->nullable()->constrained('student_enrollments')->restrictOnDelete();
            $table->string('open_key', 40)->nullable();
            $table->unsignedBigInteger('suspension_once_key')->nullable();
            $table->timestamps();

            $table->unique('open_key', 'uk_change_open');
            $table->unique('suspension_once_key', 'uk_change_suspension_once');
            $table->index(['branch_id', 'status'], 'idx_change_branch_status');
            $table->index('enrollment_id', 'idx_change_enrollment');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('enrollment_change_requests') && DB::table('enrollment_change_requests')->exists()) {
            throw new RuntimeException('لا يمكن التراجع: الجدول enrollment_change_requests يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.');
        }
        Schema::dropIfExists('enrollment_change_requests');
    }
};
