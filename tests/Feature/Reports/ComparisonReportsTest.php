<?php

namespace Tests\Feature\Reports;

use App\Models\Branch;
use App\Models\Results\ResultRelease;

/** T020 / US1: comparison across branches, years and subjects from centrally approved aggregates only. */
class ComparisonReportsTest extends ReportsTestCase
{
    private function scenario(): void
    {
        $this->cohort($this->branchA, 3, 1, ResultRelease::STATE_CENTRAL_APPROVED);                          // 75 %
        $this->cohort($this->branchB, 1, 1, ResultRelease::STATE_BRANCH_READY);                                // preliminary only
        $this->cohort($this->branchA, 1, 1, ResultRelease::STATE_CENTRAL_APPROVED, ['year' => $this->year2Id]); // 50 %
        $this->rebuildAll();
    }

    private function fetch(string $path, array $q = [], $user = null)
    {
        return $this->actingAs($user ?? $this->hq())->getJson('/api/v1/reports/' . $path . '?' . http_build_query($q));
    }

    public function test_branch_comparison_equals_a_manual_count_and_excludes_unapproved_results(): void
    {
        $this->scenario();

        $r = $this->fetch('comparison/branches', ['academic_year_id' => $this->yearId])->assertOk();

        $rows = collect($r->json('data.rows'));
        $this->assertCount(1, $rows, 'branch B is only preliminary: not in the official rows');
        $a = $rows->first();
        $this->assertSame($this->branchA->id, $a['branch_id']);
        $this->assertSame([4, 3, 1], [$a['students'], $a['passed'], $a['failed']]);
        $this->assertEqualsWithDelta(75.0, $a['pass_pct'], 0.001);
        $this->assertSame('APPROVED', $a['state']);
        $this->assertSame(4, $r->json('data.totals.students'));
        $this->assertEqualsWithDelta(75.0, $r->json('data.totals.pass_pct'), 0.001);
        $this->assertFalse($r->json('data.meta.includes_preliminary'));
        $this->assertSame('comparison.branches', $r->json('data.report'));
    }

    public function test_the_response_notes_how_many_branches_are_not_yet_approved(): void
    {
        $this->scenario();

        $approval = $this->fetch('comparison/branches', ['academic_year_id' => $this->yearId])->json('data.meta.approval');

        $this->assertSame(1, $approval['approved_branches']);
        $this->assertSame(1, $approval['unapproved_branches']);
        $this->assertSame([$this->branchB->name], $approval['unapproved_names']);
    }

    public function test_preliminary_numbers_show_only_on_request_with_the_permission_and_stay_out_of_the_totals(): void
    {
        $this->scenario();

        $r = $this->fetch('comparison/branches', ['academic_year_id' => $this->yearId, 'include_preliminary' => 1])->assertOk();

        $rows = collect($r->json('data.rows'));
        $b = $rows->firstWhere('branch_id', $this->branchB->id);
        $this->assertSame('PRELIMINARY', $b['state']);
        $this->assertSame(2, $b['students']);
        $this->assertSame('APPROVED', $rows->firstWhere('branch_id', $this->branchA->id)['state']);
        $this->assertSame(4, $r->json('data.totals.students'), 'preliminary never enters the official totals');
        $this->assertTrue($r->json('data.meta.includes_preliminary'));
    }

    public function test_include_preliminary_without_the_permission_is_403(): void
    {
        $this->scenario();
        $role = \App\Models\Role::where('name', 'hq_exams_director')->firstOrFail();
        $role->permissions()->detach(\App\Models\Permission::where('code', 'reports.view_preliminary')->value('id'));
        $user = $this->userWithRole('hq_exams_director');

        $this->fetch('comparison/branches', ['academic_year_id' => $this->yearId], $user)->assertOk();
        $this->fetch('comparison/branches', ['academic_year_id' => $this->yearId, 'include_preliminary' => 1], $user)->assertStatus(403);
    }

    public function test_a_zero_denominator_is_not_applicable_never_zero_percent(): void
    {
        $this->scenario();
        $c = Branch::where('code', '03')->firstOrFail();
        $this->makeResult($c, ['stat' => 'PENDING']);
        $this->release($c, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();

        $row = collect($this->fetch('comparison/branches', ['academic_year_id' => $this->yearId])->json('data.rows'))->firstWhere('branch_id', $c->id);

        $this->assertNull($row['pass_pct']);
        $this->assertTrue($row['na']);
    }

    public function test_year_comparison_gives_the_difference_against_the_previous_year(): void
    {
        $this->scenario();

        $rows = collect($this->fetch('comparison/years', ['year_from' => $this->yearId, 'year_to' => $this->year2Id])->assertOk()->json('data.rows'));

        $this->assertSame([$this->yearId, $this->year2Id], $rows->pluck('academic_year_id')->all());
        $this->assertEqualsWithDelta(75.0, $rows[0]['pass_pct'], 0.001);
        $this->assertEqualsWithDelta(50.0, $rows[1]['pass_pct'], 0.001);
        $this->assertNull($rows[0]['diff_vs_previous']);
        $this->assertEqualsWithDelta(-25.0, $rows[1]['diff_vs_previous'], 0.001);
    }

    public function test_subject_comparison_equals_manual_counts(): void
    {
        [$s1, $s2] = $this->subjectIds(2);
        $this->makeResult($this->branchA, ['subjects' => [$s1 => 'PASS', $s2 => 'FAIL']]);
        $this->makeResult($this->branchA, ['subjects' => [$s1 => 'PASS', $s2 => 'PASS']]);
        $this->makeResult($this->branchA, ['stat' => 'FAILED', 'subjects' => [$s1 => 'FAIL', $s2 => 'ABSENT']]);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();

        $rows = collect($this->fetch('comparison/subjects', ['academic_year_id' => $this->yearId])->assertOk()->json('data.rows'))->keyBy('subject_id');

        $this->assertSame([3, 2, 1], [$rows[$s1]['entered'], $rows[$s1]['passed'], $rows[$s1]['failed']]);
        $this->assertEqualsWithDelta(66.67, $rows[$s1]['pass_pct'], 0.01);
        $this->assertSame([3, 1, 1, 1], [$rows[$s2]['entered'], $rows[$s2]['passed'], $rows[$s2]['failed'], $rows[$s2]['absent']]);
    }

    public function test_comparison_is_central_only_a_branch_user_gets_403(): void
    {
        $this->scenario();
        $manager = $this->userWithRole('branch_manager', $this->branchA);

        foreach (['branches', 'years', 'subjects'] as $v) {
            $this->fetch('comparison/' . $v, ['academic_year_id' => $this->yearId], $manager)->assertStatus(403);
        }
    }

    public function test_a_year_is_required(): void
    {
        $this->fetch('comparison/branches')->assertStatus(422);
    }

    public function test_numbers_follow_a_rebuild_and_the_cache_is_invalidated_by_the_generation(): void
    {
        $this->scenario();
        $first = $this->fetch('comparison/branches', ['academic_year_id' => $this->yearId])->json('data.totals.students');
        $this->assertSame(4, $first);

        $this->makeResult($this->branchA, ['stat' => 'PASSED', 'updated_at' => now()->addHour()]);
        $this->rebuildAll();

        $this->assertSame(5, $this->fetch('comparison/branches', ['academic_year_id' => $this->yearId])->json('data.totals.students'));
    }
}
