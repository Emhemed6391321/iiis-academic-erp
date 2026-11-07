<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** T028: branch isolation, permission and module-closed matrix for the four US1 routes. */
class MarksBranchIsolation_SheetsTest extends MarksTestCase
{
    use BuildsSheets;

    private function world(): array
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $this->enrollmentFor($this->branchB);
        $sheetA = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload());
        $sheetB = $this->sheetFor($this->otherBranchManager(), $this->sheetPayload());
        $cellB = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheetB->id)->firstOrFail();

        return [$sheetA, $sheetB, $cellB];
    }

    /**
     * @isolates GET api/v1/marks/sheets
     * @isolates POST api/v1/marks/sheets
     * @isolates GET api/v1/marks/sheets/{id}
     * @isolates POST api/v1/marks/sheets/{id}/marks
     */
    public function test_own_branch_is_allowed_on_every_route(): void
    {
        [$sheetA] = $this->world();
        $u = $this->branchUser('branch_manager');
        $cell = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheetA->id)->firstOrFail();

        $this->actingAs($u)->getJson('/api/v1/marks/sheets')->assertOk();
        $this->actingAs($u)->getJson("/api/v1/marks/sheets/{$sheetA->id}")->assertOk();
        $this->actingAs($u)->postJson('/api/v1/marks/sheets', $this->sheetPayload())->assertStatus(200);
        $this->actingAs($u)->postJson("/api/v1/marks/sheets/{$sheetA->id}/marks", [
            'batch_uuid' => (string) Str::uuid(), 'cells' => [['mark_id' => $cell->id, 'value' => 5, 'expected_version' => 1]],
        ])->assertOk();
    }

    /**
     * @isolates GET api/v1/marks/sheets
     * @isolates POST api/v1/marks/sheets
     * @isolates GET api/v1/marks/sheets/{id}
     * @isolates POST api/v1/marks/sheets/{id}/marks
     */
    public function test_a_foreign_branch_user_gets_404_without_mutation_or_audit(): void
    {
        [$sheetA, $sheetB, $cellB] = $this->world();
        $userB = $this->otherBranchManager();
        $auditBefore = DB::table('system_audit_trails')->count();
        $sheetsBefore = MarkSheet::withoutGlobalScopes()->count();

        $this->actingAs($userB)->getJson("/api/v1/marks/sheets/{$sheetA->id}")->assertStatus(404);
        $cellA = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheetA->id)->firstOrFail();
        $this->actingAs($userB)->postJson("/api/v1/marks/sheets/{$sheetA->id}/marks", [
            'batch_uuid' => (string) Str::uuid(), 'cells' => [['mark_id' => $cellA->id, 'value' => 5, 'expected_version' => 1]],
        ])->assertStatus(404);
        $this->actingAs($userB)->postJson('/api/v1/marks/sheets', $this->sheetPayload('S1_EXAM', 1, 1101, ['branch_id' => $this->branchA->id]))->assertStatus(404);

        $this->assertSame('EMPTY', Mark::withoutGlobalScopes()->find($cellA->id)->entry_status);
        $this->assertSame($auditBefore, DB::table('system_audit_trails')->count());
        $this->assertSame($sheetsBefore, MarkSheet::withoutGlobalScopes()->count());
        $ids = array_column($this->actingAs($userB)->getJson('/api/v1/marks/sheets')->json('data'), 'id');
        $this->assertSame([$sheetB->id], $ids);
    }

    /**
     * @isolates GET api/v1/marks/sheets
     * @isolates POST api/v1/marks/sheets
     * @isolates GET api/v1/marks/sheets/{id}
     * @isolates POST api/v1/marks/sheets/{id}/marks
     */
    public function test_a_user_without_the_permission_gets_403(): void
    {
        [$sheetA] = $this->world();
        $cell = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheetA->id)->firstOrFail();
        // hq_it_office never receives a marks permission; hq_exams_director has marks.view but not marks.enter
        $noPerm = $this->userWithRole('hq_it_office');
        $viewer = $this->hqExamsDirector();

        $this->actingAs($noPerm)->getJson('/api/v1/marks/sheets')->assertStatus(403);
        $this->actingAs($noPerm)->getJson("/api/v1/marks/sheets/{$sheetA->id}")->assertStatus(403);
        $this->actingAs($viewer)->postJson('/api/v1/marks/sheets', $this->sheetPayload('S1_EXAM', 1, 1102, ['branch_id' => $this->branchA->id]))->assertStatus(403);
        $this->actingAs($viewer)->postJson("/api/v1/marks/sheets/{$sheetA->id}/marks", [
            'batch_uuid' => (string) Str::uuid(), 'cells' => [['mark_id' => $cell->id, 'value' => 5, 'expected_version' => 1]],
        ])->assertStatus(403);
        $this->assertSame('EMPTY', Mark::withoutGlobalScopes()->find($cell->id)->entry_status);
    }

    public function test_a_closed_module_answers_423_on_every_route(): void
    {
        [$sheetA] = $this->world();
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => false, 'reason' => 'إغلاق للاختبار'])->assertOk();
        $u = $this->branchUser('branch_manager');

        $this->actingAs($u)->getJson('/api/v1/marks/sheets')->assertStatus(423);
        $this->actingAs($u)->postJson('/api/v1/marks/sheets', $this->sheetPayload())->assertStatus(423);
        $this->actingAs($u)->getJson("/api/v1/marks/sheets/{$sheetA->id}")->assertStatus(423);
        $this->actingAs($u)->postJson("/api/v1/marks/sheets/{$sheetA->id}/marks", ['cells' => []])->assertStatus(423);
    }

    public function test_hq_lists_every_branch_and_can_filter_by_branch(): void
    {
        [$sheetA, $sheetB] = $this->world();
        $hq = $this->superAdmin();

        $all = array_column($this->actingAs($hq)->getJson('/api/v1/marks/sheets')->json('data'), 'id');
        sort($all);
        $this->assertSame([$sheetA->id, $sheetB->id], $all);
        $only = array_column($this->actingAs($hq)->getJson('/api/v1/marks/sheets?branch_id=' . $this->branchB->id)->json('data'), 'id');
        $this->assertSame([$sheetB->id], $only);
    }
}
