<?php

namespace Tests\Feature\Marks;

use App\Models\AcademicYear;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\OperationalWindow;
use App\Models\Student;
use App\Support\Modules\FeatureSwitch;

/** 2.34.0: the figures of the dashboard come from the mark sheets themselves, and a branch sees only its own. */
class DashboardMarksProgressTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;

    private function summary($user): array
    {
        AcademicYear::query()->update(['is_current' => false]);
        AcademicYear::whereKey($this->yearId)->update(['is_current' => true]);

        return $this->actingAs($user)->getJson('/api/v1/hq/dashboard?refresh=1')->assertOk()->json();
    }

    private function cells(int $branchId): int
    {
        return Mark::withoutGlobalScopes()->where('branch_id', $branchId)->where('roster_state', 'ACTIVE')->where('is_required', true)->count();
    }

    public function test_sheets_are_counted_per_branch_and_trial_branches_stay_out_of_the_central_figures(): void
    {
        $this->approvedSheet('S1_EXAM');                       // approved for good by the branch
        $waiting = $this->approvedSheet('S2_EXAM');            // still needs the central approval
        $returned = $this->filledSheet('S1_EXAM', 1, 1101, true);
        MarkSheet::withoutGlobalScopes()->whereKey($returned->id)->update(['status' => MarkSheet::STATUS_RETURNED]);
        OperationalWindow::where('academic_year_id', $waiting->academic_year_id)->update(['is_active' => true, 'start_at' => now()->subWeek(), 'end_at' => now()->addWeek()]);

        $marks = $this->summary($this->hq())['marks'];
        $rows = collect($marks['rows'])->keyBy('id');
        foreach ([$this->branchA->id, $this->branchB->id] as $branchId) {
            $this->assertSame(Student::withoutGlobalScopes()->where('branch_id', $branchId)->where('academic_status', 'ENROLLED_ACTIVE')->count(), $rows[$branchId]['students']);
            $this->assertSame($this->cells($branchId), $rows[$branchId]['required']);
            $this->assertSame($rows[$branchId]['required'], $rows[$branchId]['filled'], 'filledSheet() enters every mark');
        }
        $this->assertGreaterThan(1, $rows[$this->branchA->id]['students']);
        $this->assertCount(14, $marks['daily']);
        $this->assertSame(array_sum(array_column($marks['rows'], 'filled')), end($marks['daily'])['n'], 'all of them were entered today');
        $this->assertSame([2, 1, 1, 0], [$rows[$this->branchA->id]['total'], $rows[$this->branchA->id]['approved'], $rows[$this->branchA->id]['central'], $rows[$this->branchA->id]['returned']]);
        $this->assertSame([1, 0, 0, 1], [$rows[$this->branchB->id]['total'], $rows[$this->branchB->id]['approved'], $rows[$this->branchB->id]['central'], $rows[$this->branchB->id]['returned']]);
        $this->assertSame([1, 1], [$marks['waiting_central'], $marks['returned']]);

        // the branch sees its own sheets by study year, and none of the other branch's
        $own = $this->summary($this->branchUser('branch_manager'))['marks'];
        $this->assertSame('level', $own['by']);
        $this->assertSame([1, 2, 3], collect($own['rows'])->pluck('id')->map(fn ($id) => (int) \App\Models\StudyYear::find($id)->level_order)->sort()->values()->all());
        $this->assertSame([2, 1, 0], [array_sum(array_column($own['rows'], 'total')), $own['waiting_central'], $own['returned']]);

        $this->branchB->forceFill(['name' => 'تجريبي'])->saveQuietly();
        $all = $this->summary($this->hq());
        $this->assertSame(0, $all['marks']['returned']);
        $this->assertNotContains($this->branchB->id, array_column($all['marks']['rows'], 'id'));
        $this->assertContains($this->branchB->id, array_column($all['branches'], 'id'), 'the lists of the other screens keep the trial branch');
        $this->assertSame(count($all['branches']) - 1, $all['kpis']['branches']);
    }

    public function test_a_period_that_has_not_begun_does_not_count_and_a_closed_module_hides_the_marks(): void
    {
        $sheet = $this->approvedSheet('S2_EXAM');
        OperationalWindow::where('academic_year_id', $sheet->academic_year_id)->update(['is_active' => true, 'start_at' => now()->addWeek(), 'end_at' => now()->addWeeks(2)]);

        $marks = $this->summary($this->hq())['marks'];
        $this->assertSame([], $marks['periods']);
        $this->assertSame([], $this->summary($this->branchUser('branch_manager'))['marks']['rows'], 'no study year is behind before its periods begin');
        $this->assertSame(0, array_sum(array_column($marks['rows'], 'total')));

        FeatureSwitch::set('marks_entry', false);
        $this->assertNull($this->summary($this->branchUser('branch_manager'))['marks']);
    }
}
