<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 011 (exam control): the halls of a branch, the place of each student in a hall per exam season, and the invigilation and
 * grading committees. New tables only. Nothing is deleted: a hall or a committee is switched off, and a cancelled place keeps its row
 * with an empty hall (NULLs are distinct in the unique index on SQLite and PostgreSQL).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('exam_halls')) {
            Schema::create('exam_halls', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->string('name', 60);
                $table->unsignedSmallInteger('capacity');
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['branch_id', 'name'], 'uk_exam_hall_name');
            });
        }

        if (! Schema::hasTable('exam_seatings')) {
            Schema::create('exam_seatings', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->string('season', 24);
                $table->foreignId('enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
                $table->foreignId('exam_hall_id')->nullable()->constrained('exam_halls')->restrictOnDelete();
                $table->unsignedSmallInteger('place')->nullable();
                $table->timestamps();

                $table->unique(['season', 'enrollment_id'], 'uk_exam_seating_enrollment'); // an enrollment belongs to one year
                $table->unique(['exam_hall_id', 'academic_year_id', 'season', 'place'], 'uk_exam_seating_place');
            });
        }

        if (! Schema::hasTable('exam_committees')) {
            Schema::create('exam_committees', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->string('season', 24);
                $table->string('kind', 16); // INVIGILATION | GRADING
                $table->string('name', 80);
                $table->foreignId('subject_id')->nullable()->constrained('subjects')->restrictOnDelete(); // grading only; empty = every subject
                $table->json('members'); // [{name, role, hall_id}]
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['branch_id', 'academic_year_id', 'season'], 'idx_exam_committee_season');
            });
        }
    }

    public function down(): void
    {
        foreach (['exam_committees', 'exam_seatings', 'exam_halls'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع: الجدول {$table} يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.");
            }
        }
        Schema::dropIfExists('exam_committees');
        Schema::dropIfExists('exam_seatings');
        Schema::dropIfExists('exam_halls');
    }
};
