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

    public function test_an_approved_sheet_goes_back_only_when_a_student_was_enrolled_after_the_approval(): void
    {
        $sheet = $this->approvedSheet('S1_EXAM');
        $this->assertFalse((bool) $sheet->requires_central);
        $url = "/api/v1/marks/sheets/{$sheet->id}";
        $send = fn () => $this->actingAs($this->hq())->postJson("/api/v1/marks/central/sheets/{$sheet->id}/return", ['version' => $this->sheetNow($sheet)->version, 'reason' => 'قُيّد طالب بعد الاعتماد']);

        $this->actingAs($this->hq())->getJson($url)->assertOk()->assertJsonPath('data.can_return_late', false);
        $this->assertSame('illegal_transition', $send()->json('code'));

        $late = $this->enrollmentFor($this->branchA);
        $branch = $this->branchUser('branch_manager');
        $this->actingAs($branch)->getJson($url)->assertOk()->assertJsonPath('data.can_return_late', false);
        $this->actingAs($this->hq())->getJson($url)->assertOk()->assertJsonPath('data.can_return_late', true);
        $marks = fn () => \App\Models\Marks\Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('enrollment_id', '!=', $late->id)->orderBy('id')->get(['id', 'raw_value', 'entry_status', 'version'])->toArray();
        $before = $marks();
        $send()->assertOk();

        $this->actingAs($branch)->postJson("{$url}/sync-roster")->assertOk()->assertJsonPath('data.added', 1);
        $this->assertSame($before, $marks());
        $cell = \App\Models\Marks\Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $late->id)->sole();
        $this->postJson("{$url}/marks", ['batch_uuid' => (string) \Illuminate\Support\Str::uuid(), 'cells' => [['mark_id' => $cell->id, 'value' => 20, 'expected_version' => $cell->version]]])->assertOk();
        $this->postJson("{$url}/approve-branch", ['version' => $this->sheetNow($sheet)->version])->assertOk();
        $this->assertSame('branch_approved', $this->sheetNow($sheet)->status);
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
