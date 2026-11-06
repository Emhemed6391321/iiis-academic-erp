<?php

namespace Tests\Feature\Registration;

use App\Models\AcademicYear;
use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\BranchNotice;
use App\Models\Student;
use App\Models\StudentDocument;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registration\Concerns\SubmitsExceptionalRegistrations;

/**
 * US3 / FR-016..023, SC-004: the exceptional registration from the form to the HQ decision.
 */
class ExceptionalRegistrationFlowTest extends RegistrationTestCase
{
    use SubmitsExceptionalRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setRegistrationWindow('open');
    }

    private function submitOk(array $overrides = [], array $extra = []): array
    {
        $res = $this->postExceptional($this->exceptionalPayload($overrides, $extra))->assertCreated();

        return [Student::withoutGlobalScopes()->findOrFail($res->json('student.id')), AdministrativeRequest::withoutGlobalScopes()->findOrFail($res->json('request.id'))];
    }

    public function test_the_exceptional_submit_saves_a_pending_student_without_a_number_and_one_request_with_all_reasons(): void
    {
        $res = $this->postExceptional($this->exceptionalPayload(['current_study_year_id' => $this->levelYearId(2)]))
            ->assertCreated()
            ->assertJsonPath('student.academic_status', 'PENDING_HQ')
            ->assertJsonPath('student.academic_number', null)
            ->assertJsonPath('request.status', 'PENDING_HQ');

        $student = Student::withoutGlobalScopes()->findOrFail($res->json('student.id'));
        $this->assertNull($student->academic_number);
        $this->assertNull($student->approved_by);
        $this->assertSame($this->branchA->id, (int) $student->branch_id);
        $this->assertGreaterThan(0, StudentDocument::where('student_id', $student->id)->count());

        $this->assertSame(1, AdministrativeRequest::withoutGlobalScopes()->count());
        $request = AdministrativeRequest::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(['NON_LIBYAN_REGISTRATION', 'GRADE_LEVEL_ENROLLMENT'], $request->reasons);
        $this->assertSame('NON_LIBYAN_REGISTRATION', $request->request_type);
        $this->assertSame($student->id, (int) $request->student_id);
        $this->assertMatchesRegularExpression('/^REQ-\d{4}-\d{6}$/', $request->request_no);
        $this->assertSame($this->branchA->id, (int) $request->branch_id);
        $this->assertNotEmpty($request->payload['justification'] ?? null);
        $this->assertNotEmpty($request->payload['academic_year_id'] ?? null);

        $file = DB::table('administrative_request_files')->where('request_id', $request->id)->first();
        $this->assertSame('GUARDIAN_REQUEST', $file->slot);
        $this->assertStringStartsWith('secure_vault/', $file->vault_path);
        $this->assertSame($file->id, $request->payload['guardian_request_file_id']);

        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'REGISTRATION_ROUTED_EXCEPTIONAL')->count());
    }

    public function test_a_missing_guardian_request_or_a_short_justification_is_refused_and_nothing_is_saved(): void
    {
        $before = Student::withoutGlobalScopes()->count();

        $payload = $this->exceptionalPayload();
        unset($payload['guardian_request']);
        $this->postExceptional($payload)->assertStatus(422)->assertJsonPath('code', 'MISSING_GUARDIAN_REQUEST');

        $this->postExceptional($this->exceptionalPayload([], ['justification' => 'قصير']))
            ->assertStatus(422)->assertJsonPath('code', 'MISSING_JUSTIFICATION');

        $this->assertSame($before, Student::withoutGlobalScopes()->count());
        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->count());
    }

    public function test_an_ordinary_registration_is_not_accepted_as_exceptional(): void
    {
        $payload = $this->registrationPayload([], $this->branchA->id);
        $payload['justification'] = 'سبب كافٍ لطلب التسجيل الاستثنائي';
        $payload['guardian_request'] = $this->pdfFile();

        $this->postExceptional($payload)->assertStatus(422)->assertJsonPath('code', 'NOT_EXCEPTIONAL');
        $this->assertSame(0, Student::where('national_id', '119912340001')->count());
    }

    public function test_the_wizard_validation_applies_to_the_exceptional_submit_too(): void
    {
        $this->postExceptional($this->exceptionalPayload(['first_name' => '']))
            ->assertStatus(422)->assertJsonValidationErrors(['first_name']);

        $payload = $this->exceptionalPayload();
        array_pop($payload['attached_documents']);
        $this->postExceptional($payload)->assertStatus(422)->assertJsonPath('code', 'MISSING_DOCUMENTS');
    }

    public function test_a_duplicate_of_a_pending_request_or_an_existing_student_is_a_409(): void
    {
        $this->submitOk();

        $this->postExceptional($this->exceptionalPayload())
            ->assertStatus(409)->assertJsonPath('code', 'DUPLICATE_IDENTITY')->assertJsonPath('existing.type', 'student');

        // A pending request that has no student yet (legacy) blocks the same identity as well.
        AdministrativeRequest::forceCreate([
            'request_type' => 'GRADE_LEVEL_ENROLLMENT', 'status' => 'PENDING_HQ', 'branch_id' => $this->branchB->id,
            'requested_by' => $this->gm->id, 'subject_name' => 'س', 'passport_number' => 'ZZ998877', 'justification' => 'سبب كافٍ للطلب',
        ]);
        $this->postExceptional($this->exceptionalPayload(['passport_number' => 'ZZ998877']))
            ->assertStatus(409)->assertJsonPath('code', 'DUPLICATE_IDENTITY')->assertJsonPath('existing.type', 'request');

        $this->assertSame(1, Student::withoutGlobalScopes()->where('nationality_category', 'OTHER')->count());
    }

    public function test_hq_approval_enrolls_the_student_issues_the_decision_and_notifies_the_branch_in_one_step(): void
    {
        [$student, $request] = $this->submitOk(['current_study_year_id' => $this->levelYearId(2)]);

        $res = $this->decideRequest($request->id)->assertOk();

        $student->refresh();
        $this->assertSame('ENROLLED_ACTIVE', $student->academic_status);
        $this->assertNotEmpty($student->academic_number);
        $this->assertSame($this->gm->id, (int) $student->approved_by);

        $decision = AdministrativeDecision::where('request_id', $request->id)->firstOrFail();
        $this->assertMatchesRegularExpression('/^AD-\d{4}-\d{6}$/', $decision->decision_number);
        $this->assertSame($decision->decision_number, $res->json('decision.decision_number'));
        $this->assertSame($student->id, (int) $decision->student_id);

        $notice = BranchNotice::where('branch_id', $this->branchA->id)->latest('id')->firstOrFail();
        $this->assertStringContainsString($student->academic_number, $notice->body);
        $this->assertStringContainsString($decision->decision_number, $notice->body);
    }

    public function test_an_approved_request_is_consumed_once(): void
    {
        [$student, $request] = $this->submitOk();
        $this->decideRequest($request->id)->assertOk();
        $number = $student->fresh()->academic_number;

        $this->decideRequest($request->id)->assertStatus(422);

        $this->assertSame($number, $student->fresh()->academic_number);
        $this->assertSame(1, AdministrativeDecision::where('request_id', $request->id)->count());
    }

    public function test_a_blocked_enrollment_rolls_the_whole_decision_back(): void
    {
        [$student, $request] = $this->submitOk();
        StudentDocument::where('student_id', $student->id)->where('is_required', true)->firstOrFail()->delete();

        $this->decideRequest($request->id)->assertStatus(422);

        $this->assertSame('PENDING_HQ', $student->fresh()->academic_status);
        $this->assertSame('PENDING_HQ', $request->fresh()->status);
        $this->assertSame(0, AdministrativeDecision::where('request_id', $request->id)->count());
    }

    public function test_approval_after_the_window_closed_and_the_year_changed_still_enrolls_per_the_stored_year(): void
    {
        [$student, $request] = $this->submitOk();
        $storedYear = (int) $student->enrolled_academic_year_id;
        $this->assertSame($storedYear, (int) $request->payload['academic_year_id']);

        $this->setRegistrationWindow('closed');
        AcademicYear::query()->update(['is_current' => false]);
        AcademicYear::create(['name' => '2027/2028', 'code' => 'AY-NEXT', 'start_date' => '2027-09-01', 'end_date' => '2028-06-30', 'is_current' => true]);

        $this->decideRequest($request->id)->assertOk();

        $student->refresh();
        $this->assertSame('ENROLLED_ACTIVE', $student->academic_status);
        $this->assertNotEmpty($student->academic_number);
        $this->assertSame($storedYear, (int) $student->enrolled_academic_year_id);
    }

    public function test_rejection_keeps_the_data_marks_the_file_rejected_and_tells_the_branch_why(): void
    {
        [$student, $request] = $this->submitOk();
        $documents = StudentDocument::where('student_id', $student->id)->count();

        $this->decideRequest($request->id, 'REJECTED', 'الشهادة غير مصدقة')->assertOk();

        $student->refresh();
        $this->assertSame('REJECTED_REVISION', $student->academic_status);
        $this->assertNull($student->academic_number);
        $this->assertSame($documents, StudentDocument::where('student_id', $student->id)->count());

        $decision = AdministrativeDecision::where('request_id', $request->id)->firstOrFail();
        $this->assertSame('REJECTED', $decision->outcome);
        $this->assertStringContainsString('الشهادة غير مصدقة', BranchNotice::where('branch_id', $this->branchA->id)->latest('id')->firstOrFail()->body);
    }

    public function test_a_rejected_file_can_be_resubmitted_as_a_new_request(): void
    {
        [$student, $request] = $this->submitOk();
        $this->decideRequest($request->id, 'REJECTED', 'الشهادة غير مصدقة')->assertOk();

        $res = $this->actingAs($this->managerA)->postJson("/api/v1/students/{$student->id}/resubmit-exceptional", [
            'justification' => 'أُرفقت الشهادة المصدقة هذه المرة',
        ])->assertCreated();

        $this->assertSame('PENDING_HQ', $student->fresh()->academic_status);
        $this->assertSame(2, AdministrativeRequest::withoutGlobalScopes()->where('student_id', $student->id)->count());
        $newId = $res->json('request.id');
        $this->assertNotSame($request->id, $newId);
        $this->assertSame('REJECTED', $request->fresh()->status);

        $this->decideRequest($newId)->assertOk();
        $this->assertSame('ENROLLED_ACTIVE', $student->fresh()->academic_status);
    }

    public function test_only_a_rejected_file_without_a_number_can_be_resubmitted(): void
    {
        [$student] = $this->submitOk();

        $this->actingAs($this->managerA)->postJson("/api/v1/students/{$student->id}/resubmit-exceptional", ['justification' => 'سبب كافٍ جداً'])
            ->assertStatus(422)->assertJsonPath('code', 'NOT_RESUBMITTABLE');

        $this->actingAs($this->managerA)->postJson("/api/v1/students/{$this->studentA->id}/resubmit-exceptional", ['justification' => 'سبب كافٍ جداً'])
            ->assertStatus(422)->assertJsonPath('code', 'NOT_RESUBMITTABLE');
    }

    public function test_a_resubmission_needs_a_justification(): void
    {
        [$student, $request] = $this->submitOk();
        $this->decideRequest($request->id, 'REJECTED', 'الشهادة غير مصدقة')->assertOk();

        $this->actingAs($this->managerA)->postJson("/api/v1/students/{$student->id}/resubmit-exceptional", ['justification' => 'قصير'])
            ->assertStatus(422)->assertJsonPath('code', 'MISSING_JUSTIFICATION');
    }

    /**
     * Coordinator review 2026-11-07: the HQ "pending registrations" screen still calls approve-hq / reject-hq,
     * and migration 000007 opens a request for every PENDING_HQ file. The legacy buttons must keep working by
     * delegating to the request decision (numbered decision, same canDecide rule) instead of failing with 422.
     */
    public function test_legacy_hq_buttons_delegate_to_the_open_request_decision(): void
    {
        [$student, $request] = $this->submitOk();

        $this->actingAs($this->gm)->postJson("/api/v1/students/{$student->id}/approve-hq")
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('request_id', $request->id);

        $this->assertSame('APPROVED', $request->fresh()->status);
        $this->assertNotNull(\App\Models\AdministrativeDecision::where('request_id', $request->id)->value('decision_number'));
        $this->assertNotNull($student->fresh()->academic_number, 'approval through the legacy button must still enrol and number the student');
    }

    public function test_legacy_reject_button_delegates_and_keeps_the_file(): void
    {
        [$student, $request] = $this->submitOk();

        $this->actingAs($this->gm)->postJson("/api/v1/students/{$student->id}/reject-hq", ['rejection_reason' => 'سبب كافٍ للرفض'])
            ->assertOk()->assertJsonPath('success', true);

        $this->assertSame('REJECTED', $request->fresh()->status);
        $this->assertNotNull(\App\Models\Student::withoutGlobalScopes()->find($student->id), 'C-6: rejected file is kept');
    }

    public function test_legacy_button_without_the_decide_permission_is_refused(): void
    {
        [$student, $request] = $this->submitOk();
        $hqNoDecide = $this->hqUserWithoutDecidePermission();

        $this->actingAs($hqNoDecide)->postJson("/api/v1/students/{$student->id}/approve-hq")->assertStatus(403);
        $this->assertSame(\App\Models\AdministrativeRequest::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_a_branch_user_cannot_decide_the_request(): void
    {
        [, $request] = $this->submitOk();

        $this->decideRequest($request->id, 'APPROVED', null, $this->managerA)->assertStatus(403);
        $this->assertSame('PENDING_HQ', $request->fresh()->status);
    }

    public function test_the_manual_request_number_field_is_gone_from_the_form(): void
    {
        $blade = file_get_contents(resource_path('views/dashboard/sections/students.blade.php'));
        $this->assertStringNotContainsString('admission_request_id', $blade);
        $this->assertStringNotContainsString('رقم طلب الاعتماد', $blade);
    }
}
