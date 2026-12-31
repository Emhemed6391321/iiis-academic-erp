<?php

namespace Tests\Feature\Rollover;

use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;

/** Letter of 8 Nov: students who exhausted the tolerated failed years, read with the year policy's repeat limit (REGULAR = 2 here). */
class ExhaustedYearsReportTest extends RolloverTestCase
{
    private function fetch(array $q = [])
    {
        FeatureSwitch::set('reports_statistics', true);

        return $this->actingAs($this->superAdmin())->getJson('/api/v1/reports/lists/exhausted-years?' . http_build_query($q + ['academic_year_id' => $this->yearId, 'branch_id' => $this->branchA->id]));
    }

    public function test_only_students_at_the_repeat_limit_are_listed_behind_the_central_approval(): void
    {
        $twice = $this->enrolledAfter(['REPEAT'], 'REPEAT');
        $this->enrolledAfter(['PROMOTED'], 'REPEAT');       // failed once
        $this->enrolledAfter(['REPEAT'], 'PROMOTED');       // failed before, passed now
        $intisab = $this->enrolledAfter(['REPEAT'], 'REPEAT', 1, 'INTISAB'); // no limit for INTISAB in this year

        $this->fetch()->assertStatus(422)->assertJsonPath('code', 'NOT_CENTRALLY_APPROVED');
        $this->release($this->branchA);

        $r = $this->fetch()->assertOk();
        $rows = $r->json('data.rows');
        $this->assertCount(1, $rows);
        $number = DB::table('students')->where('id', $twice->student_id)->value('academic_number');
        $this->assertSame($number, $rows[0]['academic_number']);
        $this->assertSame([2, 2, 'لا'], [$rows[0]['failed_years'], $rows[0]['allowed'], $rows[0]['exceptional']]);
        $this->assertNotSame(DB::table('students')->where('id', $intisab->student_id)->value('academic_number'), $rows[0]['academic_number']);
        $this->assertStringContainsString('«انتساب»', implode(' ', $r->json('data.meta.notes') ?? []));
    }

    public function test_a_second_round_failure_is_listed_only_once_that_round_is_centrally_approved(): void
    {
        // failed last year, sent to the second round this year and failed it
        $e = $this->enrolledAfter(['REPEAT'], 'SECOND_ROUND');
        $this->storeResult($e, 'REPEAT', 'SECOND');
        $this->storeResult($e, 'REPEAT', 'FINAL');
        $this->release($this->branchA);

        $this->assertCount(0, $this->fetch()->assertOk()->json('data.rows'), 'the second round is not approved yet');

        $second = $this->release($this->branchA, null, 'SECOND', 'BRANCH_READY');
        $this->assertCount(0, $this->fetch()->assertOk()->json('data.rows'), 'branch approval is not enough');

        $second->update(['state' => 'CENTRAL_APPROVED']);
        $this->assertCount(1, $this->fetch()->assertOk()->json('data.rows'));
    }
}
