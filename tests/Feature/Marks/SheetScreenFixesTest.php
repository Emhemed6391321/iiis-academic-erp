<?php

namespace Tests\Feature\Marks;

/** E6 (return reason on the sheet payload), E13 (sheet-only history), E8 (can_blind flag). */
class SheetScreenFixesTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;

    public function test_the_branch_sees_why_the_sheet_was_returned(): void
    {
        $sheet = $this->approvedSheet('S2_EXAM');
        $version = $this->sheetNow($sheet)->version;
        $this->actingAs($this->hq())->postJson("/api/v1/marks/central/sheets/{$sheet->id}/return", ['version' => $version, 'reason' => 'درجات المقرر تحتاج مراجعة'])->assertOk();

        $this->actingAs($this->branchUser('branch_manager'))->getJson("/api/v1/marks/sheets/{$sheet->id}")
            ->assertOk()->assertJsonPath('data.sheet.status', 'returned')->assertJsonPath('data.sheet.return_reason', 'درجات المقرر تحتاج مراجعة');
    }

    public function test_the_return_reason_is_hidden_when_the_sheet_is_not_returned(): void
    {
        $sheet = $this->filledSheet('S2_EXAM');

        $this->actingAs($this->branchUser('branch_manager'))->getJson("/api/v1/marks/sheets/{$sheet->id}")
            ->assertOk()->assertJsonPath('data.sheet.return_reason', null);
    }

    public function test_sheet_only_history_has_no_cell_events(): void
    {
        $sheet = $this->approvedSheet('S2_EXAM');
        $director = $this->hq();

        $all = collect($this->actingAs($director)->getJson('/api/v1/marks/audit?sheet=' . $sheet->id)->assertOk()->json('data.entries'))->pluck('event_type')->unique()->all();
        $this->assertContains('MARK_ENTERED', $all);

        $only = collect($this->actingAs($director)->getJson('/api/v1/marks/audit?sheet=' . $sheet->id . '&sheet_only=1')->assertOk()->json('data.entries'))->pluck('event_type')->unique()->all();
        $this->assertNotContains('MARK_ENTERED', $only);
        $this->assertContains('SHEET_BRANCH_APPROVED', $only);
    }

    public function test_can_blind_is_true_only_for_the_central_committee(): void
    {
        $sheet = $this->filledSheet('S2_EXAM');

        $this->actingAs($this->branchUser('branch_manager'))->getJson("/api/v1/marks/sheets/{$sheet->id}")
            ->assertOk()->assertJsonPath('data.can_blind', false);
    }
}
