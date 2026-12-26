<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use Illuminate\Support\Facades\DB;

/** T070: the DIPLOMA_EXAM component is entered centrally (marks.enter_diploma) and then approved centrally (US6.4, US6.5). */
class DiplomaEntryTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsEntryModes;
    use BuildsSheets;

    private function diplomaSheet()
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA, 'REGULAR', 3);
        $this->enrollmentFor($this->branchA, 'REGULAR', 3);

        return $this->sheetFor($this->hqExamsDirector(), $this->sheetPayload('DIPLOMA_FINAL', 3, 3101, ['branch_id' => $this->branchA->id]));
    }

    public function test_a_branch_user_cannot_create_see_or_enter_the_diploma_exam(): void
    {
        $sheet = $this->diplomaSheet();
        $cell = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->firstOrFail();

        foreach (['branch_manager', 'branch_exams_officer'] as $role) {
            $user = $this->branchUser($role);
            $this->createSheet($user, $this->sheetPayload('DIPLOMA_FINAL', 3, 3101))->assertStatus(403);
            $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertStatus(404);
            $this->saveSheet($user, $sheet, [['mark_id' => $cell->id, 'value' => 10, 'expected_version' => 1]])->assertStatus(404);
            $this->actingAs($user)->get("/marks/diploma")->assertStatus(403);
        }
        $this->assertNull(Mark::withoutGlobalScopes()->find($cell->id)->raw_value);
    }

    public function test_the_holders_save_with_the_same_validation_absence_and_audit(): void
    {
        $sheet = $this->diplomaSheet();
        $cells = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->orderBy('id')->get();

        foreach ([$this->hqExamsDirector(), $this->hqDirector()] as $holder) {
            $this->saveSheet($holder, $sheet, [['mark_id' => $cells[0]->id, 'value' => 999, 'expected_version' => Mark::withoutGlobalScopes()->find($cells[0]->id)->version]])
                ->assertStatus(422);
        }
        $this->assertNull(Mark::withoutGlobalScopes()->find($cells[0]->id)->raw_value, 'an out-of-range value is refused');

        $auditBefore = DB::table('system_audit_trails')->where('event_type', 'MARK_ENTERED')->count();
        $this->saveSheet($this->hqExamsDirector(), $sheet, [
            ['mark_id' => $cells[0]->id, 'value' => 15, 'expected_version' => 1],
            ['mark_id' => $cells[1]->id, 'status' => 'ABSENT_UNEXCUSED', 'expected_version' => 1],
        ])->assertOk();

        $this->assertSame('15.00', Mark::withoutGlobalScopes()->find($cells[0]->id)->raw_value);
        $this->assertSame('ABSENT_UNEXCUSED', Mark::withoutGlobalScopes()->find($cells[1]->id)->entry_status);
        $this->assertSame($auditBefore + 2, DB::table('system_audit_trails')->where('event_type', 'MARK_ENTERED')->count());
    }

    public function test_the_diploma_sheet_then_goes_through_central_approval_only(): void
    {
        $sheet = $this->diplomaSheet();
        $hq = $this->hqExamsDirector();
        $cells = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->get()
            ->map(fn ($m) => ['mark_id' => $m->id, 'value' => 12, 'expected_version' => $m->version])->all();
        $this->saveSheet($hq, $sheet, $cells)->assertOk();

        $this->actingAs($this->branchUser('branch_manager'))->postJson("/api/v1/marks/sheets/{$sheet->id}/approve-branch", ['version' => $this->sheetNow($sheet)->version])->assertStatus(404);

        $this->actingAs($this->hqDirector())->postJson("/api/v1/marks/sheets/{$sheet->id}/approve-branch", ['version' => $this->sheetNow($sheet)->version])->assertOk();
        $queued = array_column($this->actingAs($this->hqDirector())->getJson('/api/v1/marks/central/queue')->assertOk()->json('data'), 'id');
        $this->assertContains($sheet->id, $queued);
        $this->actingAs($this->branchUser('branch_manager'))->getJson('/api/v1/marks/central/queue')->assertStatus(403);

        $version = $this->sheetNow($sheet)->version;
        $this->actingAs($hq)->postJson("/api/v1/marks/central/sheets/{$sheet->id}/approve", ['version' => $version])->assertStatus(422)->assertJsonPath('code', 'illegal_transition');
        $this->actingAs($hq)->postJson('/api/v1/marks/central/sheets/approve-bulk', ['sheets' => [['id' => $sheet->id, 'version' => $version]]])
            ->assertOk()->assertJsonPath('data.approved', [])->assertJsonPath('data.refused.0.id', $sheet->id);
        $this->assertSame('branch_approved', $this->sheetNow($sheet)->status, 'who entered the marks does not approve them centrally');

        // one corrected mark is enough, for the general manager too
        $gm = $this->superAdmin();
        $markId = $cells[0]['mark_id'];
        DB::table('marks')->where('id', $markId)->update(['updated_by' => $gm->id]);
        $this->actingAs($gm)->postJson("/api/v1/marks/central/sheets/{$sheet->id}/approve", ['version' => $version])->assertStatus(422);

        $this->actingAs($this->hqDirector())->postJson("/api/v1/marks/central/sheets/{$sheet->id}/approve", ['version' => $version])->assertOk();
        $this->assertSame('central_approved', $this->sheetNow($sheet)->status);
    }

    public function test_the_diploma_page_renders_for_the_central_holders_only(): void
    {
        $this->diplomaSheet();
        $html = $this->actingAs($this->hqDirector())->get('/marks/diploma')->assertOk()->assertSee('diplomaPage()', false)->getContent();

        $this->assertStringContainsString('dir="rtl"', $html);
        foreach (['درجات الدبلوم', 'فتح كشف دبلوم جديد', 'فتح الكشف', 'الفرع', 'المقرر'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['diploma-filters', 'diploma-open', 'diploma-sheets', 'open-branch', 'open-subject'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html);
        }
        $this->assertStringContainsString('/api/v1/marks/sheets', $html);
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
        $this->actingAs($this->hqExamsDirector())->get('/marks/diploma')->assertOk();
        $this->actingAs($this->userWithRole('hq_it_office'))->get('/marks/diploma')->assertStatus(403);
    }
}
