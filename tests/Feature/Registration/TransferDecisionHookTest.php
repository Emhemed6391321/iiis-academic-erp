<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\StudentTransfer;
use App\Services\StudentTransferWorkflow;
use PHPUnit\Framework\Attributes\Test;

/**
 * US4.1 / FR-024, FR-027: the four-stage transfer keeps its stages. A numbered TRANSFER decision is issued in the
 * same transaction as the final outcome (HQ approval or any rejection), and the student moves only after approval.
 */
class TransferDecisionHookTest extends RegistrationTestCase
{
    private StudentTransferWorkflow $workflow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workflow = app(StudentTransferWorkflow::class);
    }

    private function initiate(): StudentTransfer
    {
        return $this->workflow->initiateTransfer($this->studentA, $this->branchB->id, 'تغيير مكان السكن للطالب', $this->managerA);
    }

    private function requestFor(StudentTransfer $transfer): ?AdministrativeRequest
    {
        return AdministrativeRequest::withoutGlobalScopes()
            ->where('source_type', 'student_transfers')->where('source_id', $transfer->id)->first();
    }

    private function decisionFor(StudentTransfer $transfer): ?AdministrativeDecision
    {
        $request = $this->requestFor($transfer);

        return $request ? AdministrativeDecision::withoutGlobalScopes()->where('request_id', $request->id)->first() : null;
    }

    #[Test]
    public function the_final_hq_approval_issues_one_decision_and_moves_the_student_only_then(): void
    {
        $transfer = $this->initiate();

        $this->workflow->reviewAcademicAffairs($transfer->fresh(), 'مستوفٍ للشروط', true, $this->central);
        $this->workflow->acceptDestinationBranch($transfer->fresh(), 'مقبول بالفرع', true, $this->managerB);

        $this->assertNull($this->decisionFor($transfer), 'No number before the final outcome.');
        $this->assertSame((int) $this->branchA->id, (int) $this->studentA->fresh()->branch_id, 'The student has not moved before HQ approval (FR-027).');

        $this->workflow->approveHQFinal($transfer->fresh(), 'اعتماد نهائي', $this->central);

        $decision = $this->decisionFor($transfer);
        $this->assertNotNull($decision);
        $this->assertSame('TRANSFER', $decision->decision_type);
        $this->assertSame('APPROVED', $decision->outcome);
        $this->assertSame((int) $this->studentA->id, (int) $decision->student_id);
        $this->assertSame((int) $this->branchA->id, (int) $decision->branch_id, 'The decision belongs to the sending branch.');
        $this->assertMatchesRegularExpression('/^AD-\d{4}-\d{6}$/', (string) $decision->decision_number);
        $this->assertSame((int) $this->branchB->id, (int) $this->studentA->fresh()->branch_id, 'The student moved with the approval.');

        $request = $this->requestFor($transfer);
        $this->assertTrue((bool) $request->workflow_managed);
        $this->assertSame('APPROVED', $request->status);
        $this->assertSame(1, AdministrativeDecision::withoutGlobalScopes()->count(), 'Exactly one decision for the transfer.');
    }

    #[Test]
    public function a_rejection_at_the_academic_review_stage_issues_a_rejected_decision_and_moves_nothing(): void
    {
        $transfer = $this->initiate();

        $this->workflow->reviewAcademicAffairs($transfer->fresh(), 'لا تتوافر المبررات', false, $this->central);

        $decision = $this->decisionFor($transfer);
        $this->assertNotNull($decision, 'A stage-2 rejection is a final outcome and gets a number.');
        $this->assertSame('REJECTED', $decision->outcome);
        $this->assertSame('TRANSFER', $decision->decision_type);
        $this->assertSame((int) $this->branchA->id, (int) $this->studentA->fresh()->branch_id);
    }

    #[Test]
    public function a_rejection_at_the_destination_stage_issues_a_rejected_decision_and_moves_nothing(): void
    {
        $transfer = $this->initiate();
        $this->workflow->reviewAcademicAffairs($transfer->fresh(), 'مستوفٍ', true, $this->central);

        $this->workflow->acceptDestinationBranch($transfer->fresh(), 'لا توجد سعة استيعابية', false, $this->managerB);

        $decision = $this->decisionFor($transfer);
        $this->assertNotNull($decision);
        $this->assertSame('REJECTED', $decision->outcome);
        $this->assertSame((int) $this->branchA->id, (int) $this->studentA->fresh()->branch_id);
        $this->assertSame(1, AdministrativeDecision::withoutGlobalScopes()->count());
    }

    #[Test]
    public function the_transfer_step_route_issues_the_decision_for_a_rejected_memo(): void
    {
        $transfer = $this->initiate();

        $this->actingAs($this->central)->postJson("/api/v1/student-workflow/transfer-request/{$transfer->id}/step", [
            'step' => 'central_memo',
            'memo' => 'لا توجد مبررات كافية.',
            'action' => 'RECOMMEND_REJECT',
        ])->assertOk()->assertJsonPath('status', 'success');

        $this->assertSame('REJECTED', $this->decisionFor($transfer)?->outcome);
    }

    #[Test]
    public function the_same_transfer_is_never_decided_twice(): void
    {
        $transfer = $this->initiate();
        $this->workflow->reviewAcademicAffairs($transfer->fresh(), 'مستوفٍ', true, $this->central);
        $this->workflow->acceptDestinationBranch($transfer->fresh(), 'مقبول', true, $this->managerB);
        $this->workflow->approveHQFinal($transfer->fresh(), 'اعتماد', $this->central);

        try {
            $this->workflow->approveHQFinal($transfer->fresh(), 'اعتماد ثانٍ', $this->central);
        } catch (\Throwable $e) {
            // The stage machine refuses the second approval; the point is that no second number is issued.
        }

        $this->assertSame(1, AdministrativeDecision::withoutGlobalScopes()->count());
    }
}
