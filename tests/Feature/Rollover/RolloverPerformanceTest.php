<?php

namespace Tests\Feature\Rollover;

use App\Models\Results\RolloverRun;
use App\Models\StudentEnrollment;
use App\Services\Academic\EnrollmentLedger;
use Illuminate\Support\Facades\DB;

/**
 * T096 (SC-005): a 500-enrollment branch rolls over in well under the 5 minute hard limit; the elapsed time is logged against the
 * 60 second target. Tagged so a loaded machine can re-run it alone.
 *
 * @group performance
 */
class RolloverPerformanceTest extends RolloverTestCase
{
    public function test_five_hundred_enrollments_roll_over_inside_the_hard_limit(): void
    {
        // bulk fixture through the real ledger/result tables, minimal overhead per student
        $this->actingAs($this->superAdmin());
        $ledger = app(EnrollmentLedger::class);
        $versionId = (int) DB::table('rule_set_versions')->orderByDesc('id')->value('id');
        $deptId = (int) DB::table('departments')->value('id');
        $base = $this->enrollStudent($this->branchA);
        $outcomes = ['PROMOTED', 'PROMOTED', 'PROMOTED', 'REPEAT', 'GRADUATED'];
        for ($i = 0; $i < 500; $i++) {
            $outcome = $outcomes[$i % 5];
            $level = $outcome === 'GRADUATED' ? 3 : 1 + ($i % 2);
            $id = DB::table('students')->insertGetId(collect((array) DB::table('students')->find($base->id))->except('id')->merge([
                'national_id' => '9' . str_pad((string) $i, 11, '0', STR_PAD_LEFT), 'academic_number' => 'PERF-' . $i, 'phone' => '091' . str_pad((string) $i, 7, '0', STR_PAD_LEFT),
            ])->all());
            $e = $ledger->create([
                'student_id' => $id, 'academic_year_id' => $this->yearId, 'study_year_id' => $this->level($level)->id, 'branch_id' => $this->branchA->id,
                'enrollment_type' => 'REGULAR', 'source' => 'MANUAL', 'department_id' => $deptId,
            ], audit: false);
            DB::table('enrollment_results')->insert([
                'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'enrollment_id' => $e->id, 'round' => 'FIRST', 'rule_set_version_id' => $versionId,
                'state' => 'APPROVED', 'outcome' => $outcome, 'source' => 'COMPUTED', 'unexcused_absences' => 0, 'computed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->release($this->branchA);
        $run = $this->plan();
        $this->backup();
        $this->actingAs($this->director());

        $started = microtime(true);
        $run = $this->runs()->start($this->director(), $run, 'قرار ترحيل فرع كبير');
        $run = $this->finish($run);
        $elapsed = microtime(true) - $started;

        fwrite(STDERR, sprintf("\n[rollover performance] 500 enrollments rolled in %.1f s (target < 60 s, hard limit 300 s)\n", $elapsed));
        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(500, $run->reconciliation['source_total']);
        $this->assertSame(400, StudentEnrollment::withoutGlobalScopes()->where('academic_year_id', $this->yearBId)->count());
        $this->assertLessThan(300, $elapsed, 'SC-005 hard limit: 5 minutes');
    }
}
