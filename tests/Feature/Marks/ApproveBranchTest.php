<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use App\Models\Marks\MarkApprovalEvent;
use App\Models\Marks\MarkSheet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** T048: POST /api/v1/marks/sheets/{id}/approve-branch (US3.1, US3.4, US3.5, SC-003). */
class ApproveBranchTest extends MarksTestCase
{
    use BuildsSheets;

    /** @return array{0: MarkSheet, 1: \App\Models\User, 2: array<int, \App\Models\StudentEnrollment>} */
    private function world(int $students = 3, string $period = 'S1_EXAM', int $subject = 1101): array
    {
        $this->readyMarks();
        $enrollments = [];
        for ($i = 0; $i < $students; $i++) {
            $enrollments[] = $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => "علي{$i}"]);
        }
        $user = $this->branchUser('branch_manager');

        return [$this->sheetFor($user, $this->sheetPayload($period, 1, $subject)), $user, $enrollments];
    }

    private function enter(MarkSheet $sheet, $user, array $byMarkId): void
    {
        $cells = [];
        foreach ($this->markRows($sheet) as $m) {
            if (isset($byMarkId[$m['mark_id']])) {
                $cells[] = ['mark_id' => $m['mark_id'], 'expected_version' => $m['version']] + $byMarkId[$m['mark_id']];
            }
        }
        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => $cells])->assertOk();
    }

    private function fillAll(MarkSheet $sheet, $user): void
    {
        $this->enter($sheet, $user, array_fill_keys(array_column($this->markRows($sheet), 'mark_id'), ['value' => 10]));
    }

    private function approve(MarkSheet $sheet, $user, ?int $version = null)
    {
        return $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/approve-branch", ['version' => $version ?? MarkSheet::withoutGlobalScopes()->find($sheet->id)->version]);
    }

    public function test_a_complete_sheet_is_approved_and_locked(): void
    {
        [$sheet, $user] = $this->world();
        $this->fillAll($sheet, $user);

        $this->approve($sheet, $user)->assertOk()->assertJson(['success' => true, 'data' => ['status' => 'branch_approved', 'version' => $sheet->version + 1]]);

        $this->assertSame('branch_approved', MarkSheet::withoutGlobalScopes()->find($sheet->id)->status);
        $this->assertSame(1, MarkApprovalEvent::where('mark_sheet_id', $sheet->id)->count());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'SHEET_BRANCH_APPROVED')->count());
    }

    public function test_a_sheet_with_an_old_fractional_mark_is_approved_only_after_the_mark_is_made_whole(): void
    {
        [$sheet, $user] = $this->world();
        $this->fillAll($sheet, $user);
        $markId = $this->markRows($sheet)[0]['mark_id'];
        DB::table('marks')->where('id', $markId)->update(['raw_value' => '7.50']); // entered before 2.30.0

        $this->assertStringContainsString('درجات بكسور (عددها 1)', $this->approve($sheet, $user)->assertStatus(422)->json('message'));
        $this->assertSame('draft', MarkSheet::withoutGlobalScopes()->find($sheet->id)->status);

        $this->enter($sheet, $user, [$markId => ['value' => 8]]);
        $this->approve($sheet, $user)->assertOk();
    }

    public function test_empty_required_cells_give_422_incomplete_sheet_listing_the_students(): void
    {
        [$sheet, $user, $enrollments] = $this->world(3);
        $rows = $this->markRows($sheet);
        $this->enter($sheet, $user, [$rows[0]['mark_id'] => ['value' => 10]]);

        $r = $this->approve($sheet, $user);

        $r->assertStatus(422)->assertJson(['success' => false, 'code' => 'incomplete_sheet']);
        $missing = $r->json('errors.missing');
        $this->assertCount(2, $missing);
        $this->assertStringStartsWith('علي1 ', $missing[0]['name']);
        $this->assertStringStartsWith('علي2 ', $missing[1]['name']);
        $this->assertSame([$enrollments[1]->id, $enrollments[2]->id], array_column($missing, 'enrollment_id'));
        $this->assertArrayHasKey('enrollment_id', $missing[0]);
        $this->assertSame('draft', MarkSheet::withoutGlobalScopes()->find($sheet->id)->status);
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'SHEET_BRANCH_APPROVED')->count());
    }

    public function test_absence_cheating_and_an_explicit_zero_count_as_filled(): void
    {
        [$sheet, $user] = $this->world(3);
        $ids = array_column($this->markRows($sheet), 'mark_id');
        $this->enter($sheet, $user, [
            $ids[0] => ['value' => 0],
            $ids[1] => ['status' => 'ABSENT_EXCUSED'],
            $ids[2] => ['status' => 'CHEATING'],
        ]);

        $this->approve($sheet, $user)->assertOk();
    }

    public function test_a_blind_students_exempt_computer_cell_is_not_required_and_excluded_students_are_ignored(): void
    {
        $this->readyMarks();
        $blind = $this->enrollmentFor($this->branchA);
        $regular = $this->enrollmentFor($this->branchA);
        $left = $this->enrollmentFor($this->branchA);
        DB::table('students')->where('id', $blind->student_id)->update(['computer_exempt' => true]);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload('S1_EXAM', 1, 1111));
        DB::table('marks')->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $left->id)->update(['roster_state' => 'EXCLUDED']);
        $regularCell = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $regular->id)->firstOrFail();
        $this->enter($sheet, $user, [$regularCell->id => ['value' => 10]]);

        $this->approve($sheet, $user)->assertOk();
    }

    public function test_a_closed_period_blocks_the_approval(): void
    {
        [$sheet, $user] = $this->world(1);
        $this->fillAll($sheet, $user);
        $this->openPeriod('S1_EXAM', null, false);

        $this->approve($sheet, $user)->assertStatus(422)->assertJson(['code' => 'period_closed']);
        $this->assertSame('draft', MarkSheet::withoutGlobalScopes()->find($sheet->id)->status);
    }

    public function test_editing_after_approval_is_423_locked_with_the_unlock_hint(): void
    {
        [$sheet, $user] = $this->world(1);
        $this->fillAll($sheet, $user);
        $this->approve($sheet, $user)->assertOk();
        $row = $this->markRows($sheet)[0];

        $r = $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", [
            'batch_uuid' => (string) Str::uuid(), 'cells' => [['mark_id' => $row['mark_id'], 'value' => 3, 'expected_version' => $row['version']]],
        ]);

        $r->assertStatus(423)->assertJson(['code' => 'locked']);
        $this->assertStringContainsString('فك اعتماد', $r->json('message'));
        $this->assertSame('10.00', Mark::withoutGlobalScopes()->find($row['mark_id'])->raw_value);
        $sheetView = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk();
        $this->assertTrue($sheetView->json('data.sheet.locked'));
        $this->assertSame([false], array_unique(array_column($sheetView->json('data.cells'), 'editable')));
    }

    public function test_approving_twice_is_refused(): void
    {
        [$sheet, $user] = $this->world(1);
        $this->fillAll($sheet, $user);
        $this->approve($sheet, $user)->assertOk();

        $this->approve($sheet, $user, 2)->assertStatus(422)->assertJson(['code' => 'illegal_transition']);
        $this->assertSame(1, MarkApprovalEvent::where('mark_sheet_id', $sheet->id)->count());
    }

    public function test_a_stale_version_is_409_and_a_missing_version_is_422(): void
    {
        [$sheet, $user] = $this->world(1);
        $this->fillAll($sheet, $user);

        $this->approve($sheet, $user, 77)->assertStatus(409)->assertJson(['code' => 'version_conflict']);
        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/approve-branch", [])->assertStatus(422);
        $this->assertSame('draft', MarkSheet::withoutGlobalScopes()->find($sheet->id)->status);
    }

    public function test_the_coursework_sheet_and_the_exam_sheet_are_approved_independently(): void
    {
        [$exam, $user] = $this->world(2, 'S1_EXAM');
        $coursework = $this->sheetFor($user, $this->sheetPayload('S1_COURSEWORK'));
        $this->fillAll($exam, $user);
        $this->approve($exam, $user)->assertOk();

        $this->assertSame('draft', MarkSheet::withoutGlobalScopes()->find($coursework->id)->status, 'the coursework sheet is untouched');
        $row = $this->markRows($coursework)[0];
        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$coursework->id}/marks", [
            'batch_uuid' => (string) Str::uuid(), 'cells' => [['mark_id' => $row['mark_id'], 'value' => 4, 'expected_version' => $row['version']]],
        ])->assertOk();
        $this->approve($coursework, $user)->assertStatus(422)->assertJson(['code' => 'incomplete_sheet']);
        $this->fillAll($coursework, $user);
        $this->approve($coursework, $user)->assertOk();
    }

    /** @isolates POST api/v1/marks/sheets/{id}/approve-branch */
    public function test_branch_isolation_and_permission(): void
    {
        [$sheet, $user] = $this->world(1);
        $this->fillAll($sheet, $user);
        $this->enrollmentFor($this->branchB);
        $before = DB::table('system_audit_trails')->where('event_type', 'like', 'SHEET_%')->count();

        // another branch: 404 without a trace
        $this->approve($sheet, $this->otherBranchManager(), 1)->assertStatus(404);
        // no marks.approve_branch (the exams director only has view / central / diploma entry)
        $this->approve($sheet, $this->hqExamsDirector(), 1)->assertStatus(403);
        $this->approve($sheet, $this->userWithRole('hq_it_office'), 1)->assertStatus(403);
        $this->assertSame('draft', MarkSheet::withoutGlobalScopes()->find($sheet->id)->status);
        $this->assertSame($before, DB::table('system_audit_trails')->where('event_type', 'like', 'SHEET_%')->count());
        $this->assertSame(0, MarkApprovalEvent::count());

        // own branch with the permission
        $this->approve($sheet, $user)->assertOk();
    }

    /** @isolates POST api/v1/marks/sheets/{id}/approve-branch */
    public function test_m1_an_hq_holder_of_approve_branch_may_approve_a_sheet_of_another_branch_while_a_branch_user_gets_404(): void
    {
        [$sheet, $user] = $this->world(1);
        $this->fillAll($sheet, $user);

        // a branch-scoped manager of branch B cannot even see it
        $this->approve($sheet, $this->otherBranchManager(), 1)->assertStatus(404);
        $this->assertSame('draft', MarkSheet::withoutGlobalScopes()->find($sheet->id)->status);

        // HQ studies and exams office director (no branch) holds marks.approve_branch and approves any branch (client decision M-1)
        $hq = $this->hqDirector();
        $this->assertTrue($hq->hasPermission('marks.approve_branch'));
        $this->assertNotSame($this->branchA->id, $hq->branch_id);
        $this->approve($sheet, $hq)->assertOk()->assertJson(['success' => true, 'data' => ['status' => 'branch_approved']]);
        $this->assertSame('branch_approved', MarkSheet::withoutGlobalScopes()->find($sheet->id)->status);
    }

    public function test_the_closed_module_answers_423(): void
    {
        [$sheet, $user] = $this->world(1);
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => false, 'reason' => 'إغلاق للاختبار'])->assertOk();

        $this->approve($sheet, $user, 1)->assertStatus(423);
    }

    public function test_the_sheet_page_offers_the_approve_button_and_the_missing_students_dialog(): void
    {
        [$sheet, $user] = $this->world(1);
        $html = $this->actingAs($user)->get("/marks/sheets/{$sheet->id}")->assertOk()->getContent();

        foreach (['اعتماد نهائي', 'id="approve-dialog"', 'approve-branch', 'طباعة كشف المراجعة', 'review-print', 'الطلاب الذين لم تُرصد درجاتهم', 'locked'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }
}
