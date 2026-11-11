<?php

namespace Tests\Feature\Marks;

use App\Models\Department;
use App\Models\Marks\Mark;
use Illuminate\Support\Facades\DB;

/** T038: by-subject, by-student and by-group entry go through the one writer and leave identical traces (US2.4). */
class EntryModesTest extends MarksTestCase
{
    use BuildsEntryModes;
    use BuildsSheets;

    /** @return array<string, mixed> comparable footprint of one student: rows, versions and audit entries without ids */
    private function footprint($enrollment, $one, $two): array
    {
        $rows = [];
        foreach ([$one, $two] as $sheet) {
            $m = $this->markOf($sheet, $enrollment);
            $rows[] = [$m->raw_value, $m->entry_status, (int) $m->version, $m->last_batch_uuid !== null];
        }
        $audit = DB::table('system_audit_trails')->where('entity_id', 'like', "enrollment:{$enrollment->id}/%")->orderBy('id')->get()
            ->map(fn ($a) => [$a->event_type, $a->old_values, $a->new_values, $a->reason, $a->branch_id])->all();

        return ['rows' => $rows, 'audit' => $audit];
    }

    public function test_the_three_modes_produce_identical_rows_versions_and_audit_entries(): void
    {
        $other = Department::create(['name' => 'اللغة العربية', 'code' => 'ARB-EN']);
        $this->readyMarks();
        $bySubject = $this->enrollmentFor($this->branchA);
        $byStudent = $this->enrollmentFor($this->branchA);
        $byGroup = $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['department_id' => $other->id]);
        $user = $this->branchUser('branch_manager');
        $one = $this->sheetFor($user, $this->sheetPayload('S1_EXAM', 1, 1101));
        $two = $this->sheetFor($user, $this->sheetPayload('S1_EXAM', 1, 1102));

        // by subject: one POST per sheet
        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $bySubject)->id, 'value' => 20, 'expected_version' => 1]])->assertOk();
        $this->saveSheet($user, $two, [['mark_id' => $this->markOf($two, $bySubject)->id, 'status' => 'ABSENT_UNEXCUSED', 'expected_version' => 1]])->assertOk();

        // by student: both sheets in one POST
        $this->saveByStudent($user, $byStudent, [
            ['mark_id' => $this->markOf($one, $byStudent)->id, 'value' => 20, 'expected_version' => 1],
            ['mark_id' => $this->markOf($two, $byStudent)->id, 'status' => 'ABSENT_UNEXCUSED', 'expected_version' => 1],
        ])->assertOk()->assertJson(['data' => ['saved' => 2]]);

        // by group: read the section's slice, then save through the sheet endpoint
        foreach ([$one, $two] as $sheet) {
            $slice = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}?group={$other->id}")->assertOk();
            $this->assertSame([$byGroup->id], array_column($slice->json('data.cells'), 'enrollment_id'));
        }
        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $byGroup)->id, 'value' => 20, 'expected_version' => 1]])->assertOk();
        $this->saveSheet($user, $two, [['mark_id' => $this->markOf($two, $byGroup)->id, 'status' => 'ABSENT_UNEXCUSED', 'expected_version' => 1]])->assertOk();

        $a = $this->footprint($bySubject, $one, $two);
        $b = $this->footprint($byStudent, $one, $two);
        $c = $this->footprint($byGroup, $one, $two);
        $this->assertSame([['20.00', 'VALUE', 2, true], [null, 'ABSENT_UNEXCUSED', 2, true]], $a['rows']);
        $this->assertSame($a, $b);
        $this->assertSame($a, $c);
        $this->assertCount(2, $a['audit']);
    }

    public function test_the_group_filter_narrows_the_cells_but_not_the_sheet_progress_and_lists_the_groups(): void
    {
        $other = Department::create(['name' => 'اللغة العربية', 'code' => 'ARB-EN']);
        $this->readyMarks();
        $first = $this->enrollmentFor($this->branchA);
        $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['department_id' => $other->id]);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload());

        $all = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk();
        $this->assertCount(2, $all->json('data.cells'));
        $this->assertContains($other->id, array_column($all->json('data.groups'), 'id'));

        $slice = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}?group={$first->department_id}")->assertOk();
        $this->assertCount(1, $slice->json('data.cells'));
        $this->assertSame(2, $slice->json('data.progress.total'), 'progress always describes the whole sheet');
        $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}?group=abc")->assertStatus(422);
    }

    public function test_by_student_get_returns_the_students_cells_across_sheets_with_editability(): void
    {
        [$user, [$e], $one, $two] = $this->entryWorld(1);
        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'value' => 25, 'expected_version' => 1]])->assertOk();

        $r = $this->actingAs($user)->getJson("/api/v1/marks/by-student/{$e->id}")->assertOk();

        $this->assertSame($e->id, $r->json('data.enrollment.id'));
        $this->assertNotEmpty($r->json('data.enrollment.student_name'));
        $cells = collect($r->json('data.cells'));
        $this->assertSame([$one->id, $two->id], $cells->pluck('sheet_id')->sort()->values()->all());
        $cell = $cells->firstWhere('sheet_id', $one->id);
        $this->assertEquals(25, $cell['value']);
        $this->assertSame(2, $cell['version']);
        $this->assertTrue($cell['editable']);
        $this->assertNotEmpty($cell['subject_name']);
        $this->assertSame('S1_EXAM', $cell['period_key']);

        DB::table('mark_sheets')->where('id', $two->id)->update(['status' => 'branch_approved']);
        $locked = collect($this->actingAs($user)->getJson("/api/v1/marks/by-student/{$e->id}")->json('data.cells'))->firstWhere('sheet_id', $two->id);
        $this->assertFalse($locked['editable']);
    }

    public function test_by_student_rejects_a_cell_of_another_student_a_foreign_sheet_and_a_locked_sheet(): void
    {
        [$user, [$e, $f], $one, $two] = $this->entryWorld(2);
        $before = $this->auditCount();

        $this->saveByStudent($user, $e, [['mark_id' => $this->markOf($one, $f)->id, 'value' => 10, 'expected_version' => 1]])->assertStatus(422);

        DB::table('mark_sheets')->where('id', $two->id)->update(['status' => 'branch_approved']);
        $this->saveByStudent($user, $e, [
            ['mark_id' => $this->markOf($one, $e)->id, 'value' => 10, 'expected_version' => 1],
            ['mark_id' => $this->markOf($two, $e)->id, 'value' => 10, 'expected_version' => 1],
        ])->assertStatus(423);

        $this->assertSame('EMPTY', $this->markOf($one, $e)->entry_status, 'all or nothing across sheets');
        $this->assertSame($before, $this->auditCount());
    }

    public function test_by_student_cannot_reach_the_diploma_exam_without_its_permission(): void
    {
        $this->readyMarks();
        $e = $this->enrollmentFor($this->branchA, 'REGULAR', 3);
        $diploma = $this->sheetFor($this->hqExamsDirector(), $this->sheetPayload('DIPLOMA_FINAL', 3, 3101, ['branch_id' => $this->branchA->id]));
        $user = $this->branchUser('branch_manager');

        $this->saveByStudent($user, $e, [['mark_id' => $this->markOf($diploma, $e)->id, 'value' => 10, 'expected_version' => 1]])->assertStatus(404);
        $listed = collect($this->actingAs($user)->getJson("/api/v1/marks/by-student/{$e->id}")->assertOk()->json('data.cells'));
        $this->assertTrue($listed->where('sheet_id', $diploma->id)->isEmpty(), 'the branch never sees the diploma exam');
        $this->assertSame('EMPTY', $this->markOf($diploma, $e)->entry_status);
    }
}
