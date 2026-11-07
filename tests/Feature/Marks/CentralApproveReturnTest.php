<?php

namespace Tests\Feature\Marks;

use App\Events\SheetCentralApproved;
use App\Events\SheetReturned;
use App\Models\Marks\MarkApprovalEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** T056: POST /central/sheets/{id}/approve and /return (US4.2, US4.3). */
class CentralApproveReturnTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;

    public function test_approve_moves_to_central_approved_with_the_actor_audited_and_one_event(): void
    {
        $sheet = $this->approvedSheet('S2_EXAM');
        $hq = $this->hq();
        Event::fake([SheetCentralApproved::class]);

        $this->actingAs($hq)->postJson("/api/v1/marks/central/sheets/{$sheet->id}/approve", ['version' => $this->sheetNow($sheet)->version])
            ->assertOk()->assertJson(['success' => true, 'data' => ['status' => 'central_approved']]);

        $after = $this->sheetNow($sheet);
        $this->assertSame('central_approved', $after->status);
        $this->assertSame($hq->id, (int) $after->central_approved_by);
        $this->assertSame(1, MarkApprovalEvent::where('mark_sheet_id', $sheet->id)->where('action', 'CENTRAL_APPROVE')->where('actor_id', $hq->id)->count());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'SHEET_CENTRAL_APPROVED')->where('user_id', $hq->id)->count());
        Event::assertDispatchedTimes(SheetCentralApproved::class, 1);
    }

    public function test_return_requires_a_reason_and_then_reopens_the_sheet_to_the_branch(): void
    {
        $sheet = $this->approvedSheet('S2_EXAM');
        $hq = $this->hq();
        $url = "/api/v1/marks/central/sheets/{$sheet->id}/return";
        $version = $this->sheetNow($sheet)->version;

        $this->actingAs($hq)->postJson($url, ['version' => $version])->assertStatus(422)->assertJson(['success' => false]);
        $this->actingAs($hq)->postJson($url, ['version' => $version, 'reason' => '   '])->assertStatus(422);
        $this->assertSame('branch_approved', $this->sheetNow($sheet)->status);

        Event::fake([SheetReturned::class]);
        $this->actingAs($hq)->postJson($url, ['version' => $version, 'reason' => 'درجات المقرر تحتاج مراجعة'])
            ->assertOk()->assertJson(['data' => ['status' => 'returned']]);

        $after = $this->sheetNow($sheet);
        $this->assertSame('returned', $after->status);
        $this->assertSame('درجات المقرر تحتاج مراجعة', $after->return_reason);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'SHEET_RETURNED')->where('user_id', $hq->id)->count());
        Event::assertDispatchedTimes(SheetReturned::class, 1);

        // The branch can edit it again.
        $cell = $this->markRows($sheet)[0];
        $this->actingAs($this->branchUser('branch_manager'))->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", [
            'batch_uuid' => (string) \Illuminate\Support\Str::uuid(), 'cells' => [['mark_id' => $cell['mark_id'], 'value' => 11, 'expected_version' => $cell['version']]],
        ])->assertOk();
    }

    public function test_a_stale_version_is_a_409_and_changes_nothing(): void
    {
        $sheet = $this->approvedSheet('S2_EXAM');
        $stale = $this->sheetNow($sheet)->version - 1;

        $this->actingAs($this->hq())->postJson("/api/v1/marks/central/sheets/{$sheet->id}/approve", ['version' => $stale])->assertStatus(409);
        $this->actingAs($this->hq())->postJson("/api/v1/marks/central/sheets/{$sheet->id}/return", ['version' => $stale, 'reason' => 'سبب كافٍ للإعادة'])->assertStatus(409);

        $this->assertSame('branch_approved', $this->sheetNow($sheet)->status);
    }

    public function test_a_sheet_not_waiting_for_central_approval_is_refused(): void
    {
        $s1 = $this->approvedSheet('S1_EXAM'); // central not required
        $draft = $this->filledSheet('S2_EXAM', 1, 1102);

        $this->actingAs($this->hq())->postJson("/api/v1/marks/central/sheets/{$s1->id}/approve", ['version' => $this->sheetNow($s1)->version])->assertStatus(422);
        $this->actingAs($this->hq())->postJson("/api/v1/marks/central/sheets/{$draft->id}/approve", ['version' => $draft->version])->assertStatus(422);
        $this->assertSame('draft', $this->sheetNow($draft)->status);
    }

    public function test_approver_without_the_permission_and_it_role_get_403(): void
    {
        $sheet = $this->approvedSheet('S2_EXAM');
        $v = ['version' => $this->sheetNow($sheet)->version];

        foreach ([$this->branchUser('branch_manager'), $this->userWithRole('hq_it_office')] as $user) {
            $this->actingAs($user)->postJson("/api/v1/marks/central/sheets/{$sheet->id}/approve", $v)->assertStatus(403);
            $this->actingAs($user)->postJson("/api/v1/marks/central/sheets/{$sheet->id}/return", $v + ['reason' => 'سبب كافٍ للإعادة'])->assertStatus(403);
        }
        $this->assertSame('branch_approved', $this->sheetNow($sheet)->status);
    }
}
