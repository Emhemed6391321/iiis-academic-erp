<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\OperationalWindow;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\User;
use App\Models\Department;
use App\Models\StudyYear;
use Carbon\Carbon;

class TimeWindowEnforcementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AcademicSystemSeeder::class);
        // Seeded accounts require a password change, which the API now enforces.
        \App\Models\User::query()->update(['must_change_password' => false]);
    }

    public function test_registration_blocked_when_registration_window_is_closed()
    {
        $currentYear = AcademicYear::where('is_current', true)->first();
        $branch = Branch::first();
        $dept = Department::first();
        $studyYear = StudyYear::first();
        $tripoliRegistrar = User::where('email', 'registrar.tip@iiis.sch.ly')->first();

        // Expire the registration window
        OperationalWindow::where('window_type', 'REGISTRATION')->update([
            'start_at' => Carbon::now()->subDays(30),
            'end_at' => Carbon::now()->subDays(2), // ended 2 days ago
        ]);

        $response = $this->actingAs($tripoliRegistrar)->postJson('/api/v1/students', [
            'nationality_category' => 'LIBYAN',
            'national_id' => '120090000077',
            'first_name' => 'خالد',
            'father_name' => 'مصطفى',
            'grandfather_name' => 'صالح',
            'family_name' => 'المصراتي',
            'mother_name' => 'حليمة محمد علي',
            'gender' => 'MALE',
            'birth_date' => '2009-02-15',
            'birth_place' => 'طرابلس',
            'phone' => '091-8889900',
            'guardian_phone' => '091-9990011',
            'department_id' => $dept->id,
            'current_study_year_id' => $studyYear->id,
            'study_type' => 'REGULAR',
            'branch_id' => $branch->id,
        ]);

        // FR-023: a closed window routes a level-1 registration to the exceptional path (409 with the reason) instead of a 403.
        $response->assertStatus(409);
        $response->assertJsonPath('code', 'EXCEPTIONAL_REQUIRED');
        $response->assertJsonPath('reasons.0.type', 'LATE_REGISTRATION');
        $this->assertStringContainsString('انتهت فترة التسجيل', $response->json('reasons.0.detail'));
        $this->assertSame(0, \App\Models\Student::where('national_id', '120090000077')->count());
    }
}
