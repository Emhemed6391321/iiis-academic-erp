<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeRequest;
use App\Models\Student;
use App\Services\AdminSettingsService;
use Tests\Feature\Registration\Concerns\SubmitsExceptionalRegistrations;

/**
 * US3 / FR-020, spec Q&A: the typed "admission_request_id" still works for legacy approved, unconsumed requests that
 * belong to no student, while registration.legacy_request_number_enabled = 1; it is never a way around the new path.
 */
class LegacyRequestNumberTest extends RegistrationTestCase
{
    use SubmitsExceptionalRegistrations;

    private const NID = '119912340001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setRegistrationWindow('open');
    }

    private function approvedLegacy(string $type = 'AGE_EXCEPTION', array $extra = []): AdministrativeRequest
    {
        return AdministrativeRequest::forceCreate(array_merge([
            'request_type' => $type, 'status' => AdministrativeRequest::STATUS_APPROVED,
            'branch_id' => $this->branchA->id, 'requested_by' => $this->gm->id, 'subject_name' => 'مقدم',
            'national_id' => self::NID, 'justification' => 'سبب كافٍ للطلب', 'decided_by' => $this->gm->id, 'decided_at' => now(),
        ], $extra));
    }

    private function oldPayload(array $extra = []): array
    {
        return $this->registrationPayload(array_merge(['birth_date' => '1990-01-01'], $extra), $this->branchA->id, self::NID);
    }

    private function setFlag(string $value): void
    {
        AdminSettingsService::setSetting('registration.legacy_request_number_enabled', $value, 'registration', 'علم', 'string', null);
    }

    public function test_a_legacy_approved_age_request_is_accepted_and_consumed_once(): void
    {
        $request = $this->approvedLegacy();

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->oldPayload(['admission_request_id' => $request->id]))
            ->assertCreated();

        $this->assertNotNull($request->fresh()->consumed_at);

        // The request is spent: the same number cannot waive the rule for a second student.
        $second = $this->registrationPayload(['birth_date' => '1990-01-01', 'admission_request_id' => $request->id], $this->branchA->id, '119912340002');
        AdministrativeRequest::whereKey($request->id)->update(['national_id' => '119912340002']);
        $this->actingAs($this->managerA)->postJson('/api/v1/students', $second)->assertStatus(409)->assertJsonPath('code', 'EXCEPTIONAL_REQUIRED');
    }

    public function test_an_approved_request_is_applied_by_identity_without_a_typed_number(): void
    {
        $request = $this->approvedLegacy();

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->oldPayload())->assertCreated();

        $this->assertNotNull($request->fresh()->consumed_at);
    }

    public function test_the_birth_date_of_a_student_admitted_by_an_age_exception_can_be_corrected(): void
    {
        $this->approvedLegacy();
        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->oldPayload())->assertCreated();
        $student = Student::where('national_id', self::NID)->firstOrFail();

        $this->actingAs($this->gm)->putJson("/api/v1/students/{$student->id}", $this->oldPayload(['birth_date' => '1991-02-03', 'reason' => 'تصحيح تاريخ الميلاد حسب شهادة الميلاد']))
            ->assertOk();

        $this->assertSame('1991-02-03', $student->fresh()->birth_date->format('Y-m-d'));
    }

    public function test_the_requests_log_is_searched_by_request_number(): void
    {
        $wanted = $this->approvedLegacy();
        $this->approvedLegacy('AGE_EXCEPTION', ['national_id' => '119900000077', 'subject_name' => 'آخر']);

        $this->actingAs($this->managerA)->getJson('/api/v1/admin-requests?q=' . $wanted->id . '&status=APPROVED')
            ->assertOk()->assertJsonCount(1, 'requests')->assertJsonPath('requests.0.id', $wanted->id);
    }

    public function test_a_legacy_approved_grade_level_request_waives_the_grade_reason(): void
    {
        $level2 = $this->levelYearId(2);
        $request = $this->approvedLegacy('GRADE_LEVEL_ENROLLMENT', ['study_year_id' => $level2]);

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload(
            ['current_study_year_id' => $level2, 'admission_request_id' => $request->id], $this->branchA->id, self::NID
        ))->assertCreated();

        $this->assertNotNull($request->fresh()->consumed_at);
    }

    public function test_the_number_is_ignored_when_the_flag_is_off(): void
    {
        $this->setFlag('0');
        $request = $this->approvedLegacy();

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->oldPayload(['admission_request_id' => $request->id]))
            ->assertStatus(409)->assertJsonPath('reasons.0.type', 'AGE_EXCEPTION');

        $this->assertNull($request->fresh()->consumed_at);
        $this->assertSame(0, Student::where('national_id', self::NID)->count());
    }

    public function test_a_request_that_belongs_to_a_student_is_not_a_typed_number(): void
    {
        $request = $this->approvedLegacy('AGE_EXCEPTION', ['student_id' => $this->studentA->id]);

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->oldPayload(['admission_request_id' => $request->id]))
            ->assertStatus(409);

        $this->assertNull($request->fresh()->consumed_at);
    }

    public function test_a_pending_or_foreign_identity_request_does_not_waive_anything(): void
    {
        $pending = $this->approvedLegacy('AGE_EXCEPTION', ['status' => AdministrativeRequest::STATUS_PENDING, 'decided_by' => null, 'decided_at' => null]);
        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->oldPayload(['admission_request_id' => $pending->id]))->assertStatus(409);

        $other = $this->approvedLegacy('AGE_EXCEPTION', ['national_id' => '119900000099']);
        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->oldPayload(['admission_request_id' => $other->id]))->assertStatus(409);
    }
}
