<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\BranchNotice;
use App\Models\Student;
use App\Models\StudentStatusHistory;
use App\Services\Registration\RegistrationRequirementsRepository;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Registration\Concerns\BuildsStudentUpdatePayload;

/**
 * T076 / US7 / FR-039..043 / SC-008: core data of an approved student changes only through HQ.
 * Core keys = registration.core_fields (default: names, mother, identity numbers, birth, gender, nationality, section,
 * study type, health, disability). Phone and address stay directly editable.
 */
class CoreDataLockTest extends RegistrationTestCase
{
    use BuildsStudentUpdatePayload;

    protected function setUp(): void
    {
        parent::setUp();
        $this->studentA->forceFill(['father_name' => 'أب', 'birth_place' => 'طرابلس'])->saveQuietly();
        $this->studentA->refresh();
    }

    private function putAs($user, Student $s, array $overrides)
    {
        return $this->actingAs($user)->putJson("/api/v1/students/{$s->id}", $this->storedUpdatePayload($s, $overrides));
    }

    private function requestFor(Student $s, array $changes, string $reason = 'تصحيح مكان الميلاد بعد مراجعة الوثيقة', array $extra = [])
    {
        return $this->actingAs($this->managerA)->post("/api/v1/students/{$s->id}/core-change-requests",
            array_merge(['changes' => $changes, 'reason' => $reason], $extra), ['Accept' => 'application/json']);
    }

    private function coreRequest(): AdministrativeRequest
    {
        return AdministrativeRequest::withoutGlobalScopes()->where('request_type', 'CORE_DATA_CHANGE')->latest('id')->firstOrFail();
    }

    #[Test]
    public function a_branch_edit_of_a_core_field_after_approval_needs_a_reason_and_saves_nothing(): void
    {
        // R-6 (client decision): the branch no longer gets a blanket CORE_DATA_LOCKED. A core change is filed as a
        // request, and that needs the reason first, so the refusal is REASON_REQUIRED (request_flow) and nothing is written.
        $this->putAs($this->managerA, $this->studentA, ['birth_place' => 'بنغازي'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'REASON_REQUIRED')
            ->assertJsonPath('request_flow', true)
            ->assertJsonPath('fields.0', 'birth_place');

        $this->assertSame('طرابلس', $this->studentA->fresh()->birth_place, 'nothing is written');
    }

    #[Test]
    public function a_branch_edit_of_a_non_core_field_after_approval_is_saved_directly(): void
    {
        $this->putAs($this->managerA, $this->studentA, ['phone' => '0915555555', 'address' => 'حي الأندلس'])->assertOk();

        $this->assertSame('0915555555', $this->studentA->fresh()->phone);
        $this->assertSame('حي الأندلس', $this->studentA->fresh()->address);
    }

    #[Test]
    public function before_approval_a_branch_edit_of_a_core_field_is_saved_as_today(): void
    {
        $draft = $this->makeStudentIn($this->branchA, '100000000222', 'NEW_DRAFT');
        $draft->forceFill(['birth_place' => 'طرابلس'])->saveQuietly();

        $this->putAs($this->managerA, $draft->fresh(), ['birth_place' => 'مصراتة'])->assertOk();

        $this->assertSame('مصراتة', $draft->fresh()->birth_place);
        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->count(), 'no request is needed before approval');
    }

    #[Test]
    public function a_core_change_request_is_recorded_and_nothing_is_applied_before_hq_approval(): void
    {
        $this->requestFor($this->studentA, ['birth_place' => 'بنغازي'])->assertCreated();

        $request = $this->coreRequest();
        $this->assertSame('PENDING_HQ', $request->status);
        $this->assertSame($this->studentA->id, (int) $request->student_id);
        $this->assertSame(['old' => 'طرابلس', 'new' => 'بنغازي'], $request->payload['changes']['birth_place']);
        $this->assertSame('طرابلس', $this->studentA->fresh()->birth_place);
        $this->assertSame(0, AdministrativeDecision::withoutGlobalScopes()->count());
    }

    #[Test]
    public function hq_approval_applies_only_the_approved_fields_and_audits_old_new_reason_request_and_approver(): void
    {
        $this->requestFor($this->studentA, ['birth_place' => 'بنغازي', 'father_name' => 'عبدالله'])->assertCreated();
        $request = $this->coreRequest();

        $this->actingAs($this->gm)->postJson("/api/v1/admin-requests/{$request->id}/decide", [
            'outcome' => 'APPROVED', 'approved_fields' => ['birth_place'],
        ])->assertOk()->assertJsonPath('decision.outcome', 'APPROVED');

        $fresh = $this->studentA->fresh();
        $this->assertSame('بنغازي', $fresh->birth_place);
        $this->assertSame('أب', $fresh->father_name, 'an unticked field is not applied');

        $audit = DB::table('system_audit_trails')->where('event_type', 'CORE_DATA_CHANGED')->where('entity_id', (string) $this->studentA->id)->first();
        $this->assertNotNull($audit, 'CORE_DATA_CHANGED is written');
        $this->assertSame($request->request_no, $audit->request_no);
        $this->assertSame((int) $this->gm->id, (int) $audit->approver_id);
        $this->assertSame('تصحيح مكان الميلاد بعد مراجعة الوثيقة', $audit->reason);
        $this->assertSame(['birth_place' => 'طرابلس'], json_decode($audit->old_values, true));
        $this->assertSame(['birth_place' => 'بنغازي'], json_decode($audit->new_values, true));

        $this->assertSame(1, StudentStatusHistory::where('student_id', $this->studentA->id)->where('event_type', 'DATA_UPDATE')->count());
    }

    #[Test]
    public function an_identity_collision_at_approval_is_refused_and_the_request_stays_pending(): void
    {
        // The identity becomes taken AFTER the request was filed; the check at execution must refuse it.
        $this->requestFor($this->studentA, ['national_id' => '100000000333'])->assertCreated();
        $this->makeStudentIn($this->branchB, '100000000333');
        $request = $this->coreRequest();

        $this->actingAs($this->gm)->postJson("/api/v1/admin-requests/{$request->id}/decide", ['outcome' => 'APPROVED'])
            ->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_IDENTITY');

        $this->assertSame('PENDING_HQ', $request->fresh()->status);
        $this->assertSame('100000000001', $this->studentA->fresh()->national_id);
        $this->assertSame(0, AdministrativeDecision::withoutGlobalScopes()->count());
    }

    #[Test]
    public function a_request_for_an_identity_already_taken_is_refused_at_submission(): void
    {
        $this->makeStudentIn($this->branchB, '100000000444');
        $this->requestFor($this->studentA, ['national_id' => '100000000444'])->assertStatus(409)->assertJsonPath('code', 'DUPLICATE_IDENTITY');
        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->count());
    }

    #[Test]
    public function a_rejection_keeps_the_data_and_notifies_the_branch_with_the_reason(): void
    {
        $this->requestFor($this->studentA, ['birth_place' => 'بنغازي'])->assertCreated();
        $request = $this->coreRequest();

        $this->actingAs($this->gm)->postJson("/api/v1/admin-requests/{$request->id}/decide", [
            'outcome' => 'REJECTED', 'notes' => 'الوثيقة المرفقة لا تطابق البيانات',
        ])->assertOk();

        $this->assertSame('طرابلس', $this->studentA->fresh()->birth_place);
        $notice = BranchNotice::where('branch_id', $this->branchA->id)->latest('id')->first();
        $this->assertStringContainsString('الوثيقة المرفقة لا تطابق', $notice->body);
    }

    #[Test]
    public function a_request_with_no_effective_change_is_refused(): void
    {
        $this->requestFor($this->studentA, ['birth_place' => 'طرابلس'])
            ->assertStatus(422)->assertJsonPath('code', 'NO_EFFECTIVE_CHANGE');
        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->count());
    }

    #[Test]
    public function a_non_core_field_cannot_go_through_a_core_change_request(): void
    {
        $this->requestFor($this->studentA, ['phone' => '0915555555'])
            ->assertStatus(422)->assertJsonPath('code', 'NOT_CORE_FIELD')->assertJsonPath('fields.0', 'phone');
    }

    #[Test]
    public function a_second_request_while_one_is_pending_is_refused(): void
    {
        $this->requestFor($this->studentA, ['birth_place' => 'بنغازي'])->assertCreated();

        $this->requestFor($this->studentA, ['birth_place' => 'مصراتة'])
            ->assertStatus(409)->assertJsonPath('code', 'PENDING_REQUEST_EXISTS');
    }

    #[Test]
    public function an_hq_direct_edit_needs_a_reason_and_issues_a_numbered_decision_with_the_audit_trail(): void
    {
        $this->putAs($this->gm, $this->studentA, ['birth_place' => 'بنغازي'])
            ->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->assertSame('طرابلس', $this->studentA->fresh()->birth_place);

        $res = $this->putAs($this->gm, $this->studentA, ['birth_place' => 'بنغازي', 'reason' => 'تصحيح بعد مطابقة الوثيقة الأصلية'])
            ->assertOk();

        $this->assertMatchesRegularExpression('/^AD-\d{4}-\d{6}$/', (string) $res->json('decision.decision_number'));
        $this->assertSame('بنغازي', $this->studentA->fresh()->birth_place);

        $audit = DB::table('system_audit_trails')->where('event_type', 'CORE_DATA_CHANGED')->where('entity_id', (string) $this->studentA->id)->first();
        $this->assertNotNull($audit);
        $this->assertSame((int) $this->gm->id, (int) $audit->approver_id);
        $this->assertNotEmpty($audit->request_no);
        $this->assertSame('تصحيح بعد مطابقة الوثيقة الأصلية', $audit->reason);
    }

    #[Test]
    public function the_core_field_list_is_editable_and_a_newly_listed_field_is_locked(): void
    {
        $this->actingAs($this->gm)->putJson('/api/v1/settings/registration-core-fields', [
            'fields' => array_merge(RegistrationRequirementsRepository::CORE_CATALOG, ['phone']),
            'reason' => 'إضافة الهاتف إلى الحقول الأساسية بقرار الإدارة',
        ])->assertOk();

        // R-6: a mixed save by the branch files a request (it needs a reason first), so the code is REASON_REQUIRED here.
        $this->putAs($this->managerA, $this->studentA, ['phone' => '0915555555'])
            ->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
    }
}
