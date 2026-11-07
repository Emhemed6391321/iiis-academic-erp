<?php

namespace Tests\Feature\Registration;

use App\Models\OfficialDocumentSignatory;
use App\Services\AdminRequests\DecisionIssuer;
use Database\Seeders\OfficialSignatoriesSeeder;
use PHPUnit\Framework\Attributes\Test;

/**
 * T064 / memory rule (printed signatures come from the server): the decision print carries the signatories of the
 * administrative_decision document code from the server directory. A client value never replaces them.
 */
class AdminDecisionSignatoriesTest extends RegistrationTestCase
{
    #[Test]
    public function the_seeder_adds_the_administrative_decision_slots_once(): void
    {
        $this->seed(OfficialSignatoriesSeeder::class);
        $this->seed(OfficialSignatoriesSeeder::class);

        $this->assertSame(2, OfficialDocumentSignatory::where('document_code', 'administrative_decision')->count());
    }

    #[Test]
    public function the_print_payload_carries_the_server_signatories_and_ignores_client_values(): void
    {
        $this->seed(OfficialSignatoriesSeeder::class);
        $decision = app(DecisionIssuer::class)->issueDirect('CORE_DATA_CHANGE', [
            'student' => $this->studentA, 'justification' => 'تعديل عنوان الطالب بطلب من الفرع',
        ], 'APPROVED', $this->gm, 'اعتماد');

        $res = $this->actingAs($this->managerA)
            ->getJson("/api/v1/admin-decisions/{$decision->decision_number}?signatories[issued_by][title]=مزوّر&signatory_name=مزوّر")
            ->assertOk();

        $slot = OfficialDocumentSignatory::where('document_code', 'administrative_decision')->where('slot_key', 'issued_by')->firstOrFail();
        $this->assertSame($slot->custom_title_override, $res->json('signatories.issued_by.title'));
        $this->assertNotSame('مزوّر', $res->json('signatories.issued_by.title'));
        $this->assertArrayNotHasKey('signatory_name', (array) $res->json());
    }
}
