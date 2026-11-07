<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 004 / data-model: seat-number patterns and issued seat numbers (authoritative; student_enrollments.seat_number
 * is only a mirror written by the generator) and the central-only confidential numbers.
 *
 * seat_numbers.branch_id is the branch of the student's enrollment (it carries the branch scope and lets a branch read
 * the central diploma seats of its own students); branch_key is the uniqueness key of the numbering space
 * (branch id for BRANCH scope, 0 for CENTRAL). confidential_numbers has no branch scope on purpose.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('seat_number_patterns')) {
            Schema::create('seat_number_patterns', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->string('scope', 10);
                $table->string('pattern', 80);
                $table->string('sort_mode', 16)->default('NAME_ALPHA');
                $table->dateTime('locked_at')->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['academic_year_id', 'scope'], 'uk_seat_pattern');
            });
        }

        if (! Schema::hasTable('seat_numbers')) {
            Schema::create('seat_numbers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->string('scope', 10);
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->unsignedInteger('branch_key');
                $table->foreignId('study_level_id')->constrained('study_years')->restrictOnDelete();
                $table->foreignId('enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
                $table->unsignedInteger('sequence');
                $table->string('seat_number', 30);
                $table->foreignId('issued_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('issued_at')->nullable();
                $table->dateTime('sent_to_branch_at')->nullable();
                $table->timestamps();

                $table->unique(['academic_year_id', 'scope', 'branch_key', 'seat_number'], 'uk_seat');
                $table->unique(['enrollment_id', 'scope'], 'uk_seat_enrollment');
                $table->index(['academic_year_id', 'scope', 'branch_key', 'study_level_id', 'sequence'], 'idx_seat_sequence');
            });
        }

        if (! Schema::hasTable('confidential_numbers')) {
            Schema::create('confidential_numbers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->foreignId('enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
                $table->string('code', 20);
                $table->foreignId('entered_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('entered_at')->nullable();
                $table->timestamps();

                $table->unique(['academic_year_id', 'code'], 'uk_conf_year_code');
                $table->unique(['academic_year_id', 'enrollment_id'], 'uk_conf_year_enrollment');
            });
        }
    }

    public function down(): void
    {
        foreach (['confidential_numbers', 'seat_numbers', 'seat_number_patterns'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع: الجدول {$table} يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.");
            }
        }
        Schema::dropIfExists('confidential_numbers');
        Schema::dropIfExists('seat_numbers');
        Schema::dropIfExists('seat_number_patterns');
    }
};
