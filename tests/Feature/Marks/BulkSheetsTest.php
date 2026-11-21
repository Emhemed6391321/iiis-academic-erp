<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\MarkSheet;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Bulk open, bulk branch approval, list progress and the level print on the sheets list page. */
class BulkSheetsTest extends MarksTestCase
{
    use BuildsSheets;

    private function bulkPayload(array $extra = []): array
    {
        return $extra + ['academic_year_id' => $this->yearId, 'study_level_id' => $this->level(1)->id, 'period_key' => 'S1_EXAM'];
    }

    private function fillAll(MarkSheet $sheet, $user): void
    {
        $cells = [];
        foreach ($this->markRows($sheet) as $m) {
            $cells[] = ['mark_id' => $m['mark_id'], 'expected_version' => $m['version'], 'value' => 10];
        }
        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => $cells])->assertOk();
    }

    private function ruledSubjectCount(): int
    {
        return Subject::where('study_year_id', $this->level(1)->id)->count();
    }

    public function test_bulk_open_creates_one_sheet_per_subject_and_is_idempotent(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $user = $this->branchUser('branch_manager');

        $first = $this->actingAs($user)->postJson('/api/v1/marks/sheets/bulk', $this->bulkPayload())->assertOk();
        $created = $first->json('created');
        $this->assertGreaterThan(0, $created);
        $this->assertSame(0, $first->json('existing'));
        $this->assertSame($created, MarkSheet::withoutGlobalScopes()->where('branch_id', $this->branchA->id)->count());

        $second = $this->actingAs($user)->postJson('/api/v1/marks/sheets/bulk', $this->bulkPayload())->assertOk();
        $this->assertSame(0, $second->json('created'));
        $this->assertSame($created, $second->json('existing'));
        $this->assertSame($created, MarkSheet::withoutGlobalScopes()->count());
    }

    public function test_bulk_open_for_a_closed_period_is_refused(): void
    {
        $this->readyMarks();
        $this->openPeriod('S1_EXAM', null, false);
        $user = $this->branchUser('branch_manager');

        $r = $this->actingAs($user)->postJson('/api/v1/marks/sheets/bulk', $this->bulkPayload());
        $this->assertGreaterThanOrEqual(400, $r->status());
        $this->assertSame(0, MarkSheet::withoutGlobalScopes()->count());
    }

    /**
     * @isolates POST api/v1/marks/sheets/bulk
     */
    public function test_a_branch_user_cannot_bulk_open_for_another_branch(): void
    {
        $this->readyMarks();
        $user = $this->branchUser('branch_manager');

        $this->actingAs($user)->postJson('/api/v1/marks/sheets/bulk', $this->bulkPayload(['branch_id' => $this->branchB->id]))->assertStatus(404);
        $this->assertSame(0, MarkSheet::withoutGlobalScopes()->count());
    }

    public function test_bulk_approve_approves_complete_sheets_and_refuses_an_incomplete_one(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $user = $this->branchUser('branch_manager');
        $this->actingAs($user)->postJson('/api/v1/marks/sheets/bulk', $this->bulkPayload())->assertOk();
        $sheets = MarkSheet::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertGreaterThan(1, $sheets->count());
        $incomplete = $sheets->first();
        foreach ($sheets->slice(1) as $s) {
            $this->fillAll($s, $user);
        }

        $r = $this->actingAs($user)->postJson('/api/v1/marks/sheets/approve-bulk', [
            'sheets' => $sheets->map(fn ($s) => ['id' => $s->id, 'version' => MarkSheet::withoutGlobalScopes()->find($s->id)->version])->all(),
        ])->assertOk();

        $this->assertCount($sheets->count() - 1, $r->json('approved'));
        $this->assertSame([$incomplete->id], array_column($r->json('refused'), 'id'));
        $this->assertNotEmpty($r->json('refused.0.code'));
        $this->assertSame('draft', MarkSheet::withoutGlobalScopes()->find($incomplete->id)->status);
        $this->assertSame($sheets->count() - 1, DB::table('system_audit_trails')->where('event_type', 'SHEET_BRANCH_APPROVED')->count());
    }

    /**
     * @isolates POST api/v1/marks/sheets/approve-bulk
     */
    public function test_a_foreign_branch_sheet_in_approve_bulk_is_refused_and_untouched(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $this->enrollmentFor($this->branchB);
        $userA = $this->branchUser('branch_manager');
        $userB = $this->otherBranchManager();
        $sheetA = $this->sheetFor($userA, $this->sheetPayload());
        $sheetB = $this->sheetFor($userB, $this->sheetPayload());
        $this->fillAll($sheetA, $userA);
        $this->fillAll($sheetB, $userB);

        $r = $this->actingAs($userA)->postJson('/api/v1/marks/sheets/approve-bulk', ['sheets' => [
            ['id' => $sheetB->id, 'version' => MarkSheet::withoutGlobalScopes()->find($sheetB->id)->version],
        ]])->assertOk();

        $this->assertSame([], $r->json('approved'));
        $this->assertSame([$sheetB->id], array_column($r->json('refused'), 'id'));
        $this->assertSame('draft', MarkSheet::withoutGlobalScopes()->find($sheetB->id)->status);
        $this->assertStringNotContainsString('subject', json_encode($r->json('refused')));
    }

    public function test_approve_bulk_needs_the_approve_permission(): void
    {
        $this->readyMarks();
        $this->actingAs($this->hqExamsDirector())->postJson('/api/v1/marks/sheets/approve-bulk', ['sheets' => [['id' => 1, 'version' => 1]]])->assertStatus(403);
    }

    public function test_list_progress_matches_the_single_sheet_view(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $this->enrollmentFor($this->branchA);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload());
        $first = $this->markRows($sheet)[0];
        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => [
            ['mark_id' => $first['mark_id'], 'value' => 5, 'expected_version' => $first['version']],
        ]])->assertOk();

        $single = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}")->json('data.progress');
        $row = collect($this->actingAs($user)->getJson('/api/v1/marks/sheets')->json('data'))->firstWhere('id', $sheet->id);

        $this->assertSame($single['required'], $row['required']);
        $this->assertSame($single['filled_required'], $row['filled_required']);
        $this->assertSame(1, $row['filled_required']);
    }

    public function test_print_level_shows_each_subject_and_refuses_a_foreign_branch(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $user = $this->branchUser('branch_manager');
        $this->actingAs($user)->postJson('/api/v1/marks/sheets/bulk', $this->bulkPayload())->assertOk();
        $query = '?year='.$this->yearId.'&level='.$this->level(1)->id.'&period=S1_EXAM&round=FIRST';

        $page = $this->actingAs($user)->get('/marks/sheets/print-level'.$query)->assertOk();
        $names = MarkSheet::withoutGlobalScopes()->pluck('subject_id')->map(fn ($id) => Subject::find($id)->nameIn($this->yearId));
        foreach ($names as $name) {
            $page->assertSee($name);
        }

        $this->actingAs($this->otherBranchManager())->get('/marks/sheets/print-level'.$query.'&branch='.$this->branchA->id)->assertStatus(404);
    }
}
