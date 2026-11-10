<?php

namespace Tests\Feature\Marks;

use Illuminate\Support\Facades\DB;

/** Screen review follow-up E1, E7, E9, E10, E11, E12. */
class MarksPagesFixesTest extends MarksTestCase
{
    use BuildsEntryModes;
    use BuildsSeats;
    use BuildsSheets;

    private function attend(int $studentId, string $date, string $status): void
    {
        DB::table('student_attendance')->insert(['student_id' => $studentId, 'record_date' => $date, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_e1_the_counter_counts_the_codes_the_attendance_screen_writes(): void
    {
        [$user, [$e]] = $this->entryWorld(1);
        $this->attend($e->student_id, '2031-10-01', 'ABSENT_UNEXCUSED');
        $this->attend($e->student_id, '2031-10-02', 'ABSENT_UNEXCUSED');
        $this->attend($e->student_id, '2031-10-03', 'ABSENT');
        $this->attend($e->student_id, '2031-10-04', 'ABSENT_EXCUSED');
        $this->attend($e->student_id, '2031-10-05', 'EXCUSED');

        $r = $this->actingAs($user)->getJson("/api/v1/marks/by-student/{$e->id}")->assertOk();
        $this->assertSame(3, $r->json('data.absence.unexcused'));
        $this->assertSame(2, $r->json('data.absence.excused'));
    }

    public function test_e7_by_student_cells_are_not_editable_after_the_period_closed(): void
    {
        [$user, [$e], $one] = $this->entryWorld(1);
        $this->actingAs($user)->getJson("/api/v1/marks/by-student/{$e->id}")->assertOk()->assertJsonPath('data.cells.0.editable', true);

        $this->openPeriod('S1_EXAM', null, false);
        $this->actingAs($user)->getJson("/api/v1/marks/by-student/{$e->id}")->assertOk()->assertJsonPath('data.cells.0.editable', false);
    }

    public function test_e9_sheets_list_filters_by_component_and_reports_the_total(): void
    {
        [$user] = $this->entryWorld(1);
        $r = $this->actingAs($user)->getJson('/api/v1/marks/sheets')->assertOk();
        $this->assertGreaterThan(0, $r->json('total'));
        $this->assertSame(count($r->json('data')), $r->json('total'));
        $this->actingAs($user)->getJson('/api/v1/marks/sheets?component=DIPLOMA_EXAM')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_e9_sheets_page_has_branch_and_year_columns_for_headquarters(): void
    {
        $this->readyMarks();
        $html = $this->actingAs($this->hqDirector())->get('/marks/sheets')->assertOk()->getContent();
        foreach (['filter-branch', 'filter-year', 'العام الدراسي'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }

    public function test_e10_diploma_page_lists_both_diploma_periods_with_a_subject_column(): void
    {
        $this->readyMarks();
        $html = $this->actingAs($this->hqExamsDirector())->get('/marks/diploma')->assertOk()->getContent();
        $this->assertStringContainsString("component: 'DIPLOMA_EXAM'", $html);
        $this->assertStringNotContainsString("period: 'DIPLOMA_FINAL'", $html);
        $this->assertStringContainsString('<th>المقرر</th>', $html);
    }

    public function test_e11_confidential_list_is_diploma_only_and_reports_the_total(): void
    {
        $this->seatWorld();
        $diploma = $this->named($this->branchA, 'أحمد', 3);
        $other = $this->named($this->branchA, 'سالم', 1);

        $r = $this->actingAs($this->hqDirector())->getJson("/api/v1/marks/confidential?year={$this->yearId}")->assertOk();
        $ids = collect($r->json('data'))->pluck('enrollment_id')->all();
        $this->assertContains($diploma->id, $ids);
        $this->assertNotContains($other->id, $ids);
        $this->assertSame(1, $r->json('total'));
    }

    public function test_e12_legacy_page_carries_branch_and_level_columns(): void
    {
        $this->readyMarks();
        $html = $this->actingAs($this->hqDirector())->get('/marks/legacy')->assertOk()->getContent();
        $this->assertStringContainsString('<th>الفرع</th>', $html);
        $this->assertStringContainsString('<th>المرحلة</th>', $html);
    }
}
