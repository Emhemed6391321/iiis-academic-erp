<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeDecision;
use App\Services\AdminRequests\DecisionIssuer;
use PHPUnit\Framework\Attributes\Test;

/**
 * US4.9 / US4.10 / FR-026: a decision is found by its number from the central office and from the owning branch,
 * the owning branch can read and print it, a foreign branch gets 404, and no endpoint edits or deletes it.
 */
class AdminDecisionLookupTest extends RegistrationTestCase
{
    private function decision(): AdministrativeDecision
    {
        return app(DecisionIssuer::class)->issueDirect('CORE_DATA_CHANGE', [
            'student' => $this->studentA,
            'justification' => 'تعديل رقم هاتف الطالب بطلب من الفرع',
        ], 'APPROVED', $this->gm, 'اعتماد التعديل');
    }

    #[Test]
    public function the_central_office_finds_the_decision_with_its_request_and_student(): void
    {
        $decision = $this->decision();

        $res = $this->actingAs($this->gm)
            ->getJson('/api/v1/admin-decisions?number=' . $decision->decision_number)
            ->assertOk();

        $row = collect($res->json('decisions'))->firstWhere('decision_number', $decision->decision_number);
        $this->assertNotNull($row, 'Search by number returns the decision.');
        $this->assertSame('CORE_DATA_CHANGE', $row['decision_type']);
        $this->assertSame($decision->request->request_no, $row['request_no']);
        $this->assertSame((int) $this->studentA->id, (int) $row['student']['id']);
    }

    #[Test]
    public function the_owning_branch_opens_and_prints_the_decision_with_its_text_and_issuer(): void
    {
        $decision = $this->decision();

        $res = $this->actingAs($this->managerA)
            ->getJson("/api/v1/admin-decisions/{$decision->decision_number}")
            ->assertOk();

        $res->assertJsonPath('decision.decision_number', $decision->decision_number)
            ->assertJsonPath('issuer.name', $this->gm->name);
        $this->assertNotEmpty($res->json('letterhead.institute_name'), 'The print carries the letterhead from the server.');
        $this->assertNotEmpty($res->json('letterhead.logo_url'));
        $text = (string) $res->json('text');
        $this->assertStringContainsString($decision->decision_number, $text, 'FR-026 / US4.9: the text carries the number.');
        $this->assertStringContainsString(\App\Support\InstituteClock::show($decision->issued_at, 'Y-m-d'), $text, 'The text carries the date.');
        $this->assertStringContainsString('الموافقة على', $text);
        $this->assertStringContainsString($this->studentA->full_name, $text);
    }

    #[Test]
    public function a_foreign_branch_cannot_open_the_decision_or_find_it_by_number(): void
    {
        $decision = $this->decision();

        $this->actingAs($this->managerB)->getJson("/api/v1/admin-decisions/{$decision->decision_number}")->assertNotFound();
        $this->actingAs($this->managerB)->getJson('/api/v1/admin-decisions?number=' . $decision->decision_number)
            ->assertOk()->assertJsonCount(0, 'decisions');
    }

    #[Test]
    public function decisions_cannot_be_edited_or_deleted_through_the_api(): void
    {
        $decision = $this->decision();
        $url = "/api/v1/admin-decisions/{$decision->decision_number}";

        foreach (['putJson', 'patchJson', 'deleteJson'] as $method) {
            $this->actingAs($this->gm)->{$method}($url, ['notes' => 'تعديل'])->assertStatus(405);
        }

        $this->assertSame('APPROVED', AdministrativeDecision::withoutGlobalScopes()->find($decision->id)->outcome);
    }
}
