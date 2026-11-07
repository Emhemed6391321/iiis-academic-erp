<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeDecision;
use App\Services\StudentTransferWorkflow;
use PHPUnit\Framework\Attributes\Test;

/**
 * R-5 (client decision, INTEGRATION.md section 12): a TRANSFER decision is visible to the RECEIVING branch as well as the
 * sending branch. A third branch still cannot see it (isolation).
 */
class TransferDecisionVisibilityTest extends RegistrationTestCase
{
    private StudentTransferWorkflow $workflow;
    private \App\Models\User $managerC;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workflow = app(StudentTransferWorkflow::class);
        $this->managerC = $this->cloneManager('c', $this->branchC);
    }

    /** A transfer from branch A to branch B approved by HQ: the decision is numbered and belongs to the sending branch. */
    private function approvedTransferDecision(): AdministrativeDecision
    {
        $transfer = $this->workflow->initiateTransfer($this->studentA, $this->branchB->id, 'تغيير مكان السكن للطالب', $this->managerA);
        $this->workflow->reviewAcademicAffairs($transfer->fresh(), 'مستوفٍ للشروط', true, $this->central);
        $this->workflow->acceptDestinationBranch($transfer->fresh(), 'مقبول بالفرع المستقبل', true, $this->managerB);
        $this->workflow->approveHQFinal($transfer->fresh(), 'اعتماد نهائي', $this->central);

        return AdministrativeDecision::withoutGlobalScopes()->where('decision_type', 'TRANSFER')->firstOrFail();
    }

    #[Test]
    public function the_receiving_branch_finds_the_transfer_decision_by_its_number_r5(): void
    {
        $decision = $this->approvedTransferDecision();

        $this->actingAs($this->managerB)->getJson('/api/v1/admin-decisions?number=' . $decision->decision_number)
            ->assertOk()->assertJsonCount(1, 'decisions')
            ->assertJsonPath('decisions.0.decision_type', 'TRANSFER');
    }

    #[Test]
    public function the_receiving_branch_opens_and_prints_the_transfer_decision_r5(): void
    {
        $decision = $this->approvedTransferDecision();

        $this->actingAs($this->managerB)->getJson("/api/v1/admin-decisions/{$decision->decision_number}")
            ->assertOk()
            ->assertJsonPath('decision.decision_number', $decision->decision_number)
            ->assertJsonPath('decision.outcome', 'APPROVED');
    }

    #[Test]
    public function the_receiving_branch_sees_the_transfer_in_the_decisions_list_r5(): void
    {
        $decision = $this->approvedTransferDecision();

        $numbers = collect($this->actingAs($this->managerB)->getJson('/api/v1/admin-decisions')->assertOk()->json('decisions'))
            ->pluck('decision_number')->all();

        $this->assertContains($decision->decision_number, $numbers);
    }

    #[Test]
    public function the_sending_branch_still_sees_the_transfer_decision_r5(): void
    {
        $decision = $this->approvedTransferDecision();

        $this->actingAs($this->managerA)->getJson("/api/v1/admin-decisions/{$decision->decision_number}")->assertOk();
    }

    #[Test]
    public function a_rejected_transfer_is_also_visible_to_the_receiving_branch_r5(): void
    {
        $transfer = $this->workflow->initiateTransfer($this->studentA, $this->branchB->id, 'نقل الطالب', $this->managerA);
        $this->workflow->reviewAcademicAffairs($transfer->fresh(), 'لا تتوافر المبررات', false, $this->central);
        $decision = AdministrativeDecision::withoutGlobalScopes()->where('decision_type', 'TRANSFER')->firstOrFail();

        $this->actingAs($this->managerB)->getJson("/api/v1/admin-decisions/{$decision->decision_number}")
            ->assertOk()->assertJsonPath('decision.outcome', 'REJECTED');
    }

    #[Test]
    public function a_third_branch_still_cannot_see_the_transfer_decision_r5(): void
    {
        $decision = $this->approvedTransferDecision();

        $this->actingAs($this->managerC)->getJson("/api/v1/admin-decisions/{$decision->decision_number}")->assertNotFound();
        $this->actingAs($this->managerC)->getJson('/api/v1/admin-decisions?number=' . $decision->decision_number)
            ->assertOk()->assertJsonCount(0, 'decisions');
        $this->actingAs($this->managerC)->getJson('/api/v1/admin-decisions')
            ->assertOk()->assertJsonCount(0, 'decisions');
    }
}
