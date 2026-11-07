<?php

namespace Tests\Feature\Marks;

use App\Models\AdministrativeRequest;
use App\Models\Marks\MarkApprovalEvent;
use App\Models\Marks\UnlockRequest;
use Illuminate\Support\Facades\DB;

/** T061 (SC-004): only the approved cell opens; re-approval relocks it and, where the rules ask, re-queues the sheet centrally (US5.3-US5.5). */
class UnlockSingleCellTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;
    use BuildsUnlockRequests;

    public function test_only_the_unlocked_cell_is_editable_and_every_sibling_stays_423(): void
    {
        $sheet = $this->lockedSheet();
        [$cell, $sibling] = $this->cells($sheet);
        $this->openCell($cell);

        $this->saveCell($sheet, $sibling, 11)->assertStatus(423);
        $this->saveCell($sheet, $cell, 25)->assertOk();
        $this->assertEquals(25, $this->markNow($cell)->raw_value);
        $this->assertEquals(20, $this->markNow($sibling)->raw_value);

        // a batch touching the open cell and a locked one is refused as a whole
        $this->actingAs($this->asBranch())->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['cells' => [
            ['mark_id' => $cell->id, 'value' => 26, 'expected_version' => $this->markNow($cell)->version],
            ['mark_id' => $sibling->id, 'value' => 12, 'expected_version' => $this->markNow($sibling)->version],
        ]])->assertStatus(423);
        $this->assertEquals(25, $this->markNow($cell)->raw_value);

        // the sheet view marks exactly one cell as editable
        $cells = $this->actingAs($this->asBranch())->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk()->json('data.cells');
        $editable = array_values(array_filter($cells, fn ($c) => $c['editable']));
        $this->assertCount(1, $editable);
        $this->assertSame($cell->id, $editable[0]['mark_id']);

        // an unlocked cell can never be emptied: that would reopen an approved sheet
        $this->actingAs($this->asBranch())->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['cells' => [
            ['mark_id' => $cell->id, 'status' => 'EMPTY', 'expected_version' => $this->markNow($cell)->version],
        ]])->assertStatus(422);
    }

    public function test_the_same_student_in_another_sheet_and_other_students_stay_locked(): void
    {
        $sheet = $this->lockedSheet('S2_EXAM', true, 1101);
        $otherSheet = $this->lockedSheet('S2_EXAM', true, 1102);
        [$cell] = $this->cells($sheet);
        $sameStudent = collect($this->cells($otherSheet))->firstWhere('enrollment_id', $cell->enrollment_id);
        $this->openCell($cell);

        $this->saveCell($otherSheet, $sameStudent, 12)->assertStatus(423);
        $this->assertSame(1, DB::table('marks')->whereNotNull('unlock_request_id')->count());
    }

    public function test_reapproval_relocks_the_cell_consumes_the_request_and_audits_the_cycle(): void
    {
        $sheet = $this->lockedSheet('S1_EXAM'); // first semester: final at the branch, no central step
        [$cell] = $this->cells($sheet);
        $unlock = $this->openCell($cell);
        $manager = $this->asBranch();
        $this->saveCell($sheet, $cell, 25)->assertOk();

        $this->reapprove($sheet)->assertOk()->assertJson(['data' => ['status' => 'branch_approved']]);

        $this->assertNull($this->markNow($cell)->unlock_request_id, 'the cell is locked again');
        $this->saveCell($sheet, $cell, 26)->assertStatus(423);
        $row = UnlockRequest::withoutGlobalScopes()->findOrFail($unlock->id);
        $this->assertSame('CONSUMED', $row->status);
        $this->assertNull($row->open_key);
        $this->assertNotNull($row->consumed_at);
        $this->assertNotNull(AdministrativeRequest::withoutGlobalScopes()->find($row->administrative_request_id)->consumed_at, 'consume() ran on the administrative request');

        $relock = DB::table('system_audit_trails')->where('event_type', 'CELL_RELOCKED')->first();
        $this->assertNotNull($relock);
        $this->assertSame($unlock->request_number, $relock->request_no);
        $this->assertSame($this->director()->id, (int) $relock->approver_id);
        $this->assertSame($manager->id, (int) $relock->user_id);
        $this->assertStringContainsString('20', (string) $relock->old_values);
        $this->assertStringContainsString('25', (string) $relock->new_values);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'SHEET_REAPPROVED')->count());
        $this->assertSame(1, MarkApprovalEvent::where('mark_sheet_id', $sheet->id)->where('action', 'RELOCK')->where('unlock_request_id', $unlock->id)->count());

        // the edit made under the unlock carried the request number and the approver (the seven audit fields)
        $edit = DB::table('system_audit_trails')->where('event_type', 'MARK_CHANGED')->orderByDesc('id')->first();
        $this->assertSame($unlock->request_number, $edit->request_no);
        $this->assertSame($this->director()->id, (int) $edit->approver_id);
    }

    public function test_a_centrally_approved_sheet_returns_to_the_central_queue_flagged_as_reapproval(): void
    {
        $sheet = $this->lockedSheet('S2_EXAM');
        $this->assertSame('central_approved', $sheet->status);
        [$cell] = $this->cells($sheet);
        $this->openCell($cell);
        $this->saveCell($sheet, $cell, 25)->assertOk();

        $this->reapprove($sheet)->assertOk()->assertJson(['data' => ['status' => 'branch_approved', 'reapproval' => true]]);

        $queue = $this->actingAs($this->director())->getJson('/api/v1/marks/central/queue')->assertOk()->json('data');
        $this->assertSame([$sheet->id], array_column($queue, 'id'));
        $this->assertTrue($queue[0]['reapproval']);
        $this->actingAs($this->director())->postJson("/api/v1/marks/central/sheets/{$sheet->id}/approve", ['version' => $this->sheetNow($sheet)->version])->assertOk();
    }

    public function test_reapproval_is_refused_while_an_unlocked_cell_was_neither_saved_nor_confirmed(): void
    {
        $sheet = $this->lockedSheet('S1_EXAM');
        [$cell] = $this->cells($sheet);
        $unlock = $this->openCell($cell);

        $r = $this->reapprove($sheet)->assertStatus(422);
        $this->assertSame('unlock_cells_pending', $r->json('code'));
        $this->assertSame($cell->id, $r->json('errors.cells.0.mark_id'));
        $this->assertSame($unlock->id, (int) $this->markNow($cell)->unlock_request_id, 'nothing changed');
        $this->assertSame('APPROVED', UnlockRequest::withoutGlobalScopes()->find($unlock->id)->status);

        // saving the same value is not a change: the branch has to confirm it explicitly
        $this->saveCell($sheet, $cell, 20)->assertOk();
        $this->reapprove($sheet)->assertStatus(422);

        // confirming a cell that is not open is ignored
        $this->reapprove($sheet, ['confirm_unchanged_marks' => [999999]])->assertStatus(422);
        $this->reapprove($sheet, ['confirm_unchanged_marks' => [$cell->id]])->assertOk();
        $this->assertNull($this->markNow($cell)->unlock_request_id);
        $this->assertSame('CONSUMED', UnlockRequest::withoutGlobalScopes()->find($unlock->id)->status);
    }

    public function test_reapproval_needs_an_open_cell_and_the_current_sheet_version(): void
    {
        $sheet = $this->lockedSheet('S1_EXAM');
        [$cell] = $this->cells($sheet);

        $this->reapprove($sheet)->assertStatus(422); // nothing is unlocked
        $this->openCell($cell);
        $this->saveCell($sheet, $cell, 25)->assertOk();
        $this->reapprove($sheet, ['version' => 1])->assertStatus(409);
        $this->assertNotNull($this->markNow($cell)->unlock_request_id);
    }

    public function test_several_open_cells_relock_together(): void
    {
        $sheet = $this->lockedSheet('S1_EXAM');
        [$a, $b] = $this->cells($sheet);
        $this->openCell($a);
        $this->openCell($b);
        $this->saveCell($sheet, $a, 21)->assertOk();

        $this->reapprove($sheet)->assertStatus(422)->assertJsonPath('errors.cells.0.mark_id', $b->id);
        $this->reapprove($sheet, ['confirm_unchanged_marks' => [$b->id]])->assertOk();
        $this->assertSame(0, DB::table('marks')->whereNotNull('unlock_request_id')->count());
        $this->assertSame(2, DB::table('system_audit_trails')->where('event_type', 'CELL_RELOCKED')->count());
    }
}
