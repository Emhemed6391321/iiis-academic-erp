<?php

namespace Tests\Feature\Reports;

use App\Models\Results\ResultRelease;

/** T023 / US2: pass rates by institute and gender. */
class GenderReportTest extends ReportsTestCase
{
    private function scenario(): void
    {
        $this->makeResult($this->branchA, ['gender' => 'MALE', 'stat' => 'PASSED']);
        $this->makeResult($this->branchA, ['gender' => 'MALE', 'stat' => 'PASSED']);
        $this->makeResult($this->branchA, ['gender' => 'MALE', 'stat' => 'FAILED']);
        $this->makeResult($this->branchA, ['gender' => 'FEMALE', 'stat' => 'PASSED']);
        $this->makeResult($this->branchB, ['gender' => 'FEMALE', 'stat' => 'PASSED']);
        $this->makeResult($this->branchB, ['gender' => 'FEMALE', 'stat' => 'PASSED']);
        $this->makeResult($this->branchB, ['gender' => 'MALE', 'stat' => 'FAILED']);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->release($this->branchB, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();
    }

    private function fetch(array $q = [], $user = null)
    {
        return $this->actingAs($user ?? $this->hq())->getJson('/api/v1/reports/gender?' . http_build_query($q + ['academic_year_id' => $this->yearId]));
    }

    private function row(array $rows, int $branch, string $gender): array
    {
        return collect($rows)->first(fn ($r) => $r['branch_id'] === $branch && $r['gender'] === $gender);
    }

    public function test_male_female_and_all_per_branch_with_a_grand_total(): void
    {
        $this->scenario();
        $r = $this->fetch()->assertOk();
        $rows = $r->json('data.rows');

        $a = $this->branchA->id;
        $this->assertSame([3, 2, 1], [$this->row($rows, $a, 'MALE')['students'], $this->row($rows, $a, 'MALE')['passed'], $this->row($rows, $a, 'MALE')['failed']]);
        $this->assertEqualsWithDelta(66.67, $this->row($rows, $a, 'MALE')['pass_pct'], 0.01);
        $this->assertSame([1, 1], [$this->row($rows, $a, 'FEMALE')['students'], $this->row($rows, $a, 'FEMALE')['passed']]);
        $this->assertSame(4, $this->row($rows, $a, 'ALL')['students']);
        $this->assertEqualsWithDelta(75.0, $this->row($rows, $a, 'ALL')['pass_pct'], 0.001);
        $this->assertSame(7, $r->json('data.totals.students'));
        $this->assertEqualsWithDelta(5 / 7 * 100, $r->json('data.totals.pass_pct'), 0.01);
    }

    public function test_the_gender_rows_always_add_up_to_the_total(): void
    {
        $this->scenario();
        $rows = $this->fetch()->json('data.rows');

        foreach ([$this->branchA->id, $this->branchB->id] as $b) {
            $this->assertSame($this->row($rows, $b, 'ALL')['students'], $this->row($rows, $b, 'MALE')['students'] + $this->row($rows, $b, 'FEMALE')['students'], "branch {$b}");
            $this->assertSame($this->row($rows, $b, 'ALL')['passed'], $this->row($rows, $b, 'MALE')['passed'] + $this->row($rows, $b, 'FEMALE')['passed']);
        }
    }

    public function test_the_gender_filter_returns_only_that_gender(): void
    {
        $this->scenario();
        $r = $this->fetch(['gender' => 'FEMALE'])->assertOk();

        $this->assertSame(['FEMALE'], collect($r->json('data.rows'))->pluck('gender')->unique()->values()->all());
        $this->assertSame(3, $r->json('data.totals.students'));
    }

    public function test_a_branch_manager_sees_only_the_own_branch_and_a_foreign_id_is_403(): void
    {
        $this->scenario();
        $manager = $this->userWithRole('branch_manager', $this->branchA);

        $rows = $this->fetch([], $manager)->assertOk()->json('data.rows');
        $this->assertSame([$this->branchA->id], collect($rows)->pluck('branch_id')->unique()->values()->all());
        $this->assertSame(4, $this->fetch([], $manager)->json('data.totals.students'));

        $this->fetch(['branch_id' => $this->branchA->id], $manager)->assertOk();
        $this->fetch(['branch_id' => $this->branchB->id], $manager)->assertStatus(403);
    }

    public function test_the_central_user_can_narrow_to_one_branch(): void
    {
        $this->scenario();
        $rows = $this->fetch(['branch_id' => $this->branchB->id])->assertOk()->json('data.rows');

        $this->assertSame([$this->branchB->id], collect($rows)->pluck('branch_id')->unique()->values()->all());
    }

    public function test_unapproved_branches_stay_out(): void
    {
        $this->scenario();
        $this->release($this->branchB, ResultRelease::STATE_BRANCH_READY);
        $this->rebuildAll();

        $this->assertSame(4, $this->fetch()->json('data.totals.students'));
    }
}
