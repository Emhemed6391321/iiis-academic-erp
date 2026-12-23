<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 010 (teachers affairs): new tables only, nothing existing is touched. Rows are never deleted by the application: a row is
 * ended or cancelled, and `active_slot` (1 = open, NULL = ended) carries the "one open row" rules through plain unique indexes,
 * which treat NULLs as distinct in both SQLite and PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->table('teachers', function (Blueprint $t) {
            $t->id();
            $t->string('file_number', 20)->unique();
            $t->foreignId('branch_id')->constrained('branches')->restrictOnDelete(); // the primary branch; the last one after the end of service
            $t->string('full_name', 150);
            $t->string('gender', 10); // MALE | FEMALE
            $t->date('birth_date')->nullable();
            $t->string('nationality', 60)->default('ليبي');
            $t->string('identity_number', 30)->unique(); // normalised national id (Libyan) or passport number
            $t->string('marital_status', 20)->nullable();
            $t->string('phone', 20);
            $t->string('phone_alt', 20)->nullable();
            $t->string('email', 150)->nullable();
            $t->string('address', 255)->nullable();
            $t->string('emergency_name', 150)->nullable();
            $t->string('emergency_relation', 60)->nullable();
            $t->string('emergency_phone', 20)->nullable();
            $t->string('specialization', 150)->nullable();
            $t->date('appointment_date')->nullable();
            $t->date('service_start_date')->nullable();
            $t->unsignedSmallInteger('external_service_years')->default(0);
            $t->text('previous_experience')->nullable();
            $t->unsignedSmallInteger('weekly_quota')->nullable(); // empty = the general quota of the settings
            $t->string('status', 20)->default('ACTIVE'); // ACTIVE | ENDED
            $t->date('ended_on')->nullable();
            $t->string('end_reason', 30)->nullable();
            $t->string('end_notes', 1000)->nullable();
            $t->boolean('is_verified')->default(false);
            $t->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('verified_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->index(['branch_id', 'status']);
            $t->index('full_name');
        });

        $this->table('teacher_movements', function (Blueprint $t) {
            $t->id();
            $t->string('movement_number', 20)->unique();
            $t->foreignId('teacher_id')->constrained('teachers')->restrictOnDelete();
            $t->string('type', 20); // TRANSFER | ADDITIONAL | END_ADDITIONAL
            $t->foreignId('from_branch_id')->constrained('branches')->restrictOnDelete();
            $t->foreignId('to_branch_id')->constrained('branches')->restrictOnDelete();
            $t->string('reason', 1000);
            $t->string('status', 20); // PENDING_CENTRAL | PENDING_RECEIVER | COMPLETED | REJECTED_CENTRAL | REJECTED_RECEIVER | CANCELLED
            $t->boolean('is_direct')->default(false); // decided by the general administration without a branch request
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('requesting_branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $t->foreignId('central_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('central_at')->nullable();
            $t->string('central_notes', 1000)->nullable();
            $t->foreignId('receiver_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('receiver_at')->nullable();
            $t->string('receiver_notes', 1000)->nullable();
            $t->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('cancelled_at')->nullable();
            $t->string('cancel_reason', 1000)->nullable();
            $t->date('effective_on')->nullable();
            $t->unsignedTinyInteger('active_slot')->nullable()->default(1);
            $t->timestamps();
            $t->unique(['teacher_id', 'active_slot'], 'uk_teacher_open_movement');
            $t->index(['status', 'type']);
        });

        $this->table('teacher_postings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('teacher_id')->constrained('teachers')->restrictOnDelete();
            $t->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $t->unsignedTinyInteger('primary_slot')->nullable(); // 1 = the open primary branch
            $t->boolean('is_primary')->default(true);
            $t->string('job_title', 30);
            $t->string('contract_type', 30);
            $t->date('start_date');
            $t->date('end_date')->nullable();
            $t->unsignedTinyInteger('active_slot')->nullable()->default(1);
            $t->foreignId('movement_id')->nullable()->constrained('teacher_movements')->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['teacher_id', 'branch_id', 'active_slot'], 'uk_teacher_open_posting');
            $t->unique(['teacher_id', 'primary_slot'], 'uk_teacher_primary_posting');
            $t->index(['branch_id', 'active_slot']);
        });

        $this->table('teacher_qualifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('teacher_id')->constrained('teachers')->restrictOnDelete();
            $t->string('kind', 10); // DEGREE | COURSE
            $t->string('degree_level', 20)->nullable(); // config teachers.degree_levels, DEGREE only
            $t->string('title', 200);
            $t->string('institution', 200)->nullable();
            $t->string('major', 150)->nullable();
            $t->unsignedSmallInteger('year')->nullable();
            $t->unsignedSmallInteger('hours')->nullable(); // COURSE only
            $t->timestamp('cancelled_at')->nullable();
            $t->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });

        $this->table('teacher_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('teacher_id')->constrained('teachers')->restrictOnDelete();
            $t->string('doc_type', 30);
            $t->string('title', 200)->nullable();
            $t->string('vault_path', 255);
            $t->string('mime', 60);
            $t->string('original_name', 200)->nullable();
            $t->string('file_hash', 64)->nullable();
            $t->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->index(['teacher_id', 'doc_type']);
        });

        $this->table('teacher_notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('teacher_id')->constrained('teachers')->restrictOnDelete();
            $t->string('kind', 10); // POSITIVE | NEGATIVE | GENERAL
            $t->string('body', 2000);
            $t->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $t->timestamp('cancelled_at')->nullable();
            $t->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('cancel_reason', 500)->nullable();
            $t->timestamps();
        });

        $this->table('teaching_periods', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $t->unsignedTinyInteger('period_no');
            $t->string('start_time', 5); // HH:MM, 24h
            $t->string('end_time', 5);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['branch_id', 'period_no'], 'uk_teaching_period');
        });

        $this->table('teaching_classes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $t->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
            $t->foreignId('study_year_id')->constrained('study_years')->restrictOnDelete();
            $t->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $t->string('name', 60);
            $t->string('gender_type', 10)->default('MIXED'); // MALE | FEMALE | MIXED
            $t->string('room', 80)->nullable();
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['branch_id', 'academic_year_id', 'study_year_id', 'name'], 'uk_teaching_class');
        });

        $this->table('teaching_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $t->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
            $t->foreignId('teacher_id')->constrained('teachers')->restrictOnDelete();
            $t->foreignId('teaching_class_id')->constrained('teaching_classes')->restrictOnDelete();
            $t->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $t->unsignedTinyInteger('weekly_periods');
            $t->date('started_on');
            $t->date('ended_on')->nullable();
            $t->string('end_reason', 500)->nullable();
            $t->unsignedTinyInteger('active_slot')->nullable()->default(1);
            $t->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['teaching_class_id', 'course_id', 'teacher_id', 'active_slot'], 'uk_teaching_assignment');
            $t->index(['branch_id', 'academic_year_id', 'active_slot'], 'ix_teaching_assignment_branch');
            $t->index(['teacher_id', 'academic_year_id', 'active_slot'], 'ix_teaching_assignment_teacher');
        });

        // One row = one weekly lesson while valid_from <= day <= valid_to (NULL = still running). A change ends the row and opens another,
        // so any past day still shows who taught what.
        $this->table('timetable_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $t->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
            $t->foreignId('teaching_class_id')->constrained('teaching_classes')->restrictOnDelete();
            $t->foreignId('teaching_assignment_id')->constrained('teaching_assignments')->restrictOnDelete();
            $t->foreignId('teacher_id')->constrained('teachers')->restrictOnDelete();
            $t->unsignedTinyInteger('weekday'); // 0 = Sunday ... 6 = Saturday (Carbon dayOfWeek)
            $t->foreignId('teaching_period_id')->constrained('teaching_periods')->restrictOnDelete();
            $t->date('valid_from');
            $t->date('valid_to')->nullable();
            $t->unsignedTinyInteger('active_slot')->nullable()->default(1);
            $t->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('ended_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['teaching_class_id', 'weekday', 'teaching_period_id', 'active_slot'], 'uk_timetable_class_slot');
            $t->unique(['academic_year_id', 'teacher_id', 'weekday', 'teaching_period_id', 'active_slot'], 'uk_timetable_teacher_slot');
            $t->index(['branch_id', 'academic_year_id', 'weekday'], 'ix_timetable_branch_day');
            $t->index(['teacher_id', 'academic_year_id'], 'ix_timetable_teacher');
        });

        $this->table('teacher_reserve_duties', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $t->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
            $t->foreignId('teacher_id')->constrained('teachers')->restrictOnDelete();
            $t->unsignedTinyInteger('weekday');
            $t->foreignId('teaching_period_id')->constrained('teaching_periods')->restrictOnDelete();
            $t->date('started_on');
            $t->date('ended_on')->nullable();
            $t->unsignedTinyInteger('active_slot')->nullable()->default(1);
            $t->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['academic_year_id', 'teacher_id', 'weekday', 'teaching_period_id', 'active_slot'], 'uk_reserve_duty');
            $t->index(['branch_id', 'academic_year_id', 'weekday'], 'ix_reserve_branch_day');
        });

        $this->table('teacher_attendance', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $t->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
            $t->foreignId('teacher_id')->constrained('teachers')->restrictOnDelete();
            $t->date('record_date');
            $t->string('status', 20); // PRESENT | LATE | ABSENT | EXCUSED | LEAVE | MISSION
            $t->unsignedSmallInteger('late_minutes')->default(0);
            $t->string('notes', 500)->nullable();
            $t->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['teacher_id', 'branch_id', 'record_date'], 'uk_teacher_attendance');
            $t->index(['branch_id', 'record_date'], 'ix_teacher_attendance_day');
        });

        $this->table('teacher_substitutions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $t->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
            $t->date('record_date');
            $t->foreignId('timetable_entry_id')->constrained('timetable_entries')->restrictOnDelete();
            $t->foreignId('teaching_period_id')->constrained('teaching_periods')->restrictOnDelete();
            $t->foreignId('absent_teacher_id')->constrained('teachers')->restrictOnDelete();
            $t->foreignId('substitute_teacher_id')->constrained('teachers')->restrictOnDelete();
            $t->string('status', 20)->default('ASSIGNED'); // ASSIGNED | DONE | NOT_DONE | CANCELLED
            $t->string('notes', 500)->nullable();
            $t->unsignedTinyInteger('active_slot')->nullable()->default(1); // NULL once cancelled
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['record_date', 'timetable_entry_id', 'active_slot'], 'uk_substitution_lesson');
            $t->unique(['record_date', 'substitute_teacher_id', 'teaching_period_id', 'active_slot'], 'uk_substitution_teacher');
            $t->index(['branch_id', 'record_date'], 'ix_substitution_day');
        });
    }

    private function table(string $name, Closure $columns): void
    {
        if (! Schema::hasTable($name)) {
            Schema::create($name, $columns);
        }
    }

    public function down(): void
    {
        // Teacher records are official records: a rollback keeps the tables and their data.
    }
};
