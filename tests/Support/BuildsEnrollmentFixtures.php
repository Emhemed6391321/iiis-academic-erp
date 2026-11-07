<?php

namespace Tests\Support;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Student;
use App\Models\StudyYear;
use Illuminate\Support\Facades\DB;

/** Student / year fixtures for the US8 enrollment-ledger tests (feature 003). */
trait BuildsEnrollmentFixtures
{
    private int $enrollmentFixtureSeq = 0;

    protected function currentYear(): AcademicYear
    {
        return AcademicYear::where('is_current', true)->firstOrFail();
    }

    protected function otherYear(string $code = '2027-2028'): AcademicYear
    {
        return AcademicYear::where('is_current', false)->where('code', $code)->first()
            ?? AcademicYear::create(['name' => str_replace('-', '/', $code), 'code' => $code, 'start_date' => '2027-09-01', 'end_date' => '2028-06-30', 'is_current' => false]);
    }

    protected function level(int $order): StudyYear
    {
        return StudyYear::where('level_order', $order)->firstOrFail();
    }

    /** @param  array<string, mixed>  $overrides */
    protected function enrollStudent(Branch $branch, array $overrides = []): Student
    {
        $n = ++$this->enrollmentFixtureSeq;
        $nid = '8' . str_pad((string) (mt_rand(1000, 9999) * 1000 + $n), 11, '0', STR_PAD_LEFT);
        $dept = Department::first() ?? Department::create(['name' => 'الشريعة', 'code' => 'SHR-EN']);

        $student = Student::create(array_merge([
            'first_name' => 'طالب', 'father_name' => 'أب', 'grandfather_name' => 'جد', 'family_name' => 'ع' . $nid,
            'mother_name' => 'أم', 'national_id' => $nid, 'birth_date' => '2005-01-01', 'birth_place' => 'طرابلس',
            'gender' => 'MALE', 'nationality' => 'ليبي', 'nationality_category' => 'LIBYAN',
            'phone' => '091' . substr($nid, 3, 7), 'guardian_phone' => '092' . substr($nid, 3, 7),
            'branch_id' => $branch->id, 'current_study_year_id' => $this->level(1)->id,
            'enrolled_academic_year_id' => $this->currentYear()->id, 'academic_year_id' => $this->currentYear()->id,
            'department_id' => $dept->id, 'academic_status' => 'ENROLLED_ACTIVE', 'study_type' => 'REGULAR',
            'is_archived' => false, 'academic_number' => 'ACN-' . $nid,
        ], $overrides));

        return Student::withoutGlobalScopes()->find($student->id);
    }

    /** The shared seeder creates a few demo students; tests that count rows start from an empty students table. */
    protected function clearStudents(): void
    {
        DB::table('students')->delete();
    }

    /**
     * Points a student column at a row that does not exist (the schema has NOT NULL foreign keys, so "missing" data in
     * production means an orphaned reference). Deferred foreign keys: the check would only run at COMMIT.
     */
    protected function orphan(int $studentId, string $column): void
    {
        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table('students')->where('id', $studentId)->update([$column => 999999]);
    }

    protected function setCentralSetting(string $key, string $value): void
    {
        DB::table('system_central_settings')->updateOrInsert(['setting_key' => $key], ['setting_value' => $value, 'updated_at' => now()]);
    }
}
