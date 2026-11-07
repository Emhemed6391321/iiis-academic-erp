<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\Student;
use App\Models\StudentTransfer;
use Tests\Feature\Registration\Concerns\BuildsStudentUpdatePayload;
use Tests\Feature\Registration\Concerns\SubmitsExceptionalRegistrations;
use PHPUnit\Framework\Attributes\Test;

/**
 * SC-007 / FR-034 / Appendix A: the nine central cases are not executed from the branch path before approval.
 * Covered here: 1, 2, 4 (default branch role), 5, 6, 8 from the branch side, and 7 and 9 as registered placeholders.
 * Case 3 (core-data edit after approval) is enforced by US7 (T076-T078) and is asserted there, not here.
 */
class CentralApprovalRoutingMatrixTest extends RegistrationTestCase
{
    use SubmitsExceptionalRegistrations;
    use BuildsStudentUpdatePayload;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setRegistrationWindow('open');
    }

    private function studentCount(): int
    {
        return Student::withoutGlobalScopes()->count();
    }

    #[Test]
    public function case_1_a_second_or_third_level_registration_is_routed_and_persists_nothing(): void
    {
        $before = $this->studentCount();

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([
            'current_study_year_id' => $this->levelYearId(2),
        ], $this->branchA->id))->assertStatus(409)->assertJsonPath('reasons.0.type', 'GRADE_LEVEL_ENROLLMENT');

        $this->assertSame($before, $this->studentCount(), 'Nothing is persisted before the central decision.');
    }

    #[Test]
    public function case_2_a_first_level_registration_after_the_window_is_routed_to_late_registration(): void
    {
        $this->setRegistrationWindow('closed');
        $before = $this->studentCount();

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([], $this->branchA->id))
            ->assertStatus(409)->assertJsonPath('reasons.0.type', 'LATE_REGISTRATION');

        $this->assertSame($before, $this->studentCount());
    }

    #[Test]
    public function case_5_a_transfer_from_a_branch_is_a_request_and_moves_nothing(): void
    {
        $this->actingAs($this->managerA)->postJson("/api/v1/students/{$this->studentA->id}/file/transfer", [
            'to_branch_id' => $this->branchB->id,
            'reason' => 'انتقال الطالب إلى فرع آخر بطلب ولي الأمر',
        ])->assertStatus(202);

        $this->assertSame((int) $this->branchA->id, (int) $this->studentA->fresh()->branch_id, 'The student moves only after HQ approval.');
        $this->assertSame(1, StudentTransfer::withoutGlobalScopes()->where('student_id', $this->studentA->id)->count());
        $this->assertSame(0, AdministrativeDecision::withoutGlobalScopes()->count());
    }

    #[Test]
    public function case_4_a_default_branch_role_cannot_change_status_or_study_type_directly(): void
    {
        $this->assertFalse($this->managerA->hasPermission('CHANGE_STUDENT_STATUS'), 'The default branch role does not hold the direct-change permission.');

        $this->actingAs($this->managerA)->postJson("/api/v1/students/{$this->studentA->id}/file/change-status", [
            'new_status' => 'SUSPENDED', 'reason' => 'محاولة إيقاف مباشرة من الفرع',
        ])->assertForbidden();
        $this->actingAs($this->managerA)->postJson("/api/v1/students/{$this->studentA->id}/file/change-study-type", [
            'new_type' => 'INTISAB', 'reason' => 'محاولة تغيير الصفة مباشرة من الفرع',
        ])->assertForbidden();

        $this->assertSame('REGULAR', $this->studentA->fresh()->study_type);
        $this->assertSame('ENROLLED_ACTIVE', $this->studentA->fresh()->academic_status);
    }

    #[Test]
    public function case_6_a_non_libyan_registration_is_routed_and_persists_nothing(): void
    {
        $before = $this->studentCount();

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([
            'nationality_category' => 'OTHER', 'national_id' => null, 'passport_number' => 'AB998877', 'nationality' => 'مصري',
        ], $this->branchA->id))->assertStatus(409)->assertJsonPath('reasons.0.type', 'NON_LIBYAN_REGISTRATION');

        $this->assertSame($before, $this->studentCount());
    }

    #[Test]
    public function case_8_an_age_outside_the_legal_range_is_routed_to_the_age_exception(): void
    {
        $before = $this->studentCount();

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([
            'birth_date' => '1990-01-01',
        ], $this->branchA->id))->assertStatus(409)->assertJsonPath('reasons.0.type', 'AGE_EXCEPTION');

        $this->assertSame($before, $this->studentCount());
    }

    /**
     * Case 3 (T070, US7): a core-data edit of an approved student is not executed from the branch path. The change is
     * only recorded as a CORE_DATA_CHANGE request, and HQ decides it.
     * R-6 (client decision): a branch save without a reason is refused as REASON_REQUIRED before anything is written
     * (the request needs the reason); the change is then filed by the request endpoint.
     */
    #[Test]
    public function case_3_a_core_data_edit_after_approval_is_routed_to_a_request_and_applied_only_by_hq(): void
    {
        $this->studentA->forceFill(['birth_place' => 'طرابلس'])->saveQuietly();

        $this->actingAs($this->managerA)->putJson("/api/v1/students/{$this->studentA->id}", $this->storedUpdatePayload($this->studentA->fresh(), [
            'birth_place' => 'بنغازي',
        ]))->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->assertSame('طرابلس', $this->studentA->fresh()->birth_place);

        $this->actingAs($this->managerA)->post("/api/v1/students/{$this->studentA->id}/core-change-requests", [
            'changes' => ['birth_place' => 'بنغازي'], 'reason' => 'تصحيح مكان الميلاد بعد مراجعة الوثيقة',
        ], ['Accept' => 'application/json'])->assertCreated();

        $request = AdministrativeRequest::withoutGlobalScopes()->where('request_type', AdministrativeRequest::TYPE_CORE_DATA_CHANGE)->firstOrFail();
        $this->assertSame('PENDING_HQ', $request->status);
        $this->assertSame('طرابلس', $this->studentA->fresh()->birth_place, 'the request alone moves nothing');
        $this->assertSame(0, AdministrativeDecision::withoutGlobalScopes()->count());
    }

    #[Test]
    public function cases_7_and_9_are_registered_as_disabled_placeholders_for_their_features(): void
    {
        $types = collect($this->actingAs($this->gm)->getJson('/api/v1/admin-requests/types')->assertOk()->json('types'))->keyBy('type');

        $this->assertFalse($types['GRADE_UNLOCK']['enabled_in_ui'], 'Case 7 (grade unlock) belongs to 004.');
        $this->assertFalse($types['RESULTS_APPROVAL']['enabled_in_ui'], 'Case 9 (results approval) belongs to 005.');
        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->whereIn('request_type', ['GRADE_UNLOCK', 'RESULTS_APPROVAL'])->count());
    }
}
