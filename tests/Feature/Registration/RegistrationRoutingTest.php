<?php

namespace Tests\Feature\Registration;

use App\Models\Student;
use App\Services\AdminSettingsService;
use App\Services\Registration\RegistrationRoutingService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registration\Concerns\SubmitsExceptionalRegistrations;

/**
 * US3 / FR-015, FR-023: which registrations need central approval, and that POST /students answers 409 for them.
 */
class RegistrationRoutingTest extends RegistrationTestCase
{
    use SubmitsExceptionalRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setRegistrationWindow('open');
    }

    private function reasons(array $overrides = [], $user = null): array
    {
        $input = $this->registrationPayload($overrides, $this->branchA->id);

        return app(RegistrationRoutingService::class)->reasons($input, $user ?? $this->managerA, $this->branchA->id);
    }

    public function test_an_ordinary_registration_has_no_reason(): void
    {
        $this->assertSame([], $this->reasons());
    }

    public function test_each_reason_alone(): void
    {
        $this->assertSame(['AGE_EXCEPTION'], $this->reasons(['birth_date' => '1990-01-01']));
        $this->assertSame(['AGE_EXCEPTION'], $this->reasons(['birth_date' => '2018-01-01']));
        $this->assertSame(['NON_LIBYAN_REGISTRATION'], $this->reasons(['nationality_category' => 'OTHER', 'national_id' => null, 'passport_number' => 'ZZ1', 'nationality' => 'مصري']));
        $this->assertSame(['GRADE_LEVEL_ENROLLMENT'], $this->reasons(['current_study_year_id' => $this->levelYearId(2)]));
        $this->assertSame(['GRADE_LEVEL_ENROLLMENT'], $this->reasons(['current_study_year_id' => $this->levelYearId(3)]));
    }

    public function test_late_registration_for_a_closed_disabled_or_missing_window(): void
    {
        foreach (['closed', 'disabled', 'missing'] as $state) {
            $this->setRegistrationWindow($state);
            $this->assertSame(['LATE_REGISTRATION'], $this->reasons(), "window state {$state}");
        }

        $this->setRegistrationWindow('open');
        $this->assertSame([], $this->reasons());
    }

    public function test_combined_reasons_come_in_precedence_order(): void
    {
        $this->setRegistrationWindow('closed');

        $this->assertSame(
            ['NON_LIBYAN_REGISTRATION', 'GRADE_LEVEL_ENROLLMENT', 'AGE_EXCEPTION', 'LATE_REGISTRATION'],
            $this->reasons([
                'nationality_category' => 'OTHER', 'national_id' => null, 'passport_number' => 'ZZ2', 'nationality' => 'مصري',
                'current_study_year_id' => $this->levelYearId(2), 'birth_date' => '1990-01-01',
            ])
        );
    }

    public function test_super_admin_is_not_routed_for_a_closed_window_and_the_override_is_audited(): void
    {
        $this->setRegistrationWindow('closed');
        $this->assertSame([], $this->reasons([], $this->gm));

        $this->actingAs($this->gm)->postJson('/api/v1/students', $this->registrationPayload([], $this->branchA->id, '119912340077'))
            ->assertCreated();

        $this->assertGreaterThanOrEqual(1, DB::table('system_audit_trails')->where('event_type', 'OPERATIONAL_WINDOW_OVERRIDE')->count());
    }

    public function test_no_rule_stays_a_validation_error_not_an_exceptional_case(): void
    {
        AdminSettingsService::setSetting('admission_age_rules', json_encode([
            ['label' => 'انتساب فقط', 'study_type' => 'INTISAB', 'gender' => null, 'city_scope' => 'ANY', 'min_age' => 19, 'max_age' => null],
        ]), 'admissions', 'قواعد', 'json', null);

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([], $this->branchA->id))
            ->assertStatus(422)->assertJsonValidationErrors(['birth_date']);
    }

    public function test_post_students_answers_409_with_every_reason_and_persists_nothing(): void
    {
        $this->setRegistrationWindow('closed');
        $before = Student::withoutGlobalScopes()->count();

        $res = $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([
            'current_study_year_id' => $this->levelYearId(2), 'birth_date' => '1990-01-01',
        ], $this->branchA->id))->assertStatus(409)->assertJsonPath('code', 'EXCEPTIONAL_REQUIRED');

        $this->assertSame(['GRADE_LEVEL_ENROLLMENT', 'AGE_EXCEPTION', 'LATE_REGISTRATION'], collect($res->json('reasons'))->pluck('type')->all());
        $this->assertNotEmpty($res->json('reasons.0.label'));
        $this->assertNotEmpty($res->json('reasons.0.detail'));
        $this->assertSame($before, Student::withoutGlobalScopes()->count());
        $this->assertSame(0, DB::table('administrative_requests')->count());
    }

    public function test_a_non_libyan_post_is_routed_instead_of_saved_as_a_draft(): void
    {
        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([
            'nationality_category' => 'OTHER', 'national_id' => null, 'passport_number' => 'AB123456', 'nationality' => 'مصري',
        ], $this->branchA->id))->assertStatus(409)->assertJsonPath('reasons.0.type', 'NON_LIBYAN_REGISTRATION');

        $this->assertSame(0, Student::where('passport_number', 'AB123456')->count());
    }

    public function test_a_late_registration_is_no_longer_a_403(): void
    {
        $this->setRegistrationWindow('missing');

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([], $this->branchA->id))
            ->assertStatus(409)->assertJsonPath('reasons.0.type', 'LATE_REGISTRATION');
    }

    public function test_an_ordinary_registration_inside_the_window_is_still_enrolled(): void
    {
        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([], $this->branchA->id))
            ->assertCreated()->assertJsonPath('student.academic_status', 'ENROLLED_ACTIVE');
    }
}
