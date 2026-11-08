<?php

namespace Tests\Feature\Reports;

use App\Models\Results\ResultRelease;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetVersionService;
use Tests\Support\BuildsRuleSets;

/** T032 (US4): grade-band distribution; each institute's percentages add to exactly 100.00. */
class GradeBandsReportTest extends ReportsTestCase
{
    use BuildsRuleSets;

    private function fetch(array $q = [], $user = null)
    {
        return $this->actingAs($user ?? $this->hq())->getJson('/api/v1/reports/grade-bands?' . http_build_query($q + ['academic_year_id' => $this->yearId]));
    }

    private function scenario(): void
    {
        app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId)));
        // branch A: 3 students, one per band -> 33.33 x 3 must still add to 100.00
        $this->makeResult($this->branchA, ['stat' => 'PASSED', 'band' => 'EXCELLENT']);
        $this->makeResult($this->branchA, ['stat' => 'PASSED', 'band' => 'GOOD']);
        $this->makeResult($this->branchA, ['stat' => 'FAILED', 'band' => 'FAIL']);
        $this->makeResult($this->branchA, ['stat' => 'ABSENT', 'band' => 'FAIL']);
        $this->makeResult($this->branchA, ['stat' => 'TRANSFERRED', 'band' => 'GOOD']);
        $this->makeResult($this->branchA, ['stat' => 'PENDING', 'band' => 'GOOD']);
        $this->makeResult($this->branchB, ['stat' => 'PASSED', 'band' => 'GOOD']);
        $this->makeResult($this->branchB, ['stat' => 'PASSED', 'band' => 'GOOD']);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->release($this->branchB, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();
    }

    public function test_percentages_of_each_institute_add_to_exactly_100(): void
    {
        $this->scenario();
        $rows = collect($this->fetch()->assertOk()->json('data.rows'));

        foreach ([$this->branchA->id, $this->branchB->id] as $b) {
            $sum = round($rows->where('branch_id', $b)->sum('pct'), 2);
            $this->assertSame(100.0, $sum, 'branch ' . $b);
        }
        $this->assertSame(100.0, round((float) $this->fetch()->json('data.totals.pct'), 2));
    }

    public function test_bands_come_from_the_year_policy_with_their_labels_and_absent_pending_transferred_are_outside(): void
    {
        $this->scenario();
        $rows = collect($this->fetch(['branch_id' => $this->branchA->id])->json('data.rows'));

        $good = $rows->firstWhere('band', 'GOOD');
        $this->assertSame('جيد', $good['band_label']);
        $this->assertSame(1, $good['students'], 'TRANSFERRED and PENDING GOOD rows are not counted');
        $this->assertSame(1, $rows->firstWhere('band', 'FAIL')['students'], 'the ABSENT student is not a band entry');
        $this->assertSame(3, $this->fetch(['branch_id' => $this->branchA->id])->json('data.totals.students'));
        $this->assertSame(3, (int) $this->fetch(['branch_id' => $this->branchA->id])->json('data.totals.students'));
        $this->assertSame(3, collect($this->fetch(['branch_id' => $this->branchA->id])->json('data.rows'))->sum('students'));
    }

    public function test_branch_user_sees_only_the_own_branch_and_foreign_is_403(): void
    {
        $this->scenario();
        $m = $this->userWithRole('branch_manager', $this->branchA);

        $rows = collect($this->fetch([], $m)->assertOk()->json('data.rows'));
        $this->assertSame([$this->branchA->id], $rows->pluck('branch_id')->unique()->values()->all());
        $this->fetch(['branch_id' => $this->branchB->id], $m)->assertStatus(403);
        $this->fetch([], $this->userWithRole('hq_it_office'))->assertStatus(403);
    }

    public function test_zero_students_is_not_applicable(): void
    {
        $this->actingAs($this->hq());
        $this->fetch()->assertOk()->assertJsonPath('data.rows', []);
    }
}
