<?php

namespace Tests\Feature\Marks;

use App\Models\Department;
use App\Models\Marks\MarkSheet;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Owner decision 2026-11-12: a user assigned to sections works only with the students of those sections. */
class SectionScopeTest extends MarksTestCase
{
    use BuildsEntryModes;
    use BuildsSheets;

    private Department $secA;

    private Department $secB;

    private Department $secC;

    private function assign(User $user, Department $d): void
    {
        DB::table('user_sections')->insert(['user_id' => $user->id, 'department_id' => $d->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array{0: User, 1: array, 2: MarkSheet} restricted user, [a, b, c enrollments], sheet */
    private function world(array $assign = ['A']): array
    {
        $this->readyMarks();
        $this->secA = Department::create(['name' => 'شعبة أ', 'code' => 'SA']);
        $this->secB = Department::create(['name' => 'شعبة ب', 'code' => 'SB']);
        $this->secC = Department::create(['name' => 'شعبة ج', 'code' => 'SC']);
        $a = $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['department_id' => $this->secA->id]);
        $b = $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['department_id' => $this->secB->id]);
        $c = $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['department_id' => $this->secC->id]);
        $sheet = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload('S1_EXAM', 1, 1101));
        $map = ['A' => $this->secA, 'B' => $this->secB, 'C' => $this->secC];
        $restricted = $this->branchUser('branch_manager');
        foreach ($assign as $k) {
            $this->assign($restricted, $map[$k]);
        }

        return [$restricted, [$a, $b, $c], $sheet];
    }

    private function cell(MarkSheet $sheet, $e): array
    {
        $m = $this->markOf($sheet, $e);

        return ['mark_id' => $m->id, 'expected_version' => $m->version, 'value' => 10];
    }

    public function test_an_unrestricted_user_sees_every_student(): void
    {
        [$u, , $sheet] = $this->world([]);
        $r = $this->actingAs($u)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk();
        $this->assertCount(3, $r->json('data.cells'));
        $this->assertFalse($r->json('data.section_restricted'));
        $this->assertTrue($r->json('data.can_approve'));
    }

    public function test_a_restricted_user_sees_only_their_section_with_matching_counters(): void
    {
        [$u, [$a], $sheet] = $this->world(['A']);
        $r = $this->actingAs($u)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk();
        $this->assertSame([$a->id], array_column($r->json('data.cells'), 'enrollment_id'));
        $this->assertTrue($r->json('data.section_restricted'));
        $this->assertSame(1, $r->json('data.progress.total'));
        $this->assertSame([$this->secA->id], array_column($r->json('data.groups'), 'id'));
        $this->assertFalse($r->json('data.can_approve'));
    }

    public function test_the_group_filter_never_widens_the_view(): void
    {
        [$u, , $sheet] = $this->world(['A']);
        $r = $this->actingAs($u)->getJson("/api/v1/marks/sheets/{$sheet->id}?group={$this->secB->id}")->assertOk();
        $this->assertSame([], $r->json('data.cells'));
    }

    public function test_two_sections_are_both_visible(): void
    {
        [$u, [$a, $b], $sheet] = $this->world(['A', 'B']);
        $r = $this->actingAs($u)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($r->json('data.cells'), 'enrollment_id'));
    }

    public function test_a_section_subject_sheet_is_limited_to_the_users_section(): void
    {
        $this->readyMarks();
        $this->secA = Department::create(['name' => 'شعبة أ', 'code' => 'SA']);
        $this->secB = Department::create(['name' => 'شعبة ب', 'code' => 'SB']);
        DB::table('subjects')->where('id', $this->subjectByCode(1101))->update(['department_id' => $this->secA->id]);
        $a = $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['department_id' => $this->secA->id]);
        $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['department_id' => $this->secB->id]);
        $sheet = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload('S1_EXAM', 1, 1101));
        $u = $this->branchUser('branch_manager');
        $this->assign($u, $this->secA);

        $r = $this->actingAs($u)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk();
        $this->assertSame([$a->id], array_column($r->json('data.cells'), 'enrollment_id'));
        $this->assertTrue($r->json('data.can_approve'), 'every student of this sheet is in the section');
    }

    public function test_a_student_without_a_section_is_hidden_from_a_restricted_user(): void
    {
        [$u, , $sheet] = $this->world(['A']);
        $n = $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['department_id' => $this->secA->id]);
        DB::table('student_enrollments')->where('id', $n->id)->update(['department_id' => null]);
        $this->actingAs($this->branchUser('branch_manager'))->postJson("/api/v1/marks/sheets/{$sheet->id}/sync-roster")->assertOk();
        $r = $this->actingAs($u)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk();
        $this->assertNotContains($n->id, array_column($r->json('data.cells'), 'enrollment_id'));
    }

    public function test_saving_a_foreign_section_cell_is_refused_and_nothing_is_written(): void
    {
        [$u, [$a, $b], $sheet] = $this->world(['A']);
        $r = $this->saveSheet($u, $sheet, [$this->cell($sheet, $a), $this->cell($sheet, $b)]);
        $r->assertStatus(422);
        $this->assertStringContainsString('ليس من شعبك', $r->json('message'));
        $this->assertNull($this->markOf($sheet, $a)->fresh()->raw_value);

        $this->saveSheet($u, $sheet, [$this->cell($sheet, $a)])->assertOk();
        $this->assertNotNull($this->markOf($sheet, $a)->fresh()->raw_value);
    }

    public function test_by_student_is_404_to_read_and_refused_to_save_outside_the_sections(): void
    {
        [$u, [$a, $b], $sheet] = $this->world(['A']);
        $this->actingAs($u)->getJson("/api/v1/marks/by-student/{$b->id}")->assertNotFound();
        $this->actingAs($u)->getJson("/api/v1/marks/by-student/{$a->id}")->assertOk();
        $this->saveByStudent($u, $b, [$this->cell($sheet, $b)])->assertStatus(403);
        $this->assertNull($this->markOf($sheet, $b)->fresh()->raw_value);
        $this->saveByStudent($u, $a, [$this->cell($sheet, $a)])->assertOk();
    }

    public function test_a_sheet_with_foreign_students_cannot_be_approved_by_a_restricted_user(): void
    {
        [$u, , $sheet] = $this->world(['A']);
        $r = $this->actingAs($u)->postJson("/api/v1/marks/sheets/{$sheet->id}/approve-branch", ['version' => $sheet->version]);
        $r->assertStatus(403);
        $this->assertStringContainsString('خارج شعبك', $r->json('message'));
        $this->assertSame('draft', MarkSheet::withoutGlobalScopes()->find($sheet->id)->status);
    }

    public function test_the_review_print_audit_and_unlock_request_respect_the_sections(): void
    {
        [$u, [$a, $b], $sheet] = $this->world(['A']);
        $print = $this->actingAs($u)->getJson("/api/v1/marks/sheets/{$sheet->id}/review-print")->assertOk();
        $this->assertCount(1, $print->json('data.students'));
        $this->actingAs($u)->getJson("/api/v1/marks/audit?enrollment={$b->id}")->assertNotFound();
        $this->actingAs($u)->getJson("/api/v1/marks/audit?enrollment={$a->id}")->assertOk();
        $this->actingAs($u)->postJson('/api/v1/marks/unlock-requests', ['mark_id' => $this->markOf($sheet, $b)->id, 'reason' => 'سبب كافي للطلب', 'requested_value' => 5])->assertNotFound();
    }

    public function test_an_hq_user_with_rows_stays_unrestricted(): void
    {
        [, , $sheet] = $this->world([]);
        $hq = $this->superAdmin();
        $this->assign($hq, $this->secA);
        $this->assertSame([], $hq->sectionIds());
        $r = $this->actingAs($hq)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk();
        $this->assertCount(3, $r->json('data.cells'));
    }
}
