<?php

namespace Tests\Feature\Reports;

use App\Models\Branch;
use App\Models\Results\ResultRelease;
use App\Services\Reports\Rate;

/** Client decision K-2 (INTEGRATION 17): pass rate = passed / (passed + failed); absentees (excused or not) and transferred are outside. */
class PassRateK2Test extends ReportsTestCase
{
    public function test_the_formula_helper(): void
    {
        $this->assertEqualsWithDelta(75.0, Rate::passRate(3, 1), 0.001);
        $this->assertNull(Rate::passRate(0, 0));
        $this->assertEqualsWithDelta(0.0, Rate::passRate(0, 4), 0.001);
    }

    public function test_worked_example_absentees_and_transferred_do_not_enter_the_denominator(): void
    {
        $b = Branch::where('code', '01')->firstOrFail();
        foreach (['PASSED', 'PASSED', 'PASSED', 'FAILED', 'ABSENT', 'ABSENT_EXCUSED', 'TRANSFERRED'] as $stat) {
            $this->makeResult($b, ['stat' => $stat]);
        }
        $this->release($b, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();

        foreach (['comparison/branches', 'gender'] as $path) {
            $d = $this->actingAs($this->hq())->getJson("/api/v1/reports/{$path}?academic_year_id={$this->yearId}")->assertOk()->json('data');
            $this->assertSame(7, $d['totals']['students'], $path);
            $this->assertEqualsWithDelta(75.0, $d['totals']['pass_pct'], 0.001, $path . ': 3 / (3 + 1), not 3 / 6 or 3 / 7');
            $this->assertStringContainsString('الناجحون + الراسبون', implode(' ', $d['meta']['notes'] ?? []), $path . ' wording');
        }
    }
}
