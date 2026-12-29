<?php

namespace Tests\Feature\Rollover;

use App\Models\Marks\Mark;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Results\RolloverItem;
use App\Models\StudentEnrollment;
use App\Models\Marks\UnlockRequest;
use App\Services\Results\ResultComputationService;
use App\Contracts\Results\ResultsReadModel;
use Illuminate\Support\Str;

/**
 * I3 characterisation (owner decision pending): an approved unlock request lets a mark of a centrally approved sheet change even after
 * its release is ANNOUNCED. These tests record what each consumer does with the resulting STALE row today.
 */
class StaleResultAfterAnnouncementTest extends RolloverTestCase
{
    private function announcedThenEdited(bool $realApproval = false): StudentEnrollment
    {
        $this->openMarksModule();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $sheets = $this->approveLevelMarks($this->branchA, 1, [$e->id => 'pass']);
        app(ResultComputationService::class)->computeForEnrollment($e->id, 'FIRST');
        if ($realApproval) {
            $this->approveAndAnnounce();
        } else {
            EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->update(['state' => 'APPROVED']);
            $this->release($this->branchA, $this->yearId, 'FIRST', 'ANNOUNCED');
        }

        $sheet = $sheets['1101:S2_EXAM'];
        $mark = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $e->id)->firstOrFail();
        $id = (int) $this->actingAs($this->branchUser('branch_manager'))->postJson('/api/v1/marks/unlock-requests', [
            'mark_id' => $mark->id, 'requested_value' => 2, 'reason' => 'خطأ في نقل الدرجة من ورقة الإجابة',
        ])->assertStatus(201)->json('data.id');
        $this->actingAs($this->hqDirector())->postJson("/api/v1/marks/unlock-requests/{$id}/decide", ['outcome' => 'APPROVED'])->assertOk();
        $this->assertNotNull(UnlockRequest::withoutGlobalScopes()->find($id));
        $this->actingAs($this->branchUser('branch_manager'))->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", [
            'batch_uuid' => (string) Str::uuid(),
            'cells' => [['mark_id' => $mark->id, 'value' => 2, 'expected_version' => $mark->fresh()->version]],
        ])->assertOk();

        return $e;
    }

    private function approveAndAnnounce(): ResultRelease
    {
        $this->actingAs($this->branchUser('branch_manager'))
            ->postJson('/api/v1/releases/request', ['branch' => $this->branchA->id, 'year' => $this->yearId, 'round' => 'FIRST'])->assertOk();
        $rel = ResultRelease::withoutGlobalScopes()->where('branch_id', $this->branchA->id)->where('round', 'FIRST')->firstOrFail();
        $this->actingAs($this->hqDirector())->postJson("/api/v1/releases/{$rel->id}/approve-central", ['notes' => 'روجعت النتائج'])->assertOk();
        $this->actingAs($this->hqDirector())->postJson("/api/v1/releases/{$rel->id}/announce")->assertOk();

        return $rel->fresh();
    }

    public function test_a_reopened_release_is_approved_again_by_a_second_decision(): void
    {
        $e = $this->announcedThenEdited(realApproval: true);
        $first = ResultRelease::withoutGlobalScopes()->where('branch_id', $this->branchA->id)->firstOrFail();
        $this->assertSame('NONE', $first->state);
        app(ResultComputationService::class)->computeForEnrollment($e->id, 'FIRST');

        $second = $this->approveAndAnnounce();

        $this->assertSame('ANNOUNCED', $second->state);
        $this->assertNotSame((int) $first->administrative_decision_id, (int) $second->administrative_decision_id);
    }

    public function test_a_mark_changes_after_announcement_the_row_goes_stale_and_the_release_reopens(): void
    {
        $e = $this->announcedThenEdited();

        $this->assertSame('STALE', EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->value('state'));
        $rel = ResultRelease::withoutGlobalScopes()->where('branch_id', $this->branchA->id)->where('round', 'FIRST')->firstOrFail();
        $this->assertSame('NONE', $rel->state);
        $this->assertSame(1, (int) $rel->reopen_count);
        $this->assertNotNull($rel->reopened_at);
        $this->assertSame('تعديل درجة بعد الاعتماد', $rel->reopened_reason);
        $this->assertTrue(\Illuminate\Support\Facades\DB::table('system_audit_trails')->where('event_type', 'RELEASE_REOPENED')->where('entity_id', (string) $rel->id)->exists());
    }

    public function test_the_read_model_and_document_gate_refuse_after_the_release_reopens(): void
    {
        $e = $this->announcedThenEdited();
        $model = app(ResultsReadModel::class);

        $this->assertFalse($model->centralApproved($e->id, 'FIRST'));
        $this->expectException(\App\Exceptions\Results\ResultsException::class);
        $model->forDocument($e->id, 'FIRST');
    }

    public function test_recompute_makes_the_row_current_again_and_the_request_path_reopens(): void
    {
        $e = $this->announcedThenEdited();
        app(ResultComputationService::class)->computeForEnrollment($e->id, 'FIRST');

        $this->assertSame('COMPUTED', EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->value('state'));
        $q = ['branch' => $this->branchA->id, 'year' => $this->yearId, 'round' => 'FIRST'];
        $mgr = $this->branchUser('branch_manager');
        $this->actingAs($mgr)->getJson('/api/v1/releases/lists?' . http_build_query($q))->assertStatus(422);

        $this->actingAs($mgr)->postJson('/api/v1/releases/request', $q)->assertOk();
        $rel = ResultRelease::withoutGlobalScopes()->where('branch_id', $this->branchA->id)->firstOrFail();
        $this->assertSame('BRANCH_READY', $rel->state);
        $this->actingAs($this->hqDirector())->postJson("/api/v1/releases/{$rel->id}/approve-central", ['notes' => 'اعتماد بعد التعديل'])->assertOk();
        $this->actingAs($this->hqDirector())->postJson("/api/v1/releases/{$rel->id}/announce")->assertOk();
        $this->assertSame('ANNOUNCED', $rel->fresh()->state);
        $this->actingAs($mgr)->getJson('/api/v1/releases/lists?' . http_build_query($q))->assertOk();
        $this->assertTrue(app(ResultsReadModel::class)->centralApproved($e->id, 'FIRST'));
    }

    public function test_rollover_blocks_a_stale_row_as_incomplete(): void
    {
        $e = $this->announcedThenEdited();
        ResultRelease::withoutGlobalScopes()->where('branch_id', $this->branchA->id)->update(['state' => 'CENTRAL_APPROVED']); // isolate the STALE-row check
        $run = $this->plan();

        $this->assertSame(RolloverItem::BLOCK_INCOMPLETE, $this->item($e)->block_reason);
    }
}
