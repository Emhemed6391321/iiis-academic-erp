<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\StudyYear;
use App\Models\Branch;
use App\Models\User;
use App\Models\Role;
use Carbon\Carbon;

class MinimumAdmissionAgeTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AttachesAdmissionDocuments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AcademicSystemSeeder::class);
        // Seeded accounts require a password change, which the API now enforces.
        \App\Models\User::query()->update(['must_change_password' => false]);
    }

    public function test_student_younger_than_15_years_is_rejected()
    {
        $branch = Branch::first();
        $dept = Department::first();
        $studyYear = StudyYear::first();
        $admin = User::first();

        // Reference academic year starts 2026-09-01. A student born 2012-10-01 is only 13 years old.
        $underageDate = '2012-10-01';

        $response = $this->actingAs($admin)->postJson('/api/v1/students', [
            'nationality_category' => 'LIBYAN',
            'national_id' => '120120000099',
            'first_name' => 'محمد',
            'father_name' => 'علي',
            'grandfather_name' => 'أحمد',
            'family_name' => 'الورفلي',
            'mother_name' => 'فاطمة محمد علي',
            'gender' => 'MALE',
            'birth_date' => $underageDate,
            'birth_place' => 'طرابلس',
            'phone' => '091-1112233',
            'guardian_phone' => '091-2223344',
            'department_id' => $dept->id,
            'current_study_year_id' => $studyYear->id,
            'study_type' => 'REGULAR',
            'branch_id' => $branch->id,
        ]);

        // FR-015: a birth date outside the admission rule is an exceptional reason, not a validation error. Nothing is saved.
        $response->assertStatus(409);
        $response->assertJsonPath('reasons.0.type', 'AGE_EXCEPTION');
        $this->assertSame(0, \App\Models\Student::where('national_id', '120120000099')->count());
    }

    /** ERR-20261103-3209D: an empty/partial body must yield a 422, never a TypeError (500). */
    public function test_missing_study_type_returns_validation_error_not_500()
    {
        $admin = User::first();

        $response = $this->actingAs($admin)->postJson('/api/v1/students', []);
        $response->assertStatus(422)->assertJsonValidationErrors(['study_type']);

        $response = $this->actingAs($admin)->postJson('/api/v1/students', ['birth_date' => '2000-01-01', 'gender' => 'MALE']);
        $response->assertStatus(422)->assertJsonValidationErrors(['study_type']);
    }

    public function test_rule_constructor_accepts_null_inputs()
    {
        $rule = new \App\Rules\AdmissionAgeRule(null, null, null);
        $failed = false;
        $rule->validate('birth_date', '2000-01-01', function () use (&$failed) { $failed = true; });
        $this->assertTrue($failed, 'A missing study type has no admission rule, so the rule must fail cleanly.');
    }

    public function test_student_aged_15_or_older_is_accepted()
    {
        $branch = Branch::first();
        $dept = Department::first();
        $studyYear = StudyYear::first();
        $admin = User::first();

        // Born 2010-01-01 -> age > 16 on 2026-09-01.
        $validBirthDate = '2010-01-01';

        $response = $this->actingAs($admin)->postJson('/api/v1/students', $this->withAdmissionDocuments([
            'nationality_category' => 'LIBYAN',
            'national_id' => '120100000088',
            'first_name' => 'عبد الله',
            'father_name' => 'سالم',
            'grandfather_name' => 'إبراهيم',
            'family_name' => 'الترهوني',
            'mother_name' => 'فاطمة محمد علي',
            'gender' => 'MALE',
            'birth_date' => $validBirthDate,
            'birth_place' => 'طرابلس',
            'phone' => '091-3334455',
            'guardian_phone' => '091-5556677',
            'department_id' => $dept->id,
            'current_study_year_id' => $studyYear->id,
            'study_type' => 'REGULAR',
            'branch_id' => $branch->id,
        ]));

        $response->assertStatus(201);
        $response->assertJsonPath('success', true);
        $this->assertDatabaseHas('students', [
            'nationality_category' => 'LIBYAN',
            'national_id' => '120100000088',
            'academic_status' => 'ENROLLED_ACTIVE',
        ]);
    }
}
