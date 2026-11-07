<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\Student;
use App\Models\SystemAuditTrail;
use App\Services\AdministrativeRequestService;
use App\Services\AdminRequests\DecisionIssuer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * US4.1-US4.8 / FR-024..FR-028: every numbered administrative type issues one unique decision per outcome.
 * The decision carries its type, student and branch, is ledgered with the request number and the approver,
 * and nothing takes effect before the approval.
 */
class AdminDecisionTypesTest extends RegistrationTestCase
{
    private AdministrativeRequestService $requests;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requests = app(AdministrativeRequestService::class);
    }

    /** Request-path types (decided through AdministrativeRequestService::decide). */
    public static function requestTypes(): array
    {
        return [
            'age exception (US4.3)' => ['AGE_EXCEPTION'],
            'grade level (US4.5)' => ['GRADE_LEVEL_ENROLLMENT'],
            'late registration (US4.6)' => ['LATE_REGISTRATION'],
            'non libyan (US4.6)' => ['NON_LIBYAN_REGISTRATION'],
            'core data change (US7 type)' => ['CORE_DATA_CHANGE'],
            'exceptional year (US4.4)' => ['EXCEPTIONAL_YEAR'],
        ];
    }

    /** Types whose status is decided by an existing workflow (DecisionIssuer::issue). */
    public static function workflowTypes(): array
    {
        return [
            'transfer (US4.1)' => ['TRANSFER', 'student_transfers'],
            'enrollment status (US4.2)' => ['ENROLLMENT_STATUS_CHANGE', 'enrollment_status_requests'],
            'enrollment type (US4.2)' => ['ENROLLMENT_TYPE_CHANGE', 'study_type_change_requests'],
        ];
    }

    private function submitted(string $type, Student $student, array $extra = []): AdministrativeRequest
    {
        return $this->requests->submit(array_merge([
            'request_type' => $type,
            'subject_name' => (string) $student->full_name,
            'national_id' => $student->national_id,
            'justification' => 'سبب كافٍ لإصدار القرار الإداري',
            'student_id' => $student->id,
        ], $extra), $this->branchA->id, $this->managerA);
    }

    private function assertDecisionShape(AdministrativeDecision $decision, string $type, Student $student, string $outcome): void
    {
        $this->assertMatchesRegularExpression('/^AD-\d{4}-\d{6}$/', (string) $decision->decision_number);
        $this->assertSame($type, $decision->decision_type);
        $this->assertSame($student->id, (int) $decision->student_id);
        $this->assertSame($this->branchA->id, (int) $decision->branch_id);
        $this->assertSame($outcome, $decision->outcome);
    }

    #[Test]
    #[DataProvider('requestTypes')]
    public function a_request_path_type_issues_a_numbered_decision_for_approval_and_for_rejection(string $type): void
    {
        $approvedStudent = $this->makeStudentIn($this->branchA, '1100000001');
        $rejectedStudent = $this->makeStudentIn($this->branchA, '1100000002');

        $approvedRequest = $this->submitted($type, $approvedStudent);
        $rejectedRequest = $this->submitted($type, $rejectedStudent);

        $approved = $this->requests->decide($approvedRequest, $this->gm, 'APPROVED', 'موافق');
        $rejected = $this->requests->decide($rejectedRequest, $this->gm, 'REJECTED', 'لا تتوافر الشروط');

        $this->assertDecisionShape($approved, $type, $approvedStudent, 'APPROVED');
        $this->assertDecisionShape($rejected, $type, $rejectedStudent, 'REJECTED');
        $this->assertNotSame($approved->decision_number, $rejected->decision_number, 'FR-025: two decisions never share a number.');
        $this->assertSame(2, AdministrativeDecision::withoutGlobalScopes()->count());
    }

    #[Test]
    #[DataProvider('requestTypes')]
    public function nothing_is_decided_or_changed_before_the_approval(string $type): void
    {
        $student = $this->makeStudentIn($this->branchA, '1100000003');
        $before = $student->fresh()->only(['academic_status', 'academic_number', 'study_type', 'branch_id']);

        $request = $this->submitted($type, $student);

        $this->assertSame(AdministrativeRequest::STATUS_PENDING, $request->fresh()->status);
        $this->assertSame(0, AdministrativeDecision::withoutGlobalScopes()->count(), 'FR-027: a pending request has no decision.');
        $this->assertSame($before, $student->fresh()->only(['academic_status', 'academic_number', 'study_type', 'branch_id']), 'FR-027: no effect before approval.');
    }

    #[Test]
    #[DataProvider('requestTypes')]
    public function every_decision_is_ledgered_with_the_request_number_and_the_approver(string $type): void
    {
        $student = $this->makeStudentIn($this->branchA, '1100000004');
        $request = $this->submitted($type, $student);

        $this->requests->decide($request->fresh(), $this->gm, 'APPROVED', 'موافق');

        $request->refresh();
        $entry = SystemAuditTrail::where('event_type', 'ADMIN_DECISION_ISSUED')->latest('id')->first();
        $this->assertNotNull($entry, 'FR-028: the decision must be in the protected ledger.');
        $this->assertSame($request->request_no, $entry->request_no);
        $this->assertSame($this->gm->id, (int) $entry->approver_id);
    }

    #[Test]
    #[DataProvider('workflowTypes')]
    public function a_workflow_managed_type_issues_one_decision_per_outcome(string $type, string $sourceType): void
    {
        $student = $this->makeStudentIn($this->branchA, '1100000005');
        $issuer = app(DecisionIssuer::class);

        $approved = $issuer->issue($type, [
            'type' => $sourceType, 'id' => 1, 'student' => $student, 'branch_id' => $this->branchA->id, 'summary' => 'قرار مسار',
        ], 'APPROVED', $this->gm, 'بالموافقة');
        $rejected = $issuer->issue($type, [
            'type' => $sourceType, 'id' => 2, 'student' => $student, 'branch_id' => $this->branchA->id, 'summary' => 'قرار مسار',
        ], 'REJECTED', $this->gm, 'بالرفض');

        $this->assertDecisionShape($approved, $type, $student, 'APPROVED');
        $this->assertDecisionShape($rejected, $type, $student, 'REJECTED');
        $this->assertNotSame($approved->decision_number, $rejected->decision_number);

        $request = AdministrativeRequest::withoutGlobalScopes()->where('source_type', $sourceType)->where('source_id', 1)->firstOrFail();
        $this->assertTrue((bool) $request->workflow_managed, 'Decision-only rows are flagged workflow_managed.');
    }

    #[Test]
    public function a_correction_refers_to_the_decision_it_supersedes_and_leaves_it_unchanged(): void
    {
        $student = $this->makeStudentIn($this->branchA, '1100000006');
        $original = app(DecisionIssuer::class)->issueDirect('CORE_DATA_CHANGE', [
            'student' => $student, 'justification' => 'تعديل مبدئي للبيانات الأساسية',
        ], 'APPROVED', $this->gm, 'اعتماد أولي');
        $originalBefore = AdministrativeDecision::withoutGlobalScopes()->find($original->id)->toArray();

        $request = $this->submitted('DECISION_CORRECTION', $student, [
            'justification' => 'تصحيح القرار السابق',
            'payload' => ['supersedes_decision_id' => $original->id],
        ]);
        $correction = $this->requests->decide($request, $this->gm, 'APPROVED', 'تم التصحيح');

        $this->assertDecisionShape($correction, 'DECISION_CORRECTION', $student, 'APPROVED');
        $this->assertSame($original->id, (int) $correction->supersedes_decision_id);
        $this->assertSame($originalBefore, AdministrativeDecision::withoutGlobalScopes()->find($original->id)->toArray(), 'FR-026: the superseded decision is untouched.');
    }

    #[Test]
    public function a_correction_of_a_missing_decision_is_refused_and_issues_no_number(): void
    {
        $student = $this->makeStudentIn($this->branchA, '1100000007');
        $request = $this->submitted('DECISION_CORRECTION', $student, [
            'justification' => 'تصحيح قرار غير موجود',
            'payload' => ['supersedes_decision_id' => 999999],
        ]);

        try {
            $this->requests->decide($request, $this->gm, 'APPROVED', 'تصحيح');
            $this->fail('A correction must point at an existing decision.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('supersedes_decision_id', $e->errors());
        }

        $this->assertSame(0, AdministrativeDecision::withoutGlobalScopes()->count(), 'The failed decision rolls back its number (no hole).');
        $this->assertSame(AdministrativeRequest::STATUS_PENDING, $request->fresh()->status);
    }

    #[Test]
    public function an_exceptional_year_decision_leaves_the_request_unconsumed_for_the_later_stage(): void
    {
        $student = $this->makeStudentIn($this->branchA, '1100000008');
        $request = $this->submitted('EXCEPTIONAL_YEAR', $student);

        $this->requests->decide($request, $this->gm, 'APPROVED', 'سنة استثنائية');

        $this->assertNull($request->fresh()->consumed_at, 'US4.4: the effect is consumed later by 005 through consumed_at.');
    }
}
