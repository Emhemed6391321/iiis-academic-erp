<?php

namespace Tests\Feature\Safety\Concerns;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Department;
use App\Models\GradeBatch;
use App\Models\Student;
use App\Models\StudyYear;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Shared fixtures for the DeletionGuard tests (feature 001, US2).
 */
trait BuildsDeletionFixtures
{
    protected const ADMIN_PASSWORD = 'Admin-Pass-2026!';

    protected User $admin;
    protected Branch $branch;
    protected AcademicYear $year;
    protected StudyYear $studyYear;
    protected Department $department;
    private int $fixtureSeq = 0;

    protected function bootDeletionFixtures(): void
    {
        $this->seed(\Database\Seeders\AcademicSystemSeeder::class);
        User::query()->update(['must_change_password' => false]);
        $this->admin = User::where('email', 'admin@iiis.sch.ly')->firstOrFail();
        $this->admin->forceFill(['password' => Hash::make(self::ADMIN_PASSWORD)])->save();
        $this->branch = Branch::where('code', '01')->firstOrFail();
        $this->year = AcademicYear::where('is_current', true)->firstOrFail();
        $this->studyYear = StudyYear::firstOrFail();
        $this->department = Department::firstOrFail();
    }

    protected function makeStudent(array $overrides = []): Student
    {
        $n = ++$this->fixtureSeq;

        return Student::create(array_merge([
            'first_name' => 'طالب', 'father_name' => 'تجريبي', 'grandfather_name' => 'أحمد', 'family_name' => 'علي' . $n,
            'mother_name' => 'فاطمة عمر',
            'national_id' => '1' . str_pad((string) (900000 + $n), 11, '0', STR_PAD_LEFT),
            'birth_date' => '2005-01-01', 'birth_place' => 'طرابلس', 'gender' => 'MALE', 'nationality' => 'ليبي',
            'phone' => '0910000' . str_pad((string) $n, 3, '0', STR_PAD_LEFT),
            'guardian_phone' => '0920000' . str_pad((string) $n, 3, '0', STR_PAD_LEFT),
            'branch_id' => $this->branch->id,
            'current_study_year_id' => $this->studyYear->id,
            'enrolled_academic_year_id' => $this->year->id,
            'department_id' => $this->department->id,
            'academic_status' => 'ENROLLED_ACTIVE', 'study_type' => 'REGULAR', 'is_archived' => false,
        ], $overrides));
    }

    protected function makeCourse(?int $academicYearId = null, string $code = 'DG101', int $semester = 1): Course
    {
        return Course::create([
            'academic_year_id' => $academicYearId ?? $this->year->id,
            'study_year_id' => $this->studyYear->id, 'department_id' => $this->department->id,
            'semester' => $semester, 'code' => $code, 'name' => 'مقرر ' . $code, 'credit_hours' => 2,
            'weekly_hours' => 2, 'assessment_system' => 'SEMESTER_SYSTEM',
            'max_coursework_grade' => 12, 'max_midterm_grade' => 4, 'max_final_grade' => 28, 'pass_grade' => 40,
            'max_score' => 80, 'pass_min_score' => 40, 'second_round_max' => 56,
        ]);
    }

    protected function makeGrade(Student $student, Course $course, ?int $academicYearId = null): int
    {
        $batch = GradeBatch::create([
            'batch_code' => 'DG-' . (++$this->fixtureSeq) . '-' . $course->id,
            'branch_id' => $this->branch->id,
            'academic_year_id' => $academicYearId ?? $this->year->id,
            'study_year_id' => $this->studyYear->id, 'department_id' => $this->department->id, 'semester' => 1,
        ]);

        return (int) DB::table('student_grades')->insertGetId([
            'grade_batch_id' => $batch->id, 'student_id' => $student->id, 'course_id' => $course->id,
            'status' => 'PASS', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function makeGradeLog(int $gradeId, Student $student, Course $course, ?int $userId = null): void
    {
        DB::table('grade_logs')->insert([
            'student_grade_id' => $gradeId, 'student_id' => $student->id, 'course_id' => $course->id,
            'branch_id' => $this->branch->id, 'modified_field' => 'final_exam_grade', 'old_value' => '10', 'new_value' => '12',
            'user_id' => $userId ?? $this->admin->id, 'ip_address' => '127.0.0.1', 'created_at' => now(),
        ]);
    }

    protected function auditRowsFor(string $event): int
    {
        return DB::table('system_audit_trails')->where('event_type', $event)->count();
    }
}
