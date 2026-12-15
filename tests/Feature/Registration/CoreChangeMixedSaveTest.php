<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Registration\Concerns\BuildsStudentUpdatePayload;

/**
 * R-6 (client decision, INTEGRATION.md section 12): after approval, a BRANCH edit that mixes core and non-core fields
 * saves the non-core fields directly AND files a CORE_DATA_CHANGE request for the core fields in the same action.
 * One message reports both (saved + request number). Core fields never change before HQ approval.
 * Before this decision the whole save was refused with 422 CORE_DATA_LOCKED; those assertions were rewritten.
 */
class CoreChangeMixedSaveTest extends RegistrationTestCase
{
    use BuildsStudentUpdatePayload;

    private const REASON = 'تصحيح مكان الميلاد بعد مراجعة الوثيقة';

    protected function setUp(): void
    {
        parent::setUp();
        $this->studentA->forceFill(['birth_place' => 'طرابلس', 'phone' => '0910000000'])->saveQuietly();
        $this->studentA->refresh();
    }

    private function putAs($user, array $overrides)
    {
        return $this->actingAs($user)->putJson("/api/v1/students/{$this->studentA->id}", $this->storedUpdatePayload($this->studentA->fresh(), $overrides));
    }

    private function coreRequests()
    {
        return AdministrativeRequest::withoutGlobalScopes()->where('request_type', AdministrativeRequest::TYPE_CORE_DATA_CHANGE)->get();
    }

    #[Test]
    public function a_mixed_branch_edit_saves_the_non_core_fields_and_files_one_core_request_r6(): void
    {
        $res = $this->putAs($this->managerA, ['phone' => '0915555555', 'birth_place' => 'بنغازي', 'reason' => self::REASON])
            ->assertOk()->assertJsonPath('success', true);

        $fresh = $this->studentA->fresh();
        $this->assertSame('0915555555', $fresh->phone, 'the non-core field is saved directly');
        $this->assertSame('طرابلس', $fresh->birth_place, 'the core field is NOT applied before approval');

        $requests = $this->coreRequests();
        $this->assertCount(1, $requests, 'exactly one core request');
        $request = $requests->first();
        $this->assertSame(AdministrativeRequest::STATUS_PENDING, $request->status);
        $this->assertSame((int) $this->studentA->id, (int) $request->student_id);
        $this->assertSame(['old' => 'طرابلس', 'new' => 'بنغازي'], $request->payload['changes']['birth_place']);
        $this->assertArrayNotHasKey('phone', $request->payload['changes'], 'the non-core field is not part of the request');

        $res->assertJsonPath('core_request.request_no', $request->request_no);
        $this->assertStringContainsString($request->request_no, (string) $res->json('message'), 'one message carries the request number');
        $this->assertStringContainsString('تم حفظ', (string) $res->json('message'));
        $this->assertSame(0, AdministrativeDecision::withoutGlobalScopes()->count(), 'no decision before HQ decides');
    }

    /** Reported 2026-11-12: a branch changed an approved student from regular to intisab directly. It must go to HQ. */
    #[Test]
    public function a_branch_cannot_change_the_enrollment_type_of_an_approved_student_directly(): void
    {
        $this->studentA->forceFill(['study_type' => 'REGULAR'])->saveQuietly();

        $this->putAs($this->managerA, ['study_type' => 'INTISAB', 'reason' => 'الطالب يرغب في التحول إلى الانتساب'])->assertOk();

        $this->assertSame('REGULAR', $this->studentA->fresh()->study_type, 'the type is not changed before HQ approval');
        $request = $this->coreRequests()->sole();
        $this->assertSame(AdministrativeRequest::STATUS_PENDING, $request->status);
        $this->assertSame(['old' => 'REGULAR', 'new' => 'INTISAB'], $request->payload['changes']['study_type']);
    }

    #[Test]
    public function a_core_only_branch_edit_files_the_request_and_applies_nothing_r6(): void
    {
        $this->putAs($this->managerA, ['birth_place' => 'بنغازي', 'reason' => self::REASON])->assertOk()
            ->assertJsonPath('core_request.request_no', $this->coreRequests()->first()?->request_no);

        $this->assertSame('طرابلس', $this->studentA->fresh()->birth_place);
        $this->assertCount(1, $this->coreRequests());
    }

    #[Test]
    public function a_mixed_edit_without_a_reason_is_refused_before_anything_is_saved_r6(): void
    {
        $this->putAs($this->managerA, ['phone' => '0915555555', 'birth_place' => 'بنغازي'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'REASON_REQUIRED')
            ->assertJsonPath('request_flow', true)
            ->assertJsonPath('fields.0', 'birth_place');

        $this->assertSame('0910000000', $this->studentA->fresh()->phone, 'nothing is half-saved');
        $this->assertSame('طرابلس', $this->studentA->fresh()->birth_place);
        $this->assertCount(0, $this->coreRequests());
    }

    #[Test]
    public function a_pending_core_request_refuses_the_whole_mixed_save_r6(): void
    {
        $this->actingAs($this->managerA)->post("/api/v1/students/{$this->studentA->id}/core-change-requests", [
            'changes' => ['birth_place' => 'بنغازي'], 'reason' => self::REASON,
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->putAs($this->managerA, ['phone' => '0915555555', 'birth_place' => 'مصراتة', 'reason' => 'سبب آخر للتعديل المختلط'])
            ->assertStatus(409)->assertJsonPath('code', 'PENDING_REQUEST_EXISTS');

        $this->assertSame('0910000000', $this->studentA->fresh()->phone, 'the non-core part is not saved either');
        $this->assertCount(1, $this->coreRequests());
    }

    #[Test]
    public function a_non_core_only_branch_edit_is_saved_and_files_nothing_r6(): void
    {
        $this->putAs($this->managerA, ['phone' => '0915555555', 'address' => 'حي الأندلس'])->assertOk()
            ->assertJsonMissingPath('core_request');

        $this->assertSame('0915555555', $this->studentA->fresh()->phone);
        $this->assertCount(0, $this->coreRequests());
    }

    #[Test]
    public function an_hq_mixed_edit_still_applies_both_with_one_numbered_decision_r6(): void
    {
        $res = $this->putAs($this->gm, ['phone' => '0915555555', 'birth_place' => 'بنغازي', 'reason' => self::REASON])->assertOk();

        $this->assertSame('بنغازي', $this->studentA->fresh()->birth_place, 'HQ applies the core change at once');
        $this->assertSame('0915555555', $this->studentA->fresh()->phone);
        $this->assertMatchesRegularExpression('/^AD-\d{4}-\d{6}$/', (string) $res->json('decision.decision_number'));
        $this->assertCount(0, $this->coreRequests()->where('status', AdministrativeRequest::STATUS_PENDING), 'HQ files no PENDING request: its direct decision is already approved');
    }

    #[Test]
    public function the_branch_screens_show_the_saved_and_request_message_and_the_combined_action_r6(): void
    {
        $html = $this->withDashboardScript($this->actingAs($this->managerA)->get('/')->assertOk()->getContent());

        $this->assertStringContainsString('data.core_request', $html, 'the save reads the core request of a mixed save');
        $this->assertStringContainsString('data-core-save-with-request', $html, 'the lock box offers the one-action save for the branch');
        $this->assertStringContainsString('حفظ التعديل وطلب تعديل البيانات', $html);
    }
}
