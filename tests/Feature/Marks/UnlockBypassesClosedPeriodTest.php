<?php

namespace Tests\Feature\Marks;

use Illuminate\Support\Facades\DB;

/**
 * M-7: an APPROVED single-cell unlock lets the branch edit that one cell and re-approve the sheet after the assessment
 * period closed. Every other cell stays gated (period_closed / locked). Each use is audited as PERIOD_OVERRIDE_USED
 * with via=UNLOCK_REQUEST, the request number and the approving user.
 */
class UnlockBypassesClosedPeriodTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;
    use BuildsUnlockRequests;

    private function overrides()
    {
        return DB::table('system_audit_trails')->where('event_type', 'PERIOD_OVERRIDE_USED');
    }

    public function test_the_unlocked_cell_is_editable_after_the_period_closes_and_the_use_is_audited(): void
    {
        $sheet = $this->lockedSheet();
        [$cell, $sibling] = $this->cells($sheet);
        $unlock = $this->openCell($cell);
        $this->openPeriod('S2_EXAM', null, false);
        $before = $this->overrides()->count();

        $this->saveCell($sheet, $cell, 25)->assertOk();
        $this->assertEquals(25, $this->markNow($cell)->raw_value);

        $this->assertSame($before + 1, $this->overrides()->count());
        $row = $this->overrides()->orderByDesc('id')->first();
        $this->assertStringContainsString('UNLOCK_REQUEST', (string) $row->new_values);
        $this->assertSame((string) $unlock->request_number, (string) $row->request_no);
        $this->assertSame($this->director()->id, (int) $row->approver_id);
    }

    public function test_sibling_cells_stay_gated_when_the_period_is_closed(): void
    {
        $sheet = $this->lockedSheet();
        [$cell, $sibling] = $this->cells($sheet);
        $this->openCell($cell);
        $this->openPeriod('S2_EXAM', null, false);

        $this->saveCell($sheet, $sibling, 11)->assertStatus(422)->assertJson(['code' => 'period_closed']);
        $this->assertEquals(20, $this->markNow($sibling)->raw_value);

        // a batch mixing the open cell with a locked one is refused as a whole
        $this->actingAs($this->asBranch())->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['cells' => [
            ['mark_id' => $cell->id, 'value' => 26, 'expected_version' => $this->markNow($cell)->version],
            ['mark_id' => $sibling->id, 'value' => 12, 'expected_version' => $this->markNow($sibling)->version],
        ]])->assertStatus(422)->assertJson(['code' => 'period_closed']);
        $this->assertEquals(20, $this->markNow($cell)->raw_value);
    }

    public function test_a_cell_without_an_approved_unlock_is_still_refused_in_a_closed_period_on_a_draft_sheet(): void
    {
        $this->readyMarks(['S1_EXAM']);
        $this->enrollmentFor($this->branchA);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload('S1_EXAM'));
        $this->openPeriod('S1_EXAM', null, false);
        $rows = $this->markRows($sheet);

        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['cells' => [
            ['mark_id' => $rows[0]['mark_id'], 'value' => 10, 'expected_version' => $rows[0]['version']],
        ]])->assertStatus(422)->assertJson(['code' => 'period_closed']);
    }

    public function test_reapproval_after_the_period_closed_relocks_the_cell_and_is_audited(): void
    {
        $sheet = $this->lockedSheet();
        [$cell] = $this->cells($sheet);
        $this->openCell($cell);
        $this->openPeriod('S2_EXAM', null, false);
        $this->saveCell($sheet, $cell, 25)->assertOk();
        $before = $this->overrides()->count();

        $this->reapprove($sheet)->assertOk();
        $this->assertNull($this->markNow($cell)->unlock_request_id);
        $this->assertSame($before + 1, $this->overrides()->count());
    }

    public function test_reapproval_without_an_open_cell_is_still_gated_by_the_closed_period(): void
    {
        $sheet = $this->lockedSheet();
        $this->openPeriod('S2_EXAM', null, false);

        $this->reapprove($sheet)->assertStatus(422);
    }

    public function test_the_sheet_view_marks_only_the_unlocked_cell_editable_in_a_closed_period(): void
    {
        $sheet = $this->lockedSheet();
        [$cell] = $this->cells($sheet);
        $this->openCell($cell);
        $this->openPeriod('S2_EXAM', null, false);

        $cells = $this->actingAs($this->asBranch())->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk()->json('data.cells');
        $editable = array_values(array_filter($cells, fn ($c) => $c['editable']));
        $this->assertCount(1, $editable);
        $this->assertSame($cell->id, $editable[0]['mark_id']);
    }
}
