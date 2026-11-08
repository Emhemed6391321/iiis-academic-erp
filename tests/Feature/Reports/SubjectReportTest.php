<?php

namespace Tests\Feature\Reports;

use App\Models\Results\ResultRelease;

/** T025 / US3: pass rate per subject, branch and overall. */
class SubjectReportTest extends ReportsTestCase
{
    private function scenario(): array
    {
        [$s1, $s2, $s3] = $this->subjectIds(3);
        // branch A: s1 -> 2 pass, 1 fail ; s2 -> 1 pass, 1 unexcused absent, 1 excused absent ; s3 nobody entered
        $this->makeResult($this->branchA, ['subjects' => [$s1 => 'PASS', $s2 => 'PASS']]);
        $this->makeResult($this->branchA, ['subjects' => [$s1 => 'PASS', $s2 => 'ABSENT']]);
        $this->makeResult($this->branchA, ['stat' => 'FAILED', 'subjects' => [$s1 => 'FAIL', $s2 => 'EXCUSED']]);
        // branch B: s1 -> 1 pass
        $this->makeResult($this->branchB, ['subjects' => [$s1 => 'PASS']]);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->release($this->branchB, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();

        return [$s1, $s2, $s3];
    }

    private function fetch(array $q = [], $user = null)
    {
        return $this->actingAs($user ?? $this->hq())->getJson('/api/v1/reports/subjects?' . http_build_query($q + ['academic_year_id' => $this->yearId]));
    }

    public function test_counts_and_rates_equal_a_manual_count_overall(): void
    {
        [$s1, $s2, $s3] = $this->scenario();
        $rows = collect($this->fetch()->assertOk()->json('data.rows'))->keyBy('subject_id');

        $this->assertSame([4, 3, 1, 0], [$rows[$s1]['entered'], $rows[$s1]['passed'], $rows[$s1]['failed'], $rows[$s1]['absent']]);
        $this->assertEqualsWithDelta(75.0, $rows[$s1]['pass_pct'], 0.001);
        $this->assertSame([3, 1, 0, 1, 1], [$rows[$s2]['entered'], $rows[$s2]['passed'], $rows[$s2]['failed'], $rows[$s2]['absent'], $rows[$s2]['absent_excused']]);
        $this->assertEqualsWithDelta(100.0, $rows[$s2]['pass_pct'], 0.001, 'K-2: absentees (excused or not) are outside the denominator: 1 / (1 + 0)');
        $this->assertArrayNotHasKey($s3, $rows->all(), 'a subject nobody sat has no aggregate row at all');
    }

    public function test_a_subject_with_no_entrants_is_not_applicable_when_every_entrant_was_excused(): void
    {
        [$s1] = $this->subjectIds(1);
        $this->makeResult($this->branchA, ['stat' => 'ABSENT_EXCUSED', 'subjects' => [$s1 => 'EXCUSED']]);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();

        $row = collect($this->fetch()->json('data.rows'))->firstWhere('subject_id', $s1);

        $this->assertNull($row['pass_pct']);
        $this->assertTrue($row['na']);
    }

    public function test_central_drill_down_by_branch(): void
    {
        [$s1] = $this->scenario();
        $rows = collect($this->fetch(['subject_id' => $s1, 'group_by' => 'branch'])->assertOk()->json('data.rows'));

        $this->assertEqualsWithDelta(66.67, $rows->firstWhere('branch_id', $this->branchA->id)['pass_pct'], 0.01);
        $this->assertEqualsWithDelta(100.0, $rows->firstWhere('branch_id', $this->branchB->id)['pass_pct'], 0.001);
        $this->assertSame([$s1], $rows->pluck('subject_id')->unique()->values()->all());
    }

    public function test_a_branch_manager_sees_only_the_own_branch_numbers(): void
    {
        [$s1] = $this->scenario();
        $manager = $this->userWithRole('branch_manager', $this->branchA);

        $rows = collect($this->fetch([], $manager)->assertOk()->json('data.rows'))->keyBy('subject_id');

        $this->assertSame(3, $rows[$s1]['entered'], 'branch B must not leak in');
        $this->fetch(['branch_id' => $this->branchB->id], $manager)->assertStatus(403);
        $this->fetch(['group_by' => 'branch'], $manager)->assertOk(); // grouping is allowed, rows are still only own
        $this->assertSame([$this->branchA->id], collect($this->fetch(['group_by' => 'branch'], $manager)->json('data.rows'))->pluck('branch_id')->unique()->values()->all());
    }

    public function test_unapproved_branches_are_excluded(): void
    {
        [$s1] = $this->scenario();
        $this->release($this->branchB, ResultRelease::STATE_BRANCH_READY);
        $this->rebuildAll();

        $this->assertSame(3, collect($this->fetch()->json('data.rows'))->firstWhere('subject_id', $s1)['entered']);
    }

    public function test_the_subject_name_comes_from_the_catalog_in_the_report_year(): void
    {
        [$s1] = $this->scenario();
        $row = collect($this->fetch()->json('data.rows'))->firstWhere('subject_id', $s1);

        $this->assertSame(\App\Models\Subject::findOrFail($s1)->nameIn($this->yearId), $row['subject']);
    }
}
