<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\RuleSetVersion;
use Illuminate\Support\Facades\DB;

/** T025: POST/GET /api/v1/marks/sheets. */
class SheetCreationTest extends MarksTestCase
{
    use BuildsSheets;

    public function test_post_is_idempotent_on_the_natural_key_and_seeds_marks_from_the_roster(): void
    {
        $this->readyMarks();
        $a = $this->enrollmentFor($this->branchA);
        $this->enrollmentFor($this->branchA);
        $this->enrollmentFor($this->branchB);
        $user = $this->branchUser('branch_manager');

        $first = $this->createSheet($user, $this->sheetPayload());
        $first->assertStatus(201)->assertJson(['success' => true, 'data' => ['period_key' => 'S1_EXAM', 'component' => 'EXAM', 'status' => 'draft', 'round' => 'FIRST']]);
        $id = $first->json('data.id');

        $second = $this->createSheet($user, $this->sheetPayload());
        $second->assertStatus(200)->assertJson(['data' => ['id' => $id]]);

        $this->assertSame(1, MarkSheet::withoutGlobalScopes()->count());
        $marks = Mark::withoutGlobalScopes()->where('mark_sheet_id', $id)->get();
        $this->assertCount(2, $marks, 'only branch A ENROLLED students');
        $this->assertSame(['EMPTY'], $marks->pluck('entry_status')->unique()->all());
        $this->assertSame('28.00', $marks->first()->max_value, 'frozen from the bound rule set (exam max of subject 1101)');
        $this->assertTrue($marks->contains('enrollment_id', $a->id));
        $this->assertSame($this->branchA->id, MarkSheet::withoutGlobalScopes()->find($id)->branch_id);
    }

    public function test_creation_outside_the_period_window_is_422_period_closed_and_creates_nothing(): void
    {
        $this->readyMarks(['S1_EXAM']);
        $this->openPeriod('S2_EXAM', null, false);
        $this->enrollmentFor($this->branchA);

        $this->createSheet($this->branchUser('branch_manager'), $this->sheetPayload('S2_EXAM'))
            ->assertStatus(422)->assertJson(['success' => false, 'code' => 'period_closed']);
        $this->assertSame(0, MarkSheet::withoutGlobalScopes()->count());
    }

    public function test_the_bound_rule_set_version_never_changes_and_first_use_is_marked_once(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $user = $this->branchUser('branch_manager');

        $this->assertNull(RuleSetVersion::find($this->version->id)->first_used_at);
        $one = $this->createSheet($user, $this->sheetPayload('S1_EXAM'))->assertStatus(201);
        $this->createSheet($user, $this->sheetPayload('S1_EXAM', 1, 1102))->assertStatus(201);
        $this->createSheet($user, $this->sheetPayload('S1_EXAM'))->assertStatus(200);

        $this->assertSame($this->version->id, $one->json('data.rule_set_version_id'));
        $this->assertNotNull(RuleSetVersion::find($this->version->id)->first_used_at);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'RULE_VERSION_FIRST_USED')->count());
        $this->assertSame(0, DB::table('system_audit_trails')->whereIn('event_type', ['MARK_ENTERED', 'MARK_CHANGED'])->count(), 'creating a sheet writes no mark audit');
    }

    public function test_requires_central_is_resolved_from_the_rule_set(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $this->enrollmentFor($this->branchA, 'REGULAR', 3);
        $manager = $this->branchUser('branch_manager');

        $this->assertFalse($this->createSheet($manager, $this->sheetPayload('S1_EXAM'))->json('data.requires_central'));
        $this->assertTrue($this->createSheet($manager, $this->sheetPayload('S2_EXAM'))->json('data.requires_central'));

        $diploma = $this->createSheet($this->hqExamsDirector(), $this->sheetPayload('DIPLOMA_FINAL', 3, 3101, ['branch_id' => $this->branchA->id]));
        $diploma->assertStatus(201)->assertJson(['data' => ['component' => 'DIPLOMA_EXAM', 'requires_central' => true]]);
    }

    public function test_no_effective_rule_set_is_422(): void
    {
        $this->openMarksModule();
        $this->openPeriod('S1_EXAM');
        $this->enrollmentFor($this->branchA);

        $this->createSheet($this->branchUser('branch_manager'), $this->sheetPayload())
            ->assertStatus(422)->assertJson(['success' => false, 'code' => 'validation']);
        $this->assertSame(0, MarkSheet::withoutGlobalScopes()->count());
    }

    public function test_show_creates_nothing_and_works_without_marks_enter(): void
    {
        $this->readyMarks();
        $e = $this->enrollmentFor($this->branchA);
        $sheet = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload());
        $before = [DB::table('mark_sheets')->count(), DB::table('marks')->count(), DB::table('system_audit_trails')->count()];

        $viewer = $this->hqExamsDirector();
        $this->assertFalse($viewer->hasPermission('marks.enter'));
        $r = $this->actingAs($viewer)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk();
        $r->assertJsonPath('data.sheet.id', $sheet->id);
        $this->assertCount(1, $r->json('data.cells'));
        $this->assertSame($e->id, $r->json('data.cells.0.enrollment_id'));
        $this->assertFalse($r->json('data.cells.0.editable'), 'a viewer without marks.enter cannot edit');

        $before[2]++; // the only write: the audit entry for opening the sheet (owner decision 2026-11-12)
        $this->assertSame($before, [DB::table('mark_sheets')->count(), DB::table('marks')->count(), DB::table('system_audit_trails')->count()]);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'MARK_SHEET_VIEWED')->count());
    }

    public function test_roster_is_active_enrollments_only(): void
    {
        $this->readyMarks();
        $in = $this->enrollmentFor($this->branchA);
        $voided = $this->enrollmentFor($this->branchA);
        $this->voidEnrollment($voided);
        $suspended = $this->enrollmentFor($this->branchA);
        DB::table('student_enrollments')->where('id', $suspended->id)->update(['annual_status' => 'SUSPENDED']);
        $provisional = $this->enrollmentFor($this->branchA);
        DB::table('student_enrollments')->where('id', $provisional->id)->update(['annual_status' => 'PROVISIONAL']);
        $otherLevel = $this->enrollmentFor($this->branchA, 'REGULAR', 2);

        $sheet = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload());

        $this->assertSame([$in->id], Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->pluck('enrollment_id')->all());
        $this->assertNotContains($otherLevel->id, Mark::withoutGlobalScopes()->pluck('enrollment_id')->all());
    }

    public function test_index_lists_own_branch_sheets_only(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $this->enrollmentFor($this->branchB);
        $sheetA = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload());
        $this->sheetFor($this->otherBranchManager(), $this->sheetPayload());

        $r = $this->actingAs($this->branchUser('branch_manager'))->getJson('/api/v1/marks/sheets?period=S1_EXAM')->assertOk();
        $this->assertSame([$sheetA->id], array_column($r->json('data'), 'id'));
    }
}
