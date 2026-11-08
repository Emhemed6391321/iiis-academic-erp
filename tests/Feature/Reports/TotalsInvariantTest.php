<?php

namespace Tests\Feature\Reports;

use App\Models\Results\ResultRelease;

/** T024 / SC-006: the numbers of different reports over the same data always agree. */
class TotalsInvariantTest extends ReportsTestCase
{
    public function test_gender_branch_and_year_totals_agree_over_mixed_data(): void
    {
        [$s1] = $this->subjectIds(1);
        foreach ([
            ['MALE', 'PASSED', 'REGULAR', false], ['FEMALE', 'PASSED', 'REGULAR', false], ['MALE', 'FAILED', 'INTISAB', false],
            ['FEMALE', 'ABSENT', 'REGULAR', false], ['MALE', 'PASSED', 'REGULAR', true], ['FEMALE', 'ABSENT_EXCUSED', 'REGULAR', false],
            ['MALE', 'TRANSFERRED', 'REGULAR', false], ['FEMALE', 'PENDING', 'REGULAR', false],
        ] as [$g, $stat, $type, $blind]) {
            $this->makeResult($this->branchA, ['gender' => $g, 'stat' => $stat, 'type' => $type, 'blind' => $blind, 'subjects' => [$s1 => 'PASS']]);
        }
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();
        $hq = $this->hq();
        $q = '?academic_year_id=' . $this->yearId;

        $gender = $this->actingAs($hq)->getJson('/api/v1/reports/gender' . $q)->json('data');
        $branches = $this->actingAs($hq)->getJson('/api/v1/reports/comparison/branches' . $q)->json('data');
        $years = $this->actingAs($hq)->getJson('/api/v1/reports/comparison/years?year_from=' . $this->yearId . '&year_to=' . $this->yearId)->json('data');

        $this->assertSame(8, $gender['totals']['students']);
        $this->assertSame($gender['totals']['students'], $branches['totals']['students']);
        $this->assertSame($gender['totals']['students'], $years['totals']['students']);
        foreach (['passed', 'failed', 'absent'] as $k) {
            $this->assertSame($gender['totals'][$k], $branches['totals'][$k], $k);
        }
        $male = collect($gender['rows'])->firstWhere('gender', 'MALE')['students'];
        $female = collect($gender['rows'])->firstWhere('gender', 'FEMALE')['students'];
        $this->assertSame($gender['totals']['students'], $male + $female);

        // excused absence, transfers and undecided results are counted as students but never as failed
        $this->assertSame(1, $gender['totals']['failed']);
        $this->assertSame(3, $gender['totals']['passed']);
        $this->assertSame(1, $gender['totals']['absent']);
        $this->assertEqualsWithDelta(3 / 4 * 100, $gender['totals']['pass_pct'], 0.01, 'K-2: rate = passed / (passed + failed); absent, excused, transferred and pending are outside');
    }
}
