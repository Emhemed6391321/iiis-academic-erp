<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use PHPUnit\Framework\Attributes\Test;

/**
 * US4.2 / FR-024: a change of enrollment status or study type always leaves a numbered decision.
 * Decision-only hook: the existing screens and their effects are unchanged, the decision is added next to them.
 */
class StudyTypeAndStatusDecisionTest extends RegistrationTestCase
{
    private function decisionForSource(string $sourceType, int $sourceId): ?AdministrativeDecision
    {
        $request = AdministrativeRequest::withoutGlobalScopes()
            ->where('source_type', $sourceType)->where('source_id', $sourceId)->first();

        return $request ? AdministrativeDecision::withoutGlobalScopes()->where('request_id', $request->id)->first() : null;
    }

    #[Test]
    public function an_hq_direct_study_type_change_is_applied_and_numbered_in_the_response(): void
    {
        $res = $this->actingAs($this->gm)->postJson("/api/v1/students/{$this->studentA->id}/file/change-study-type", [
            'new_type' => 'INTISAB',
            'reason' => 'تغيير صفة القيد بقرار مباشر من الإدارة',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertMatchesRegularExpression('/^AD-\d{4}-\d{6}$/', (string) $res->json('decision.decision_number'));
        $decision = AdministrativeDecision::withoutGlobalScopes()->where('decision_number', $res->json('decision.decision_number'))->firstOrFail();
        $this->assertSame('ENROLLMENT_TYPE_CHANGE', $decision->decision_type);
        $this->assertSame((int) $this->studentA->id, (int) $decision->student_id);
        $this->assertSame((int) $this->branchA->id, (int) $decision->branch_id);
        $this->assertSame('INTISAB', $this->studentA->fresh()->study_type, 'The effect is applied as before.');
    }

    #[Test]
    public function the_final_approval_of_a_study_type_request_issues_its_decision(): void
    {
        $request = $this->makeSystemRequest($this->studentA);

        $this->actingAs($this->hqUser)->postJson("/api/v1/student-workflow/system-request/{$request->id}/action", [
            'action' => 'APPROVE',
            'decision_notes' => 'موافق على تغيير الصفة',
        ])->assertOk();

        $decision = $this->decisionForSource('study_type_change_requests', $request->id);
        $this->assertNotNull($decision, 'Final approval must issue a decision.');
        $this->assertSame('ENROLLMENT_TYPE_CHANGE', $decision->decision_type);
        $this->assertSame('APPROVED', $decision->outcome);
        $this->assertSame('INTISAB', $this->studentA->fresh()->study_type);
    }

    #[Test]
    public function the_final_rejection_of_a_study_type_request_issues_a_rejected_decision_and_changes_nothing(): void
    {
        $request = $this->makeSystemRequest($this->studentA);

        $this->actingAs($this->hqUser)->postJson("/api/v1/student-workflow/system-request/{$request->id}/action", [
            'action' => 'REJECT',
            'decision_notes' => 'لا تتوافر الشروط',
        ])->assertOk();

        $decision = $this->decisionForSource('study_type_change_requests', $request->id);
        $this->assertSame('REJECTED', $decision?->outcome);
        $this->assertSame('REGULAR', $this->studentA->fresh()->study_type);
    }

    #[Test]
    public function an_hq_direct_status_change_issues_an_enrollment_status_decision(): void
    {
        $res = $this->actingAs($this->gm)->postJson("/api/v1/students/{$this->studentA->id}/file/change-status", [
            'new_status' => 'SUSPENDED',
            'reason' => 'إيقاف القيد بقرار مباشر من الإدارة',
        ])->assertOk()->assertJsonPath('success', true);

        $decision = AdministrativeDecision::withoutGlobalScopes()->where('decision_number', $res->json('decision.decision_number'))->firstOrFail();
        $this->assertSame('ENROLLMENT_STATUS_CHANGE', $decision->decision_type);
        $this->assertSame('APPROVED', $decision->outcome);
        $this->assertSame('SUSPENDED', $this->studentA->fresh()->academic_status);
    }

    #[Test]
    public function the_final_approval_of_a_status_request_issues_its_decision_and_suspends_the_student(): void
    {
        $request = $this->makeStatusRequest($this->studentA);

        $this->actingAs($this->hqUser)->postJson("/api/v1/student-workflow/status-request/{$request->id}/action", [
            'action' => 'APPROVE',
            'decision_notes' => 'موافق على الإيقاف',
        ])->assertOk();

        $decision = $this->decisionForSource('enrollment_status_requests', $request->id);
        $this->assertSame('ENROLLMENT_STATUS_CHANGE', $decision?->decision_type);
        $this->assertSame('APPROVED', $decision?->outcome);
        $this->assertSame('SUSPENDED', $this->studentA->fresh()->academic_status);
    }
}
