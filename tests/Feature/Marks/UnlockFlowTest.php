<?php

namespace Tests\Feature\Marks;

use App\Models\AdministrativeRequest;
use App\Models\Marks\UnlockRequest;
use Illuminate\Support\Facades\DB;

/** T060: request, central decision through the 002 registry, rejection and cancellation of a single-cell unlock (US5.1, US5.2, US5.6, US5.7). */
class UnlockFlowTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;
    use BuildsUnlockRequests;

    public function test_a_request_with_the_five_fields_gets_a_ur_number_and_waits_for_the_central_decision(): void
    {
        $sheet = $this->lockedSheet();
        [$cell] = $this->cells($sheet);

        $r = $this->requestUnlock($cell)->assertStatus(201)->assertJson(['success' => true, 'data' => ['status' => 'PENDING']]);

        $this->assertMatchesRegularExpression('/^UR-\d{4}-\d{6}$/', $r->json('data.request_number'));
        $row = UnlockRequest::withoutGlobalScopes()->findOrFail($r->json('data.id'));
        $this->assertSame($cell->id, (int) $row->mark_id);
        $this->assertSame($cell->enrollment_id, (int) $row->enrollment_id);
        $this->assertSame($sheet->subject_id, (int) $row->subject_id);
        $this->assertEquals(20, $row->current_value);
        $this->assertEquals(25, $row->requested_value);
        $this->assertSame('خطأ في نقل الدرجة من ورقة الإجابة', $row->reason);
        $this->assertSame($this->asBranch()->id, (int) $row->requested_by);
        $this->assertSame((int) $cell->id, (int) $row->open_key);
        $this->assertNull($this->markNow($cell)->unlock_request_id, 'nothing opens before the decision');

        $admin = AdministrativeRequest::withoutGlobalScopes()->findOrFail($row->administrative_request_id);
        $this->assertSame('GRADE_UNLOCK', $admin->request_type);
        $this->assertSame(AdministrativeRequest::STATUS_PENDING, $admin->status);
        $this->assertSame($sheet->branch_id, (int) $admin->branch_id);

        $audit = DB::table('system_audit_trails')->where('event_type', 'UNLOCK_REQUESTED')->first();
        $this->assertNotNull($audit);
        $this->assertSame($row->request_number, $audit->request_no);
        $this->assertSame('خطأ في نقل الدرجة من ورقة الإجابة', $audit->reason);
    }

    public function test_the_request_needs_a_reason_a_legal_value_and_an_approved_sheet(): void
    {
        $sheet = $this->lockedSheet();
        [$cell] = $this->cells($sheet);

        $this->requestUnlock($cell, ['reason' => ''])->assertStatus(422);
        $this->requestUnlock($cell, ['reason' => 'قصير'])->assertStatus(422);
        $this->requestUnlock($cell, ['requested_value' => 999])->assertStatus(422); // above the frozen maximum
        $this->requestUnlock($cell, ['requested_value' => -1])->assertStatus(422);
        $this->requestUnlock($cell, ['requested_value' => null])->assertStatus(422); // neither a value nor a status
        $this->requestUnlock($cell, ['requested_status' => 'EMPTY', 'requested_value' => null])->assertStatus(422);
        $this->assertSame(0, UnlockRequest::withoutGlobalScopes()->count());

        // a draft sheet is edited directly, never through an unlock
        $draft = $this->filledSheet('S2_EXAM', 1, 1102);
        [$draftCell] = $this->cells($draft);
        $this->requestUnlock($draftCell)->assertStatus(422);

        $this->requestUnlock($cell, ['requested_value' => null, 'requested_status' => 'ABSENT_EXCUSED'])->assertStatus(201);
    }

    public function test_only_the_holder_of_unlock_decide_can_decide_not_even_the_branch_manager_of_the_student(): void
    {
        $sheet = $this->lockedSheet();
        [$cell] = $this->cells($sheet);
        $id = (int) $this->requestUnlock($cell)->json('data.id');

        foreach ([$this->asBranch(), $this->branchUser('branch_exams_officer'), $this->userWithRole('hq_it_office')] as $user) {
            $this->decideUnlock($id, 'APPROVED', null, $user)->assertStatus(403);
        }
        $this->assertSame('PENDING', UnlockRequest::withoutGlobalScopes()->find($id)->status);
        $this->assertNull($this->markNow($cell)->unlock_request_id);
    }

    public function test_approval_issues_an_ad_decision_number_and_opens_the_cell(): void
    {
        $sheet = $this->lockedSheet();
        [$cell] = $this->cells($sheet);
        $id = (int) $this->requestUnlock($cell)->json('data.id');
        $hq = $this->director();

        $r = $this->decideUnlock($id, 'APPROVED', 'مبرر مقبول', $hq)->assertOk();

        $this->assertMatchesRegularExpression('/^AD-\d{4}-\d{6}$/', $r->json('data.decision_number'));
        $row = UnlockRequest::withoutGlobalScopes()->findOrFail($id);
        $this->assertSame('APPROVED', $row->status);
        $this->assertSame($hq->id, (int) $row->decided_by);
        $this->assertNotNull($row->decided_at);
        $this->assertSame($id, (int) $this->markNow($cell)->unlock_request_id);

        $admin = AdministrativeRequest::withoutGlobalScopes()->findOrFail($row->administrative_request_id);
        $this->assertSame(AdministrativeRequest::STATUS_APPROVED, $admin->status);
        $this->assertSame($r->json('data.decision_number'), DB::table('administrative_decisions')->where('request_id', $admin->id)->value('decision_number'));

        $audit = DB::table('system_audit_trails')->where('event_type', 'UNLOCK_APPROVED')->first();
        $this->assertSame($row->request_number, $audit->request_no);
        $this->assertSame($hq->id, (int) $audit->approver_id);
        $this->assertSame(1, DB::table('mark_approval_events')->where('mark_sheet_id', $sheet->id)->where('action', 'UNLOCK_OPEN')->where('unlock_request_id', $id)->count());

        // a second decision is refused
        $this->decideUnlock($id, 'REJECTED', 'تكرار')->assertStatus(422);
    }

    public function test_the_registry_entry_uses_the_dedicated_decide_permission(): void
    {
        $this->assertSame('marks.unlock_decide', config('admin_requests.types.GRADE_UNLOCK.decide_permission'));
        $this->assertFalse(config('admin_requests.types.GRADE_UNLOCK.enabled_in_ui'));
        $this->assertSame('GRADE_UNLOCK', AdministrativeRequest::TYPE_GRADE_UNLOCK);
    }

    public function test_rejection_needs_notes_opens_nothing_and_frees_the_cell_for_a_new_request(): void
    {
        $sheet = $this->lockedSheet();
        [$cell] = $this->cells($sheet);
        $id = (int) $this->requestUnlock($cell)->json('data.id');

        $this->decideUnlock($id, 'REJECTED')->assertStatus(422);
        $this->decideUnlock($id, 'REJECTED', '   ')->assertStatus(422);
        $this->assertSame('PENDING', UnlockRequest::withoutGlobalScopes()->find($id)->status);

        $r = $this->decideUnlock($id, 'REJECTED', 'الدرجة صحيحة حسب ورقة الإجابة')->assertOk();
        $this->assertMatchesRegularExpression('/^AD-\d{4}-\d{6}$/', $r->json('data.decision_number'));
        $row = UnlockRequest::withoutGlobalScopes()->findOrFail($id);
        $this->assertSame('REJECTED', $row->status);
        $this->assertSame('الدرجة صحيحة حسب ورقة الإجابة', $row->decision_notes);
        $this->assertNull($row->open_key);
        $this->assertNull($this->markNow($cell)->unlock_request_id);
        $this->saveCell($sheet, $cell, 20)->assertStatus(423);

        $audit = DB::table('system_audit_trails')->where('event_type', 'UNLOCK_REJECTED')->first();
        $this->assertSame('الدرجة صحيحة حسب ورقة الإجابة', $audit->reason);
        $this->assertSame($row->request_number, $audit->request_no);
        $this->assertNotNull($audit->approver_id);

        $this->requestUnlock($cell)->assertStatus(201); // a fresh request is allowed after the rejection
    }

    public function test_the_requester_can_cancel_while_pending_and_nobody_else(): void
    {
        $sheet = $this->lockedSheet();
        [$cell, $other] = $this->cells($sheet);
        $id = (int) $this->requestUnlock($cell)->json('data.id');

        $this->actingAs($this->branchUser('branch_exams_officer'))->postJson("/api/v1/marks/unlock-requests/{$id}/cancel")->assertStatus(403);
        $this->actingAs($this->asBranch())->postJson("/api/v1/marks/unlock-requests/{$id}/cancel")->assertOk()->assertJson(['data' => ['status' => 'CANCELLED']]);

        $row = UnlockRequest::withoutGlobalScopes()->findOrFail($id);
        $this->assertSame('CANCELLED', $row->status);
        $this->assertNull($row->open_key);
        $this->decideUnlock($id)->assertStatus(422); // nothing left to decide
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'UNLOCK_CANCELLED')->count());
        $this->requestUnlock($cell)->assertStatus(201);

        // an approved request can no longer be cancelled
        $id2 = (int) $this->requestUnlock($other)->json('data.id');
        $this->decideUnlock($id2)->assertOk();
        $this->actingAs($this->asBranch())->postJson("/api/v1/marks/unlock-requests/{$id2}/cancel")->assertStatus(422);
    }

    public function test_a_centrally_approved_sheet_and_a_branch_final_sheet_follow_the_same_path(): void
    {
        $central = $this->lockedSheet('S2_EXAM');
        $final = $this->lockedSheet('S1_EXAM', true, 1102);
        $this->assertSame('central_approved', $central->status);
        $this->assertSame('branch_approved', $final->status);

        foreach ([$central, $final] as $sheet) {
            [$cell] = $this->cells($sheet);
            $this->openCell($cell);
            $this->assertNotNull($this->markNow($cell)->unlock_request_id, $sheet->status);
        }
    }

    public function test_the_cell_data_is_listed_for_the_inbox(): void
    {
        $sheet = $this->lockedSheet();
        [$cell] = $this->cells($sheet);
        $this->requestUnlock($cell)->assertStatus(201);

        $row = $this->actingAs($this->director())->getJson('/api/v1/marks/unlock-requests?status=PENDING')->assertOk()->json('data.0');
        foreach (['id', 'request_number', 'status', 'student_name', 'subject_name', 'branch_name', 'current_value', 'requested_value', 'reason', 'requested_by_name', 'sheet_id', 'can_decide', 'can_cancel'] as $key) {
            $this->assertArrayHasKey($key, $row, $key);
        }
        $this->assertTrue($row['can_decide']);
    }
}
